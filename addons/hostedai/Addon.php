<?php

declare(strict_types=1);

namespace Keel\Addons\hostedai;

use App\Domain\Access\ClientArea;
use App\Domain\Addons\AddonContext;
use App\Domain\Addons\FillsSlots;
use App\Domain\Addons\KeelAddon;
use App\Domain\Addons\ListensToKeel;
use App\Domain\Addons\NamesPageAreas;
use App\Domain\Addons\RunsOften;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

require_once __DIR__ . '/src/Tables.php';
require_once __DIR__ . '/src/KeelApi.php';
require_once __DIR__ . '/src/Billing.php';
require_once __DIR__ . '/src/Screens.php';

final class Addon implements KeelAddon, ListensToKeel, RunsOften, FillsSlots, NamesPageAreas
{
    public function key(): string
    {
        return 'hostedai';
    }

    public function name(): string
    {
        return 'hosted·ai billing';
    }

    public function version(): string
    {
        return '1.1.1';
    }

    public function author(): string
    {
        return 'Havenswift Hosting Ltd';
    }

    public function description(): string
    {
        return 'Plans, monthly usage and prepaid hourly billing for the hosted·ai module.';
    }

    public function settings(): array
    {
        return [
            ['key' => 'keel_api_key', 'label' => 'Keel API key', 'type' => 'password', 'help' => 'A key from Settings, API keys with the scopes clients.view, credit.manage, invoices.view, invoices.issue, services.edit and services.suspend.'],
            ['key' => 'keel_api_url', 'label' => 'Keel API address', 'type' => 'text', 'help' => 'Leave empty to use this installation\'s own address followed by /api/v1.'],
            ['key' => 'usage_metric', 'label' => 'Metered usage key for monthly billing', 'type' => 'text', 'default' => 'hostedai', 'help' => 'The key of the metric on Infrastructure, Metered usage that prices one unit of hosted·ai cost.'],
        ];
    }

    public function activate(AddonContext $context): void
    {
        Tables::create();
    }

    public function deactivate(AddonContext $context): void
    {
    }

    public function screen(AddonContext $context): ?string
    {
        return (new Screens($context))->index()->html;
    }

    public function hooks(): array
    {
        return ['invoice.paid', 'service.suspended', 'service.unsuspended'];
    }

    public function on(string $hook, array $payload, AddonContext $context): void
    {
        if ($hook === 'invoice.paid') {
            $this->afterPayment((int) ($payload['invoice_id'] ?? 0), $context);

            return;
        }

        $team = DB::table(Tables::TEAMS)->where('tenant_id', $context->tenantId)->where('service_id', (int) ($payload['service_id'] ?? 0))->first();

        if ($team === null) {
            return;
        }

        if ($hook === 'service.unsuspended') {
            DB::table(Tables::TEAMS)->where('id', $team->id)->update(['suspended_reason' => null, 'updated_at' => now()]);
        } elseif ($team->suspended_reason === null && ($payload['reason'] ?? '') !== Billing::REASON) {
            DB::table(Tables::TEAMS)->where('id', $team->id)->update(['suspended_reason' => 'external', 'updated_at' => now()]);
        }
    }

    public function often(AddonContext $context): void
    {
        (new Billing($context))->run(CarbonImmutable::now('UTC'), microtime(true) + 50);
    }

    /** Bills a service's usage not yet billed, up to now, before its team is deleted; throws when it cannot be billed. */
    public function billTermination(int $serviceId, AddonContext $context): void
    {
        (new Billing($context))->terminate($serviceId, CarbonImmutable::now('UTC'));
    }

    public function slots(): array
    {
        return ['client.service', 'admin.service'];
    }

    public function panel(string $slot, array $context, AddonContext $addon): ?string
    {
        $screens = new Screens($addon);
        $id      = (int) ($context['service_id'] ?? 0);

        return $slot === 'client.service' ? $screens->customerPanel($id) : $screens->staffPanel($id);
    }

    public function adminPage(string $path, Request $request, AddonContext $context, int $adminId): mixed
    {
        $screens = new Screens($context);
        $parts   = explode('/', trim($path, '/'));

        return match (true) {
            $path === ''                                            => $screens->index(),
            $parts[0] === 'plans' && isset($parts[1])               => $screens->planPage($parts[1], $request, new Billing($context)),
            $parts[0] === 'service' && ctype_digit($parts[1] ?? '') => $screens->staffServicePage((int) $parts[1], $request, new Billing($context)),
            default                                                 => null,
        };
    }

    public function clientPage(string $path, Request $request, AddonContext $context, int $clientId, ?int $clientUserId): mixed
    {
        $parts = explode('/', trim($path, '/'));

        if ($parts[0] !== 'service' || ! ctype_digit($parts[1] ?? '') || ! $request->isMethod('GET')) {
            return null;
        }

        return (new Screens($context))->customerPage((int) $parts[1], $clientId, new Billing($context));
    }

    public function clientPageArea(string $path, AddonContext $context): string
    {
        return ClientArea::SERVICES;
    }

    public function publicPage(string $path, Request $request, AddonContext $context): mixed
    {
        return null;
    }

    public function api(string $path, Request $request, AddonContext $context, object $apiKey): mixed
    {
        return null;
    }

    public function clientMenu(AddonContext $context, int $clientId, ?int $clientUserId): array
    {
        return [];
    }

    public function apiScopes(): array
    {
        return [];
    }

    private function afterPayment(int $invoiceId, AddonContext $context): void
    {
        $this->unsuspendFunded($invoiceId, $context);

        $done = false;
        app()->terminating(function () use (&$done, $invoiceId, $context): void {
            if (! $done) {
                $done = true;
                $this->unsuspendFunded($invoiceId, $context);
            }
        });
    }

    /** Brings back this invoice's customer's teams suspended for their balance, where credit now covers them. */
    private function unsuspendFunded(int $invoiceId, AddonContext $context): void
    {
        $billing = new Billing($context);
        $keel    = new KeelApi($context);

        if ($invoiceId <= 0 || ! $keel->configured()) {
            return;
        }

        try {
            $clientId = $keel->invoiceClient($invoiceId);
            $teams    = DB::table(Tables::TEAMS)
                ->where('tenant_id', $context->tenantId)
                ->where('client_id', $clientId)
                ->where('suspended_reason', 'balance')
                ->whereNull('terminated_at')
                ->get();

            foreach ($teams as $team) {
                $billing->unsuspendIfFunded($team);
            }
        } catch (Throwable $e) {
            Log::warning('hostedai: after payment of invoice ' . $invoiceId . ': ' . $e->getMessage());
        }
    }
}
