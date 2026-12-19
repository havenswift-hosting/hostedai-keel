<?php

declare(strict_types=1);

namespace Tests\HostedAi;

use App\Domain\Addons\AddonRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Keel\Addons\hostedai\Billing;

require_once __DIR__ . '/HostedAiCase.php';

final class TerminationTest extends HostedAiCase
{
    private const MONTHLY_WINDOW = 'team-billing/group-by-workspace/' . self::TEAM . '/';

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('usage_metrics')->insert([
            'tenant_id' => $this->tenantId, 'key' => 'hostedai', 'name' => 'hosted·ai usage', 'unit' => 'unit',
            'currency' => 'GBP', 'unit_price_minor' => 100, 'included' => 0, 'rounding' => 'exact', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, 'UTC'));
    }

    private function monthly(?string $lastBilledMonth): void
    {
        $this->provisioned('monthly');
        DB::table('addon_hostedai_teams')->update(['last_billed_month' => $lastBilledMonth]);
    }

    private function prepaid(?string $lastBilledHour, int $carry = 0): void
    {
        DB::table('addon_hostedai_plans')->where('code', 'gpu-small')->update(['billing_mode' => 'prepaid']);
        $this->provisioned('prepaid');
        DB::table('addon_hostedai_teams')->update(['last_billed_hour' => $lastBilledHour, 'carry_millionths' => $carry]);
    }

    private function hourCost(string $cost): void
    {
        $this->answer('GET team-billing/group-by-workspace/*', [
            'currency_code' => 'GBP', 'monthly_cost' => 0,
            'billing_by_workspace' => ['ws-1' => ['workspace_name' => 'Default workspace', 'instances' => ['i-1' => [
                'instance_name' => 'Instance_1',
                'intervals'     => ['h' => ['resources' => ['CPU' => ['cost' => $cost], 'total_cost' => $cost], 'services' => []]],
            ]]]],
        ]);
    }

    private function runBilling(string $at): void
    {
        (new Billing($this->context()))->run(CarbonImmutable::parse($at, 'UTC'), microtime(true) + 50);
    }

    /** @return list<int> */
    private function invoiceSubtotals(): array
    {
        return DB::table('invoices')->where('client_id', $this->clientId)->where('status', '!=', 'draft')->orderBy('id')
            ->pluck('subtotal_minor')->map(static fn ($minor): int => (int) $minor)->all();
    }

    /** @return list<string> */
    private function lines(): array
    {
        return DB::table('invoice_items')->orderBy('id')->pluck('description')->map(static fn ($d): string => (string) $d)->all();
    }

    private function balance(): int
    {
        return (int) DB::table('credit_entries')->where('client_id', $this->clientId)->sum('amount_minor');
    }

    /** @return list<string> every hosted·ai call in the order it was made, as "METHOD path" */
    private function haiCalls(): array
    {
        return Http::recorded(static fn (Request $r): bool => str_contains($r->url(), 'hai.example.test'))
            ->map(static fn (array $pair): string => $pair[0]->method() . ' ' . substr((string) strtok($pair[0]->url(), '?'), strlen(self::HAI)))
            ->values()->all();
    }

    private function windowsRead(): array
    {
        return array_values(array_map(
            static fn (string $call): string => substr($call, strlen('GET ' . self::MONTHLY_WINDOW)),
            array_filter($this->haiCalls(), static fn (string $call): bool => str_starts_with($call, 'GET ' . self::MONTHLY_WINDOW)),
        ));
    }

    public function test_a_monthly_team_is_invoiced_for_the_month_to_date_before_it_is_deleted(): void
    {
        $this->monthly('2026-05');
        $this->bill(10.00, 0, 0, 0, 'GBP', 5.00);
        $this->at('2026-06-15 14:03:27');

        $result = $this->runTask('terminate');

        self::assertTrue($result?->successful, (string) $result?->message);
        self::assertSame([1500], $this->invoiceSubtotals());
        self::assertCount(2, $this->lines());

        foreach ($this->lines() as $line) {
            self::assertStringContainsString('1 June 2026 00:00 to 15 June 2026 14:03 UTC', $line);
        }

        self::assertSame(['2026-06-01T00:00/2026-06-15T14:03/monthly'], $this->windowsRead());

        $calls = $this->haiCalls();
        self::assertLessThan(array_search('DELETE team/' . self::TEAM, $calls, true), array_search('GET ' . self::MONTHLY_WINDOW . '2026-06-01T00:00/2026-06-15T14:03/monthly', $calls, true));
        self::assertNotNull($this->team()->terminated_at);
    }

    public function test_a_monthly_team_ended_before_the_first_runs_is_invoiced_for_last_month_too(): void
    {
        $this->monthly('2026-04');
        $this->bill(10.00, 0, 0, 0, 'GBP', 5.00);
        $this->at('2026-06-01 00:02:10');

        self::assertTrue($this->runTask('terminate')?->successful);

        self::assertSame([3000], $this->invoiceSubtotals());
        self::assertSame(['2026-05-01T00:00/2026-05-31T23:59/monthly', '2026-06-01T00:00/2026-06-01T00:02/monthly'], $this->windowsRead());
        self::assertCount(2, array_filter($this->lines(), static fn (string $l): bool => str_contains($l, 'May 2026')));
        self::assertCount(2, array_filter($this->lines(), static fn (string $l): bool => str_contains($l, '1 June 2026 00:00 to 1 June 2026 00:02 UTC')));
        self::assertSame('2026-05', $this->team()->last_billed_month);
    }

    public function test_a_monthly_period_billed_at_termination_is_not_billed_again(): void
    {
        $this->monthly('2026-05');
        $this->bill(10.00, 0, 0, 0);
        $this->answer('DELETE team/' . self::TEAM, ['message' => 'busy'], 409);
        $this->at('2026-06-15 14:03:27');

        self::assertFalse($this->runTask('terminate')?->successful);
        self::assertSame([1000], $this->invoiceSubtotals());
        self::assertNull($this->team()->terminated_at);

        self::assertFalse($this->runTask('terminate')?->successful);
        self::assertSame([1000], $this->invoiceSubtotals());

        $this->runBilling('2026-07-01 00:05:00');

        self::assertSame([1000, 1000], $this->invoiceSubtotals());
        self::assertSame(['2026-06-01T00:00/2026-06-15T14:03/monthly', '2026-06-15T14:04/2026-06-30T23:59/monthly'], $this->windowsRead());
        self::assertStringContainsString('15 June 2026 14:04 to 30 June 2026 23:59 UTC', $this->lines()[1]);
    }

    public function test_a_prepaid_team_is_charged_for_the_part_hour_with_the_carry_and_the_rest_is_dropped(): void
    {
        $this->prepaid('2026-06-15 13', 600000);
        $this->credit(5000);
        $this->hourCost('0.0345');
        $this->at('2026-06-15 14:03:27');

        self::assertTrue($this->runTask('terminate')?->successful);

        self::assertSame([4], $this->invoiceSubtotals());
        self::assertSame('paid', DB::table('invoices')->where('client_id', $this->clientId)->value('status'));
        self::assertSame(4996, $this->balance());
        self::assertSame(['2026-06-15T14:00/2026-06-15T14:03/hourly'], $this->windowsRead());
        self::assertStringContainsString('15 June 2026 14:00 to 15 June 2026 14:03 UTC', $this->lines()[0]);
        self::assertSame(0, (int) $this->team()->carry_millionths);
        self::assertNotNull($this->team()->terminated_at);
    }

    public function test_a_prepaid_team_ended_before_the_hourly_run_is_charged_for_the_last_hour_too(): void
    {
        $this->prepaid('2026-06-15 12');
        $this->credit(5000);
        $this->hourCost('0.02');
        $this->at('2026-06-15 14:03:27');

        self::assertTrue($this->runTask('terminate')?->successful);

        self::assertSame([4], $this->invoiceSubtotals());
        self::assertSame(['2026-06-15T13:00/2026-06-15T13:59/hourly', '2026-06-15T14:00/2026-06-15T14:03/hourly'], $this->windowsRead());
        self::assertStringContainsString('2026-06-15 13:00 UTC', $this->lines()[0]);
        self::assertSame('2026-06-15 13', $this->team()->last_billed_hour);
    }

    public function test_a_prepaid_charge_the_credit_cannot_cover_is_raised_as_an_unpaid_invoice(): void
    {
        $this->prepaid('2026-06-15 13');
        $this->credit(100);
        $this->hourCost('3.00');
        $this->at('2026-06-15 14:03:27');

        self::assertTrue($this->runTask('terminate')?->successful);

        $invoice = DB::table('invoices')->where('client_id', $this->clientId)->where('status', '!=', 'draft')->first();
        self::assertNotNull($invoice);
        self::assertSame(300, (int) $invoice->subtotal_minor);
        self::assertSame(100, (int) $invoice->paid_minor);
        self::assertNotSame('paid', $invoice->status);
        self::assertSame(0, $this->balance());
        self::assertNotNull($this->team()->terminated_at);
    }

    public function test_a_prepaid_period_billed_at_termination_is_not_billed_again(): void
    {
        $this->prepaid('2026-06-15 13');
        $this->credit(5000);
        $this->hourCost('0.05');
        $this->answer('DELETE team/' . self::TEAM, ['message' => 'busy'], 409);
        $this->at('2026-06-15 14:03:27');

        self::assertFalse($this->runTask('terminate')?->successful);
        self::assertFalse($this->runTask('terminate')?->successful);
        self::assertSame([5], $this->invoiceSubtotals());

        $this->runBilling('2026-06-15 15:05:00');
        $this->at('2026-06-15 15:20:00');
        self::assertFalse($this->runTask('terminate')?->successful);

        self::assertSame([5, 5, 5], $this->invoiceSubtotals());
        self::assertSame([
            '2026-06-15T14:00/2026-06-15T14:03/hourly',
            '2026-06-15T14:04/2026-06-15T14:59/hourly',
            '2026-06-15T15:00/2026-06-15T15:20/hourly',
        ], $this->windowsRead());
    }

    public function test_usage_that_cannot_be_read_stops_the_team_being_deleted_and_is_retried(): void
    {
        $this->monthly('2026-05');
        $this->answer('GET team-billing/group-by-workspace/*', ['message' => 'unavailable'], 503);
        $this->at('2026-06-15 14:03:27');

        $result = $this->runTask('terminate');

        self::assertFalse($result?->successful);
        self::assertTrue($result->retryable);
        self::assertStringContainsString('not deleted', $result->message);
        self::assertCount(0, $this->sentToHai('DELETE', 'team/' . self::TEAM));
        self::assertNull($this->team()->terminated_at);
        self::assertNull($this->team()->billed_until);
        self::assertSame('2026-05', $this->team()->last_billed_month);

        $this->bill(10.00, 0, 0, 0);
        $this->runPendingTasks();

        self::assertSame([1000], $this->invoiceSubtotals());
        self::assertNotNull($this->team()->terminated_at);
    }

    public function test_an_invoice_keel_refuses_stops_the_team_being_deleted_and_is_retried(): void
    {
        $this->monthly('2026-05');
        $this->bill(10.00, 0, 0, 0);
        $this->keelAnswers['POST /api/v1/invoices'] = [['error' => 'The customer is closed.'], 422];
        $this->at('2026-06-15 14:03:27');

        $result = $this->runTask('terminate');

        self::assertFalse($result?->successful);
        self::assertTrue($result->retryable);
        self::assertStringContainsString('The customer is closed.', $result->message);
        self::assertCount(0, $this->sentToHai('DELETE', 'team/' . self::TEAM));
        self::assertNull($this->team()->billed_until);
        self::assertSame('2026-05', $this->team()->last_billed_month);

        $this->keelAnswers = [];
        $this->runPendingTasks();

        self::assertSame([1000], $this->invoiceSubtotals());
        self::assertNotNull($this->team()->terminated_at);
    }

    public function test_a_monthly_charge_with_no_price_stops_the_team_being_deleted(): void
    {
        $this->monthly('2026-05');
        $this->bill(10.00, 0, 0, 0);
        DB::table('usage_metrics')->update(['is_active' => false]);
        $this->at('2026-06-15 14:03:27');

        $result = $this->runTask('terminate');

        self::assertFalse($result?->successful);
        self::assertStringContainsString('metered usage metric', $result->message);
        self::assertCount(0, $this->sentToHai('DELETE', 'team/' . self::TEAM));
        self::assertNull($this->team()->billed_until);
    }

    public function test_a_prepaid_charge_in_another_currency_stops_the_team_being_deleted(): void
    {
        $this->prepaid('2026-06-15 13');
        $this->credit(5000);
        $this->bill(1.00, 0, 0, 0, 'USD');
        $this->at('2026-06-15 14:03:27');

        $result = $this->runTask('terminate');

        self::assertFalse($result?->successful);
        self::assertStringContainsString('USD', $result->message);
        self::assertCount(0, $this->sentToHai('DELETE', 'team/' . self::TEAM));
        self::assertSame([], $this->invoiceSubtotals());
    }

    public function test_a_team_already_gone_from_hosted_ai_is_ended_without_billing(): void
    {
        $this->monthly('2026-05');
        $this->answer('GET team-billing/group-by-workspace/*', ['message' => 'team not found'], 404);
        $this->answer('GET team/' . self::TEAM, ['message' => 'team not found'], 404);
        $this->answer('DELETE team/' . self::TEAM, ['message' => 'not found'], 404);
        $this->at('2026-06-15 14:03:27');

        self::assertSame('already_done', $this->runTask('terminate')?->status);
        self::assertSame([], $this->invoiceSubtotals());
    }

    public function test_nothing_is_billed_at_termination_without_a_keel_api_key(): void
    {
        $this->monthly('2026-05');
        $this->clearSetting('keel_api_key');
        $this->bill(10.00, 0, 0, 0);
        $this->at('2026-06-15 14:03:27');

        self::assertTrue($this->runTask('terminate')?->successful);
        self::assertSame([], $this->windowsRead());
    }

    public function test_switching_the_add_on_on_again_adds_the_billed_until_column(): void
    {
        $this->monthly('2026-05');
        Schema::table('addon_hostedai_teams', static function (Blueprint $table): void {
            $table->dropColumn('billed_until');
        });

        AddonRegistry::activate($this->tenantId, 'hostedai');

        self::assertTrue(Schema::hasColumn('addon_hostedai_teams', 'billed_until'));
        self::assertNull($this->team()->billed_until);
    }

    public function test_the_add_on_reports_release_1_1_1(): void
    {
        self::assertSame('1.1.1', $this->addon()->version());
    }
}
