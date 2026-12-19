<?php

declare(strict_types=1);

namespace Tests\HostedAi;

use App\Domain\Access\ApiKeys;
use App\Domain\Access\Grant;
use App\Domain\Addons\AddonContext;
use App\Domain\Addons\AddonRegistry;
use App\Domain\Extensions\ExtensionRegistry;
use App\Domain\Provisioning\ProvisionRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

abstract class HostedAiCase extends TestCase
{
    use RefreshDatabase;

    protected const HAI  = 'https://hai.example.test/api/';
    protected const KEEL = 'https://keel.example.test/api/v1';
    protected const TEAM = '6f1d2c3b-0000-4000-8000-00000000a001';

    protected const PRICING  = '11111111-1111-4111-8111-111111111111';
    protected const RESOURCE = '22222222-2222-4222-8222-222222222222';
    protected const SERVICE  = '33333333-3333-4333-8333-333333333333';
    protected const INSTANCE = '44444444-4444-4444-8444-444444444444';
    protected const IMAGE    = '55555555-5555-4555-8555-555555555555';

    protected int $tenantId;
    protected int $adminId;
    protected int $clientId;
    protected int $userId;
    protected int $serverId;
    protected int $productId;
    protected int $serviceId;

    /** Answers for hosted·ai requests, keyed by "METHOD path" with the query left off. */
    protected array $hai = [];

    /** Answers that replace Keel's own for its REST API, keyed by "METHOD path" with the query left off. */
    protected array $keelAnswers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantId = (int) DB::table('tenants')->insertGetId([
            'name' => 'Host', 'slug' => 'host', 'country' => 'GB', 'base_currency' => 'GBP',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        config([
            'platform.tenant_id'                    => $this->tenantId,
            'platform.provisioning.safe_mode'       => false,
            'platform.provisioning.allow_servers'   => [],
            'platform.provisioning.allow_clients'   => [],
            'platform.provisioning.blocked_actions' => [],
        ]);

        $this->grantLicence([], $this->tenantId);

        $this->adminId = (int) DB::table('admin_users')->insertGetId([
            'tenant_id' => $this->tenantId, 'name' => 'Sam', 'email' => 'sam@example.test',
            'password' => Hash::make('x'), 'is_active' => true, 'role' => 'admin',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->clientId = (int) DB::table('clients')->insertGetId([
            'tenant_id' => $this->tenantId, 'first_name' => 'Ada', 'last_name' => 'Keen', 'email' => 'ada@example.test',
            'country' => 'GB', 'currency' => 'GBP', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->userId = (int) DB::table('client_users')->insertGetId([
            'tenant_id' => $this->tenantId, 'first_name' => 'Ada', 'last_name' => 'Keen', 'email' => 'ada@example.test',
            'password' => Hash::make('x'), 'email_verified_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('client_user_permissions')->insert([
            'client_user_id' => $this->userId, 'client_id' => $this->clientId, 'is_owner' => true,
            'permissions' => json_encode(['*']), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->serverId = (int) DB::table('servers')->insertGetId([
            'tenant_id' => $this->tenantId, 'name' => 'gpu1', 'module' => 'hostedai',
            'hostname' => 'hai.example.test', 'secure' => true, 'username' => 'api',
            'credentials' => Crypt::encryptString('hai-test-key'), 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->productId = (int) DB::table('products')->insertGetId([
            'tenant_id' => $this->tenantId, 'name' => 'GPU team', 'kind' => 'hosting',
            'provision_module' => 'hostedai', 'module_settings' => json_encode(['package' => 'gpu-small']),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->serviceId = (int) DB::table('services')->insertGetId([
            'tenant_id' => $this->tenantId, 'client_id' => $this->clientId,
            'product_id' => $this->productId, 'server_id' => $this->serverId,
            'label' => 'GPU team', 'currency' => 'GBP', 'recurring_minor' => 0,
            'cycle_count' => 1, 'cycle_unit' => 'month', 'status' => 'active',
            'registered_on' => now()->subDays(40)->toDateString(), 'next_due_on' => now()->addDays(20)->toDateString(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        config()->set('platform.extensions.path', $this->signedCopyOf(dirname(__DIR__) . '/extensions', 'extension'));
        ExtensionRegistry::forget();

        config(['platform.addons.path' => $this->signedCopyOf(dirname(__DIR__) . '/addons', 'addon'), 'platform.addons.enabled' => true]);
        Cache::flush();
        AddonRegistry::activate($this->tenantId, 'hostedai');

        $this->settings(['keel_api_key' => ApiKeys::create($this->tenantId, 'hosted·ai', [
            Grant::CLIENTS_VIEW, Grant::CREDIT_MANAGE, Grant::INVOICES_VIEW, Grant::INVOICES_ISSUE, Grant::SERVICES_EDIT, Grant::SERVICES_SUSPEND,
        ])['token'], 'keel_api_url' => self::KEEL, 'usage_metric' => 'hostedai']);

        $this->plan('gpu-small', 'monthly');
        $this->fakeApis();
    }

    protected function settings(array $values): void
    {
        $entry = AddonRegistry::activeByKey($this->tenantId, 'hostedai');
        AddonRegistry::saveSettings($this->tenantId, $entry['addon'], $values + $this->context()->allSettings());
    }

    protected function clearSetting(string $key): void
    {
        $where    = DB::table('installed_addons')->where('tenant_id', $this->tenantId)->where('addon_key', 'hostedai');
        $settings = json_decode((string) $where->value('settings'), true);
        unset($settings[$key]);
        $where->update(['settings' => json_encode($settings)]);
    }

    protected function context(): AddonContext
    {
        return new AddonContext($this->tenantId, 'hostedai');
    }

    protected function addon(): object
    {
        return AddonRegistry::activeByKey($this->tenantId, 'hostedai')['addon'];
    }

    protected function plan(string $code, string $mode, int $minimum = 100, array $policies = []): void
    {
        DB::table('addon_hostedai_plans')->insert($policies + [
            'tenant_id' => $this->tenantId, 'code' => $code, 'name' => ucfirst($code), 'server_id' => null,
            'pricing_policy_id' => self::PRICING, 'resource_policy_id' => self::RESOURCE, 'service_policy_id' => self::SERVICE,
            'instance_type_policy_id' => self::INSTANCE, 'image_policy_id' => self::IMAGE, 'color' => '#305EFB',
            'billing_mode' => $mode, 'min_balance_minor' => $minimum, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A service that already has its team, as a successful create leaves it. */
    protected function provisioned(string $mode = 'monthly', ?string $createdAt = null): object
    {
        DB::table('services')->where('id', $this->serviceId)->update(['remote_id' => json_encode([
            'team_id' => self::TEAM, 'member_email' => 'ada@example.test', 'member_id' => 'u-1',
        ])]);

        DB::table('addon_hostedai_teams')->insert([
            'tenant_id' => $this->tenantId, 'service_id' => $this->serviceId, 'client_id' => $this->clientId,
            'server_id' => $this->serverId, 'team_id' => self::TEAM, 'email' => 'ada@example.test', 'hai_user_id' => 'u-1',
            'plan_code' => 'gpu-small', 'billing_mode' => $mode, 'created_at' => $createdAt ?? '2026-01-01 00:00:00', 'updated_at' => now(),
        ]);

        return DB::table('addon_hostedai_teams')->where('service_id', $this->serviceId)->first();
    }

    protected function team(): ?object
    {
        return DB::table('addon_hostedai_teams')->where('service_id', $this->serviceId)->first();
    }

    protected function runTask(string $action): ?\App\Domain\Provisioning\ProvisionResult
    {
        $taskId = (int) DB::table('provision_tasks')->insertGetId([
            'tenant_id' => $this->tenantId, 'service_id' => $this->serviceId, 'server_id' => $this->serverId,
            'action' => $action, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return app(ProvisionRunner::class)->runTask($taskId);
    }

    protected function runPendingTasks(): void
    {
        foreach (DB::table('provision_tasks')->where('status', 'pending')->pluck('id') as $id) {
            app(ProvisionRunner::class)->runTask((int) $id);
        }
    }

    protected function credit(int $minor): void
    {
        $this->withHeader('X-Keel-Key', (string) $this->context()->setting('keel_api_key'))
            ->postJson('/api/v1/clients/' . $this->clientId . '/credit', ['amount_minor' => $minor, 'reason' => 'Funds added'])
            ->assertCreated();
        $this->flushHeaders();
    }

    protected function answer(string $key, mixed $body, int $status = 200): void
    {
        $this->hai[$key] = [$body, $status];
    }

    protected function sentToHai(string $method, string $path): array
    {
        return Http::recorded(static fn (Request $r): bool => $r->method() === $method
            && strtok($r->url(), '?') === self::HAI . $path)->map(static fn (array $pair): Request => $pair[0])->values()->all();
    }

    private function fakeApis(): void
    {
        $this->answer('GET pricing-policy', [['policy' => ['id' => self::PRICING, 'name' => 'Standard GPU']]]);
        $this->answer('GET resource-policy', [['id' => self::RESOURCE, 'name' => 'Small']]);
        $this->answer('GET policy/service', [['id' => self::SERVICE, 'name' => 'Default services']]);
        $this->answer('GET policy/instance-type', [['id' => self::INSTANCE, 'name' => 'All types']]);
        $this->answer('GET policy/image', [['id' => self::IMAGE, 'name' => 'All images']]);
        $this->answer('GET roles', ['roles' => [['id' => 'role-member', 'name' => 'team_member'], ['id' => 'role-admin', 'name' => 'team_admin']]]);
        $this->answer('POST team', ['id' => self::TEAM]);
        $this->answer('GET team/' . self::TEAM, ['team' => ['name' => 'Ada-Keen-1', 'is_suspended' => false, 'created_at' => '2026-03-01T10:00:00.000100Z']]);
        $this->answer('GET team/' . self::TEAM . '/members', ['members' => [[
            'user_id' => 'u-1', 'status' => 'active', 'role' => ['label' => 'Team admin'], 'invited_at' => '2026-03-01T10:00:00Z',
            'user' => ['id' => 'u-1', 'email' => 'ada@example.test', 'created_at' => '2026-03-01T10:00:00.000200Z'],
        ]]]);
        $this->answer('GET team/' . self::TEAM . '/resource-overview', [
            'gpus' => ['used' => 2, 'available' => 8], 'memory' => ['used' => 64, 'available' => -1],
        ]);
        $this->answer('POST team/' . self::TEAM . '/suspend', ['message' => 'ok']);
        $this->answer('POST team/' . self::TEAM . '/unsuspend', ['message' => 'ok']);
        $this->answer('DELETE team/' . self::TEAM, ['message' => 'deleted']);
        $this->answer('POST pricing-policy/' . self::PRICING . '/assign-team', ['message' => 'ok']);
        $this->answer('POST resource-policy/assign-team', ['message' => 'ok']);
        $this->answer('POST policy/service/assign-team', ['message' => 'ok']);
        $this->answer('POST policy/instance-type/assign-team', ['message' => 'ok']);
        $this->answer('POST policy/image/assign-team', ['message' => 'ok']);
        $this->answer('POST login-link', ['url' => 'https://hai.example.test/sso/one-time-abc']);
        $this->bill(0.0, 0.0, 0.0, 0.0);

        Http::fake([
            'hai.example.test/*' => function (Request $request) {
                $path = substr((string) strtok($request->url(), '?'), strlen(self::HAI));
                $key  = $request->method() . ' ' . $path;

                foreach ($this->hai as $pattern => [$body, $status]) {
                    if ($pattern === $key || (str_ends_with($pattern, '*') && str_starts_with($key, substr($pattern, 0, -1)))) {
                        return is_string($body) ? Http::response($body, $status, ['Content-Type' => 'text/plain']) : Http::response($body, $status);
                    }
                }

                return Http::response(['message' => 'not faked: ' . $key], 599);
            },
            'keel.example.test/*' => function (Request $request) {
                $path     = substr($request->url(), strlen('https://keel.example.test'));

                if (isset($this->keelAnswers[$request->method() . ' ' . strtok($path, '?')])) {
                    return Http::response(...$this->keelAnswers[$request->method() . ' ' . strtok($path, '?')]);
                }

                $response = $this->call($request->method(), $path, [], [], [], [
                    'HTTP_X_KEEL_KEY' => $request->header('X-Keel-Key')[0] ?? '',
                    'HTTP_ACCEPT'     => 'application/json',
                    'CONTENT_TYPE'    => 'application/json',
                ], $request->body());

                return Http::response((string) $response->getContent(), $response->getStatusCode(), ['Content-Type' => 'application/json']);
            },
        ]);
    }

    /** What hosted·ai reports one team cost: one instance, shared storage, a GPU pool and team-level use. */
    protected function bill(float $compute, float $storage, float $pool, float $metrics, string $currency = 'GBP', float $monthlyFee = 0.0): void
    {
        $this->answer('GET team-billing/group-by-workspace/*', [
            'currency_code' => $currency, 'currency_symbol' => '£', 'monthly_cost' => $monthlyFee,
            'billing_by_workspace' => $compute > 0 ? [[
                'workspace_name' => 'Main',
                'instances' => ['i-1' => ['instance_name' => 'trainer', 'intervals' => ['h1' => [
                    'Resources' => ['CPU' => ['cost' => $compute / 2], 'GPU' => ['cost' => $compute / 2 - 0.1], 'total_cost' => ['cost' => 999]],
                    'Services'  => [['cost' => 0.05]],
                    'pci_dev'   => [['cost' => 0.05]],
                ]]]],
            ]] : [],
        ]);
        $this->answer('GET team-billing/shared-storage/*', ['details' => $storage > 0 ? ['vol-1' => ['storage_name' => 'datasets', 'intervals' => ['a' => ['cost' => $storage, 'hours' => 1]]]] : []]);
        $this->answer('GET team-billing/gpuaas-pool/*', ['details' => $pool > 0 ? ['pool-a' => ['model_type' => 'H100', 'vendor_type' => 'NVIDIA', 'intervals' => ['a' => ['interval_cost' => $pool]]]] : []]);
        $this->answer('GET team-billing/*', ['team_metrics' => ['a' => ['total_cost' => $metrics]]]);
    }
}
