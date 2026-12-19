<?php

declare(strict_types=1);

namespace Keel\Addons\hostedai;

use App\Domain\Addons\AddonContext;
use App\Domain\Billing\Metering;
use App\Domain\Provisioning\ProvisionRunner;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class Billing
{
    public const REASON = 'hosted·ai wallet balance too low';

    private KeelApi $keel;

    public function __construct(private readonly AddonContext $context, ?KeelApi $keel = null)
    {
        $this->keel = $keel ?? new KeelApi($context);
    }

    /** One pass of everything that runs on the schedule, stopping before the time limit. */
    public function run(CarbonImmutable $now, float $deadline): void
    {
        if (! $this->keel->configured()) {
            return;
        }

        $this->cleanUp($deadline);

        $teams = DB::table(Tables::TEAMS)
            ->where('tenant_id', $this->context->tenantId)
            ->whereNull('terminated_at')
            ->orderBy('updated_at')
            ->get();

        foreach ($teams as $team) {
            if (microtime(true) > $deadline) {
                return;
            }

            try {
                $team->billing_mode === 'prepaid' ? $this->prepaid($team, $now) : $this->monthly($team, $now);
            } catch (Throwable $e) {
                $this->note($team, $e->getMessage());
            }
        }
    }

    public function prepaid(object $team, CarbonImmutable $now): void
    {
        $service = $this->context->service((int) $team->service_id);

        if ($service === null || ! in_array($service['status'], ['active', 'suspended'], true)) {
            return;
        }

        if ($team->suspended_reason !== null && $service['status'] === 'active') {
            $this->update($team, ['suspended_reason' => null]);
            $team->suspended_reason = null;
        }

        if ($team->suspended_reason === 'balance') {
            $this->unsuspendIfFunded($team);

            return;
        }

        $currency     = $this->keel->currency((int) $team->client_id);
        $insufficient = false;
        $hour         = $now->utc()->startOfHour()->subHour();
        $hourKey      = $hour->format('Y-m-d H');

        if ($service['status'] === 'active' && ($team->last_billed_hour === null || $team->last_billed_hour < $hourKey)) {
            $costs = $this->usage($team, $hour, $hour->addSeconds(3540), 'hourly', $hour->format('Y-m-d H:00') . ' UTC');

            if ($costs === null) {
                $this->note($team, 'hosted·ai billing could not be read for ' . $hourKey . ' UTC.');

                return;
            }

            if ($costs['currency'] !== '' && $currency !== '' && $costs['currency'] !== $currency) {
                $this->note($team, 'hosted·ai bills in ' . $costs['currency'] . ' and the customer is billed in ' . $currency . '; nothing was charged.');

                return;
            }

            [$lines, $carry] = self::carried($costs['lines'], (int) $team->carry_millionths);
            $total           = array_sum(array_column($lines, 'unit_price_minor'));

            if ($total > 0 && $this->keel->spendable((int) $team->client_id, $currency) < $total) {
                $this->update($team, ['last_billed_hour' => $hourKey, 'last_error' => null]);
                $insufficient = true;
            } else {
                $this->update($team, ['last_billed_hour' => $hourKey, 'carry_millionths' => $carry, 'last_error' => null]);

                if ($total > 0) {
                    $invoice      = $this->keel->invoiceFromCredit((int) $team->client_id, $lines, 'hosted·ai usage for service ' . $team->service_id . ', ' . $hourKey . ':00 UTC');
                    $insufficient = (int) ($invoice['outstanding']['minor'] ?? 0) > 0;
                }
            }
        }

        $balance = $this->keel->spendable((int) $team->client_id, $currency);
        $this->update($team, ['balance_minor' => $balance, 'balance_currency' => $currency !== '' ? $currency : null]);

        if ($team->suspended_reason !== null || ! ($insufficient || $balance <= $this->minimum($team))) {
            return;
        }

        if ($service['status'] === 'suspended') {
            $this->update($team, ['suspended_reason' => 'external']);

            return;
        }

        $this->update($team, ['suspended_reason' => 'balance']);

        if (! $this->keel->suspend((int) $team->service_id, self::REASON)) {
            $this->update($team, ['suspended_reason' => null]);
            $this->note($team, 'Keel did not suspend the service for a low balance; it is tried again on the next run.');
        }
    }

    public function monthly(object $team, CarbonImmutable $now): void
    {
        $month = $now->utc()->startOfMonth()->subMonth();
        $key   = $month->format('Y-m');

        if ($team->last_billed_month !== null && $team->last_billed_month >= $key) {
            return;
        }

        if (CarbonImmutable::parse((string) $team->created_at, 'UTC')->gte($month->addMonth())) {
            $this->update($team, ['last_billed_month' => $key]);

            return;
        }

        $costs = $this->usage($team, $month, $month->endOfMonth()->startOfMinute(), 'monthly', $month->format('F Y'));

        if ($costs === null) {
            $this->note($team, 'hosted·ai billing could not be read for ' . $key . '.');

            return;
        }

        $lines = [];

        if (array_sum(array_column($costs['lines'], 'amount')) > 0) {
            $price = $this->unitPrice($team, $this->keel->currency((int) $team->client_id));

            if ($price === null) {
                return;
            }

            $lines = self::lines($costs['lines'], $price);
        }

        $this->update($team, ['last_billed_month' => $key, 'last_error' => null]);

        if ($lines === []) {
            return;
        }

        try {
            $this->keel->invoice((int) $team->client_id, $lines, 'hosted·ai usage for service ' . $team->service_id . ', ' . $month->format('F Y'));
        } catch (Throwable $e) {
            $this->note($team, 'The hosted·ai usage invoice for ' . $month->format('F Y') . ' was not raised: ' . $e->getMessage());
        }
    }

    /** Bills the team's usage not yet billed, up to this minute, before the team is deleted; throws when it cannot be billed. */
    public function terminate(int $serviceId, CarbonImmutable $at): void
    {
        $team = DB::table(Tables::TEAMS)->where('tenant_id', $this->context->tenantId)->where('service_id', $serviceId)->first();

        if ($team === null || $team->terminated_at !== null || ! $this->keel->configured()) {
            return;
        }

        $end   = $at->utc()->startOfMinute();
        $notes = 'hosted·ai usage for service ' . $team->service_id . ' up to its termination at ' . $end->format('j F Y H:i') . ' UTC';

        $team->billing_mode === 'prepaid' ? $this->finalHours($team, $end, $notes) : $this->finalMonth($team, $end, $notes);
    }

    private function finalMonth(object $team, CarbonImmutable $end, string $notes): void
    {
        $month   = $end->startOfMonth();
        $last    = $month->subMonth();
        $windows = [];

        if (($team->last_billed_month === null || $team->last_billed_month < $last->format('Y-m')) && CarbonImmutable::parse((string) $team->created_at, 'UTC')->lt($month)) {
            $windows[] = [$last, $month->subMinute(), $last->format('F Y')];
        }

        $windows[] = [$month, $end, self::period($month, $end)];
        $lines     = $this->finalUsage($team, $windows, 'monthly', null);

        if (array_sum(array_column($lines, 'amount')) > 0) {
            $price = $this->unitPrice($team, $this->keel->currency((int) $team->client_id));

            if ($price === null) {
                throw new RuntimeException((string) $team->last_error);
            }

            $lines = self::lines($lines, $price);
        } else {
            $lines = [];
        }

        $this->raise($team, [
            'last_billed_month' => max((string) $team->last_billed_month, $last->format('Y-m')),
            'billed_until'      => $end->addMinute()->format('Y-m-d H:i:s'),
        ], $lines, $notes, false);
    }

    private function finalHours(object $team, CarbonImmutable $end, string $notes): void
    {
        $hour    = $end->startOfHour();
        $last    = $hour->subHour();
        $windows = [];

        if (($team->last_billed_hour === null || $team->last_billed_hour < $last->format('Y-m-d H')) && CarbonImmutable::parse((string) $team->created_at, 'UTC')->lt($hour)) {
            $windows[] = [$last, $last->addSeconds(3540), $last->format('Y-m-d H:00') . ' UTC'];
        }

        $windows[]  = [$hour, $end, self::period($hour, $end)];
        $currency   = $this->keel->currency((int) $team->client_id);
        [$lines]    = self::carried($this->finalUsage($team, $windows, 'hourly', $currency), (int) $team->carry_millionths);
        $total      = array_sum(array_column($lines, 'unit_price_minor'));
        $fromCredit = $total > 0 && $this->keel->spendable((int) $team->client_id, $currency) >= $total;

        $this->raise($team, [
            'last_billed_hour' => max((string) $team->last_billed_hour, $last->format('Y-m-d H')),
            'billed_until'     => $end->addMinute()->format('Y-m-d H:i:s'),
            'carry_millionths' => 0,
        ], $lines, $notes, $fromCredit);
    }

    /** The cost lines of each window, throwing when one cannot be read or is billed in a currency other than $currency. */
    private function finalUsage(object $team, array $windows, string $interval, ?string $currency): array
    {
        $lines = [];

        foreach ($windows as [$from, $to, $label]) {
            $costs = $this->usage($team, $from, $to, $interval, $label);

            if ($costs === null) {
                throw new RuntimeException('hosted·ai billing could not be read for ' . $label . '.');
            }

            if ($currency !== null && $costs['currency'] !== '' && $currency !== '' && $costs['currency'] !== $currency) {
                throw new RuntimeException('hosted·ai bills in ' . $costs['currency'] . ' and the customer is billed in ' . $currency . '; nothing was charged.');
            }

            $lines = array_merge($lines, $costs['lines']);
        }

        return $lines;
    }

    /** Marks the period billed, then raises its invoice; a refused invoice puts the marks back and throws. */
    private function raise(object $team, array $marks, array $lines, string $notes, bool $fromCredit): void
    {
        $before = array_intersect_key((array) $team, $marks);
        $this->update($team, $marks + ['last_error' => null]);

        if ($lines === []) {
            return;
        }

        try {
            $invoice = $this->keel->invoice((int) $team->client_id, $lines, $notes);
        } catch (Throwable $e) {
            $this->update($team, $before);

            throw $e;
        }

        if ($fromCredit) {
            $this->keel->applyCredit($invoice);
        }
    }

    /** What the team cost from $start, or from where a termination already billed to, until the end minute; null when hosted·ai cannot be read. */
    private function usage(object $team, CarbonImmutable $start, CarbonImmutable $end, string $interval, string $label): ?array
    {
        $until = ($team->billed_until ?? null) !== null ? CarbonImmutable::parse((string) $team->billed_until, 'UTC') : null;

        if ($until !== null && $until->gt($start)) {
            $start = $until;
            $label = self::period($start, $end);
        }

        if ($start->gt($end)) {
            return ['currency' => '', 'lines' => []];
        }

        return $this->module((int) $team->server_id)?->costs((string) $team->team_id, $start->format('Y-m-d\TH:i'), $end->format('Y-m-d\TH:i'), $interval, $label);
    }

    private static function period(CarbonImmutable $from, CarbonImmutable $to): string
    {
        return $from->format('j F Y H:i') . ' to ' . $to->format('j F Y H:i') . ' UTC';
    }

    /** The metric's price in minor units for one unit of hosted·ai cost in this currency, or null with the reason noted. */
    private function unitPrice(object $team, string $currency): ?float
    {
        $metric = DB::table('usage_metrics')->where('tenant_id', $this->context->tenantId)->where('key', $this->metric())->where('is_active', true)->first();

        if ($metric === null) {
            $this->note($team, 'There is no switched-on metered usage metric with the key ' . $this->metric() . '; the month is tried again on the next run.');

            return null;
        }

        $price = strtoupper((string) $metric->currency) === $currency
            ? $metric->unit_price_minor
            : (Metering::pricesIn([(int) $metric->id], $currency)[(int) $metric->id] ?? null);

        if ($price === null) {
            $this->note($team, 'The metered usage metric ' . $this->metric() . ' has no price in ' . ($currency !== '' ? $currency : 'the customer\'s currency') . '; the month is tried again on the next run.');

            return null;
        }

        return (float) $price;
    }

    /** Brings back a team suspended for its balance once the customer's credit is above the plan's minimum. */
    public function unsuspendIfFunded(object $team): bool
    {
        if ($team->suspended_reason !== 'balance') {
            return false;
        }

        $currency = $this->keel->currency((int) $team->client_id);
        $balance  = $this->keel->spendable((int) $team->client_id, $currency);
        $this->update($team, ['balance_minor' => $balance, 'balance_currency' => $currency !== '' ? $currency : null]);

        if ($balance <= $this->minimum($team)) {
            return false;
        }

        if (! $this->keel->unsuspend((int) $team->service_id, 'hosted·ai wallet topped up')) {
            $this->note($team, 'Keel did not unsuspend the service after a top-up; it is tried again on the next run.');

            return false;
        }

        $this->update($team, ['suspended_reason' => null]);

        return true;
    }

    public function cleanUp(float $deadline): void
    {
        $rows = DB::table(Tables::CLEANUP)->where('tenant_id', $this->context->tenantId)->orderBy('id')->limit(20)->get();

        foreach ($rows as $row) {
            if (microtime(true) > $deadline) {
                return;
            }

            if ($this->module((int) $row->server_id)?->removeTeam((string) $row->team_id) === true) {
                DB::table(Tables::CLEANUP)->where('id', $row->id)->delete();
                continue;
            }

            DB::table(Tables::CLEANUP)->where('id', $row->id)->update(['attempts' => (int) $row->attempts + 1, 'updated_at' => now()]);
        }
    }

    /** The hosted·ai module for one server, or null when the server no longer uses it. */
    public function module(int $serverId): ?object
    {
        $module = ProvisionRunner::moduleForServerId($serverId);

        return $module !== null && $module->key() === 'hostedai' && method_exists($module, 'costs') ? $module : null;
    }

    public function minimum(object $team): int
    {
        return (int) (DB::table(Tables::PLANS)->where('tenant_id', $this->context->tenantId)->where('code', $team->plan_code)->value('min_balance_minor') ?? 100);
    }

    /** Invoice lines at this price in minor units per unit of cost; a line that rounds to nothing is left off. */
    private static function lines(array $lines, float $price): array
    {
        $out = [];

        foreach ($lines as $line) {
            $minor = (int) round($line['amount'] * $price);

            if ($minor > 0) {
                $out[] = ['description' => $line['description'], 'unit_price_minor' => $minor, 'quantity' => 1];
            }
        }

        return $out;
    }

    /** Invoice lines in whole minor units with the carried remainder added in, and the new remainder in millionths of a minor unit. */
    private static function carried(array $lines, int $carry): array
    {
        $out     = [];
        $running = $carry;
        $charged = 0;

        foreach ($lines as $line) {
            $running += (int) round($line['amount'] * 100000000);
            $minor    = intdiv($running, 1000000) - $charged;
            $charged += $minor;

            if ($minor > 0) {
                $out[] = ['description' => $line['description'], 'unit_price_minor' => $minor, 'quantity' => 1];
            }
        }

        return [$out, $running - $charged * 1000000];
    }

    private function metric(): string
    {
        $metric = trim((string) $this->context->setting('usage_metric', 'hostedai'));

        return $metric !== '' ? $metric : 'hostedai';
    }

    private function update(object $team, array $values): void
    {
        DB::table(Tables::TEAMS)->where('id', $team->id)->update($values + ['updated_at' => now()]);

        foreach ($values as $column => $value) {
            $team->{$column} = $value;
        }
    }

    private function note(object $team, string $error): void
    {
        $this->update($team, ['last_error' => mb_substr($error, 0, 255)]);
        Log::warning('hostedai: service ' . $team->service_id . ': ' . $error);
    }
}
