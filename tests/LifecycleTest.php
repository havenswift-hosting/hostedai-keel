<?php

declare(strict_types=1);

namespace Tests\HostedAi;

use App\Domain\Extensions\ExtensionKind;
use App\Domain\Extensions\ExtensionRegistry;
use App\Domain\Provisioning\ProvisionRunner;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/HostedAiCase.php';

final class LifecycleTest extends HostedAiCase
{
    public function test_the_extension_loads_as_a_provisioning_module(): void
    {
        $rows = [];

        foreach (ExtensionRegistry::all() as $row) {
            $rows[$row->key] = $row;
        }

        self::assertTrue($rows['hostedai']->isUsable(), (string) $rows['hostedai']->error);
        self::assertSame(ExtensionKind::Provisioning, $rows['hostedai']->kind);
    }

    public function test_the_connection_test_reads_the_pricing_policies(): void
    {
        $result = ProvisionRunner::moduleForServerId($this->serverId)->testConnection();

        self::assertTrue($result->successful);
        self::assertCount(1, $this->sentToHai('GET', 'pricing-policy'));

        $sent = $this->sentToHai('GET', 'pricing-policy')[0];
        self::assertSame('hai-test-key', $sent->header('x-api-key')[0]);
    }

    public function test_the_connection_test_reports_what_hosted_ai_said(): void
    {
        $this->answer('GET pricing-policy', ['message' => 'invalid api key'], 401);

        $result = ProvisionRunner::moduleForServerId($this->serverId)->testConnection();

        self::assertFalse($result->successful);
        self::assertStringContainsString('invalid api key', $result->message);
    }

    public function test_a_server_with_no_api_key_is_refused(): void
    {
        DB::table('servers')->where('id', $this->serverId)->update(['credentials' => null]);

        $result = ProvisionRunner::moduleForServerId($this->serverId)->testConnection();

        self::assertFalse($result->successful);
        self::assertStringContainsString('no hosted·ai API key', $result->message);
        Http::assertNothingSent();
    }

    public function test_the_product_screen_lists_the_add_on_plans(): void
    {
        $this->plan('gpu-large', 'prepaid');

        self::assertSame(['gpu-large' => 'Gpu-large', 'gpu-small' => 'Gpu-small'], ProvisionRunner::moduleForServerId($this->serverId)->plans());
    }

    public function test_create_makes_a_team_with_the_plan_policies_and_records_it(): void
    {
        $result = $this->runTask('create');

        self::assertTrue($result?->successful, (string) $result?->message);

        $post = $this->sentToHai('POST', 'team')[0];
        self::assertSame('#305EFB', $post['color']);
        self::assertTrue($post['has_general_policies']);
        self::assertSame([
            'image_policy_id' => self::IMAGE, 'instance_type_policy_id' => self::INSTANCE, 'pricing_policy_id' => self::PRICING,
            'resource_policy_id' => self::RESOURCE, 'service_policy_id' => self::SERVICE,
        ], $post['general']);
        self::assertSame([['email' => 'ada@example.test', 'name' => 'Ada Keen', 'role' => 'role-admin', 'pre_onboard' => true]], $post['members']);
        self::assertSame('Ada-Keen-' . $this->serviceId, $post['name']);

        $team = $this->team();
        self::assertSame(self::TEAM, $team->team_id);
        self::assertSame('u-1', $team->hai_user_id);
        self::assertSame('monthly', $team->billing_mode);
        self::assertSame(self::TEAM, json_decode((string) DB::table('services')->where('id', $this->serviceId)->value('remote_id'), true)['team_id']);
    }

    public function test_create_twice_does_not_make_a_second_team(): void
    {
        $this->provisioned();

        $result = $this->runTask('create');

        self::assertTrue($result?->successful);
        self::assertSame('already_done', $result->status);
        self::assertCount(0, $this->sentToHai('POST', 'team'));
    }

    public function test_create_is_refused_when_the_product_names_no_plan(): void
    {
        DB::table('products')->where('id', $this->productId)->update(['module_settings' => json_encode(['package' => 'missing'])]);

        $result = $this->runTask('create');

        self::assertFalse($result?->successful);
        self::assertStringContainsString('No hosted·ai plan', $result->message);
        Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), 'hai.example.test'));
    }

    public function test_create_reports_hosted_ai_refusing_the_team(): void
    {
        $this->answer('POST team', ['message' => 'team name already taken'], 400);

        $result = $this->runTask('create');

        self::assertFalse($result?->successful);
        self::assertFalse($result->retryable);
        self::assertStringContainsString('team name already taken', $result->message);
        self::assertNull($this->team());
    }

    public function test_a_hosted_ai_server_error_is_retried(): void
    {
        $this->answer('POST team', ['message' => 'upstream timeout'], 503);

        $result = $this->runTask('create');

        self::assertFalse($result?->successful);
        self::assertTrue($result->retryable);
    }

    public function test_an_existing_hosted_ai_account_is_refused_and_its_team_removed(): void
    {
        $this->answer('GET team/' . self::TEAM . '/members', ['members' => [[
            'user_id' => 'u-9', 'status' => 'active', 'role' => ['label' => 'Team admin'],
            'user' => ['id' => 'u-9', 'email' => 'ada@example.test', 'created_at' => '2025-01-01T09:00:00Z'],
        ]]]);

        $result = $this->runTask('create');

        self::assertFalse($result?->successful);
        self::assertStringContainsString('already belongs to a hosted·ai account', $result->message);
        self::assertCount(1, $this->sentToHai('POST', 'team/' . self::TEAM . '/suspend'));
        self::assertCount(1, $this->sentToHai('DELETE', 'team/' . self::TEAM));
        self::assertSame('', $this->sentToHai('POST', 'team/' . self::TEAM . '/suspend')[0]->body());
        self::assertNull($this->team());
        self::assertSame(0, DB::table('addon_hostedai_cleanup')->count());
    }

    public function test_a_refused_team_that_cannot_be_deleted_is_queued_and_removed_later(): void
    {
        $this->answer('GET team/' . self::TEAM . '/members', ['members' => [[
            'user_id' => 'u-9', 'status' => 'active',
            'user' => ['id' => 'u-9', 'email' => 'ada@example.test', 'created_at' => '2025-01-01T09:00:00Z'],
        ]]]);
        $this->answer('DELETE team/' . self::TEAM, ['message' => 'busy'], 409);

        self::assertFalse($this->runTask('create')?->successful);
        self::assertSame(1, DB::table('addon_hostedai_cleanup')->count());

        $this->answer('DELETE team/' . self::TEAM, ['message' => 'deleted']);
        $this->addon()->often($this->context());

        self::assertSame(0, DB::table('addon_hostedai_cleanup')->count());
    }

    public function test_an_existing_account_is_linked_when_the_customer_has_verified_that_email(): void
    {
        DB::table('client_users')->where('id', $this->userId)->update(['email_verified_at' => now()]);
        $this->answer('GET team/' . self::TEAM . '/members', ['members' => [[
            'user_id' => 'u-9', 'status' => 'active',
            'user' => ['id' => 'u-9', 'email' => 'ada@example.test', 'created_at' => '2025-01-01T09:00:00Z'],
        ]]]);

        $result = $this->runTask('create');

        self::assertTrue($result?->successful, (string) $result?->message);
        self::assertSame('u-9', $this->team()->hai_user_id);
    }

    public function test_suspend_and_unsuspend_send_an_empty_body(): void
    {
        $this->provisioned();

        self::assertTrue($this->runTask('suspend')?->successful);
        self::assertTrue($this->runTask('unsuspend')?->successful);

        self::assertSame('', $this->sentToHai('POST', 'team/' . self::TEAM . '/suspend')[0]->body());
        self::assertSame('', $this->sentToHai('POST', 'team/' . self::TEAM . '/unsuspend')[0]->body());
    }

    public function test_unsuspending_an_active_team_is_already_done(): void
    {
        $this->provisioned();
        $this->answer('POST team/' . self::TEAM . '/unsuspend', ['message' => 'team is already active'], 400);

        $result = $this->runTask('unsuspend');

        self::assertTrue($result?->successful);
        self::assertSame('already_done', $result->status);
    }

    public function test_a_failed_suspend_is_reported(): void
    {
        $this->provisioned();
        $this->answer('POST team/' . self::TEAM . '/suspend', ['message' => 'forbidden'], 403);

        $result = $this->runTask('suspend');

        self::assertFalse($result?->successful);
        self::assertStringContainsString('forbidden', $result->message);
    }

    public function test_terminate_deletes_the_team_and_a_missing_team_is_already_gone(): void
    {
        $this->provisioned();

        self::assertTrue($this->runTask('terminate')?->successful);
        self::assertNotNull($this->team()->terminated_at);

        $this->answer('DELETE team/' . self::TEAM, ['message' => 'not found'], 404);

        self::assertSame('already_done', $this->runTask('terminate')?->status);
    }

    public function test_a_service_with_no_team_is_refused(): void
    {
        $result = $this->runTask('suspend');

        self::assertFalse($result?->successful);
        self::assertStringContainsString('no hosted·ai team', $result->message);
    }

    public function test_change_package_assigns_every_policy_of_the_new_plan(): void
    {
        $this->provisioned();
        $this->plan('gpu-large', 'monthly', 100, ['pricing_policy_id' => self::PRICING, 'image_policy_id' => 'not-a-uuid']);
        DB::table('products')->where('id', $this->productId)->update(['module_settings' => json_encode(['package' => 'gpu-large'])]);
        $this->answer('POST resource-policy/assign-team', ['message' => 'team already linked to this resource policy'], 400);
        $this->answer('POST policy/service/assign-team', ['errors' => [['detail' => 'Team already assigned to policy']]], 400);

        $result = $this->runTask('change_package');

        self::assertTrue($result?->successful, (string) $result?->message);
        self::assertSame(['team_id' => self::TEAM], $this->sentToHai('POST', 'pricing-policy/' . self::PRICING . '/assign-team')[0]->data());
        self::assertSame(['policy_id' => self::RESOURCE, 'team_id' => self::TEAM], $this->sentToHai('POST', 'resource-policy/assign-team')[0]->data());
        self::assertCount(1, $this->sentToHai('POST', 'policy/instance-type/assign-team'));
        self::assertCount(0, $this->sentToHai('POST', 'policy/image/assign-team'));
        self::assertSame('gpu-large', $this->team()->plan_code);
    }

    public function test_change_package_reports_each_policy_hosted_ai_refused(): void
    {
        $this->provisioned();
        $this->answer('POST policy/image/assign-team', ['message' => 'image policy not found'], 404);

        $result = $this->runTask('change_package');

        self::assertFalse($result?->successful);
        self::assertStringContainsString('image: image policy not found', $result->message);
    }

    public function test_a_password_change_is_not_offered(): void
    {
        $this->provisioned();

        self::assertSame('not_supported', ProvisionRunner::moduleForServerId($this->serverId)
            ->changePassword(new \App\Domain\Provisioning\ProvisionRequest($this->serviceId, '', ''), 'x')->status);
    }

    public function test_the_customer_signs_in_with_a_team_login_link(): void
    {
        $this->provisioned();

        $result = app(ProvisionRunner::class)->panelLoginFor($this->serviceId, '203.0.113.5');

        self::assertTrue($result->successful, $result->message);
        self::assertSame('https://hai.example.test/sso/one-time-abc', $result->value('url'));
        self::assertSame(['email' => 'ada@example.test', 'team_id' => self::TEAM], $this->sentToHai('POST', 'login-link')[0]->data());
    }

    public function test_an_older_platform_falls_back_to_a_one_time_login_for_an_active_member(): void
    {
        $this->provisioned();
        $this->answer('POST login-link', '404 page not found', 404);
        $this->answer('POST create-otl', ['url' => 'https://hai.example.test/otl/xyz'], 201);

        $result = app(ProvisionRunner::class)->panelLoginFor($this->serviceId);

        self::assertSame('https://hai.example.test/otl/xyz', $result->value('url'));
        self::assertSame(['email' => 'ada@example.test', 'send_email_invite' => false], $this->sentToHai('POST', 'create-otl')[0]->data());
    }

    public function test_the_fallback_is_refused_for_somebody_no_longer_in_the_team(): void
    {
        $this->provisioned();
        $this->answer('POST login-link', '404 page not found', 404);
        $this->answer('GET team/' . self::TEAM . '/members', ['members' => []]);

        $result = app(ProvisionRunner::class)->panelLoginFor($this->serviceId);

        self::assertFalse($result->successful);
        self::assertCount(0, $this->sentToHai('POST', 'create-otl'));
    }

    public function test_a_json_refusal_of_the_login_link_is_not_bypassed(): void
    {
        $this->provisioned();
        $this->answer('POST login-link', ['message' => 'user is not an active member of this team'], 404);

        $result = app(ProvisionRunner::class)->panelLoginFor($this->serviceId);

        self::assertFalse($result->successful);
        self::assertCount(0, $this->sentToHai('POST', 'create-otl'));
    }

    public function test_a_service_moved_to_another_customer_cannot_sign_in_as_the_old_one(): void
    {
        $this->provisioned();
        $other = (int) DB::table('clients')->insertGetId([
            'tenant_id' => $this->tenantId, 'first_name' => 'Bo', 'last_name' => 'Other', 'email' => 'bo@example.test',
            'country' => 'GB', 'currency' => 'GBP', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('services')->where('id', $this->serviceId)->update(['client_id' => $other]);

        $result = app(ProvisionRunner::class)->panelLoginFor($this->serviceId);

        self::assertFalse($result->successful);
        self::assertCount(0, $this->sentToHai('POST', 'login-link'));
    }
}
