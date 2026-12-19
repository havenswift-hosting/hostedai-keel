<?php

declare(strict_types=1);

namespace Tests\HostedAi;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require_once __DIR__ . '/HostedAiCase.php';

final class ScreensTest extends HostedAiCase
{
    private function asCustomer(?int $userId = null, ?int $clientId = null): self
    {
        return $this->withSession(['client_user_id' => $userId ?? $this->userId, 'client_id' => $clientId ?? $this->clientId]);
    }

    private function asStaff(): self
    {
        return $this->withSession(['admin_id' => $this->adminId]);
    }

    public function test_the_customer_service_page_shows_the_prepaid_wallet(): void
    {
        DB::table('addon_hostedai_plans')->where('code', 'gpu-small')->update(['billing_mode' => 'prepaid', 'min_balance_minor' => 500]);
        $this->provisioned('prepaid');
        DB::table('addon_hostedai_teams')->where('service_id', $this->serviceId)->update([
            'balance_minor' => 800, 'balance_currency' => 'GBP', 'last_billed_hour' => '2026-05-10 13',
        ]);

        $this->asCustomer()->get('/account/services/' . $this->serviceId)
            ->assertOk()
            ->assertSee('Prepaid from your account credit, charged hourly', false)
            ->assertSee('8.00 GBP', false)
            ->assertSee('Your account credit is running low.', false)
            ->assertSee('/account/addons/hostedai/service/' . $this->serviceId, false);
    }

    public function test_monthly_billing_is_described_as_invoiced_on_the_first(): void
    {
        $this->provisioned('monthly');

        $this->asCustomer()->get('/account/services/' . $this->serviceId)
            ->assertOk()
            ->assertSee('Monthly, invoiced on the 1st for the month before', false);

        $this->asStaff()->get('/admin/addons/hostedai/page/service/' . $this->serviceId)
            ->assertOk()
            ->assertSee('Monthly, invoiced on the 1st for the month before', false)
            ->assertDontSee('renewal invoice', false);

        $this->asStaff()->get('/admin/addons/hostedai/page/plans/new')
            ->assertOk()
            ->assertSee('Monthly, invoiced on the 1st for the month before', false)
            ->assertDontSee('renewal invoice', false);
    }

    public function test_the_customer_is_told_why_a_balance_suspension_happened(): void
    {
        $this->provisioned('prepaid');
        DB::table('addon_hostedai_teams')->where('service_id', $this->serviceId)->update(['suspended_reason' => 'balance', 'balance_minor' => 0]);
        DB::table('services')->where('id', $this->serviceId)->update(['status' => 'suspended']);

        $this->asCustomer()->get('/account/services/' . $this->serviceId)
            ->assertOk()
            ->assertSee('suspended because your account credit ran low', false);
    }

    public function test_the_customer_sees_resources_and_team_members(): void
    {
        $this->provisioned();
        DB::table('servers')->where('id', $this->serverId)->update(['settings' => json_encode(['module_settings' => ['login_url' => 'https://gpu.example.test']])]);

        $this->asCustomer()->get('/account/addons/hostedai/service/' . $this->serviceId)
            ->assertOk()
            ->assertSee('Gpus', false)
            ->assertSee('25.0%', false)
            ->assertSee('Unlimited', false)
            ->assertSee('ada@example.test', false)
            ->assertSee('Team admin', false)
            ->assertSee('https://gpu.example.test', false);
    }

    public function test_another_customer_cannot_read_the_team(): void
    {
        $this->provisioned();
        $other = (int) DB::table('clients')->insertGetId([
            'tenant_id' => $this->tenantId, 'first_name' => 'Bo', 'last_name' => 'Other', 'email' => 'bo@example.test',
            'country' => 'GB', 'currency' => 'GBP', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $user = (int) DB::table('client_users')->insertGetId([
            'tenant_id' => $this->tenantId, 'first_name' => 'Bo', 'last_name' => 'Other', 'email' => 'bo@example.test',
            'password' => Hash::make('x'), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('client_user_permissions')->insert([
            'client_user_id' => $user, 'client_id' => $other, 'is_owner' => true,
            'permissions' => json_encode(['*']), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->asCustomer($user, $other)->get('/account/addons/hostedai/service/' . $this->serviceId)->assertNotFound();
        self::assertCount(0, $this->sentToHai('GET', 'team/' . self::TEAM));
    }

    public function test_the_customer_page_says_so_when_hosted_ai_is_down(): void
    {
        $this->provisioned();
        $this->answer('GET team/' . self::TEAM, ['message' => 'down'], 502);

        $this->asCustomer()->get('/account/addons/hostedai/service/' . $this->serviceId)
            ->assertOk()
            ->assertSee('could not be reached just now', false);
    }

    public function test_the_customer_signs_in_through_keels_own_button(): void
    {
        $this->provisioned();

        $this->asCustomer()->post('/account/services/' . $this->serviceId . '/panel')
            ->assertRedirectContains('https://hai.example.test/sso/one-time-abc');
    }

    public function test_staff_see_the_billing_state_on_the_service(): void
    {
        $this->provisioned('prepaid');
        DB::table('addon_hostedai_teams')->where('service_id', $this->serviceId)->update(['suspended_reason' => 'external', 'last_error' => 'hosted·ai billing could not be read']);

        $this->asStaff()->get('/admin/services/' . $this->serviceId)
            ->assertOk()
            ->assertSee(self::TEAM, false)
            ->assertSee('No, suspended by staff or by an overdue invoice', false)
            ->assertSee('hosted·ai billing could not be read', false);
    }

    public function test_staff_switch_a_team_between_billing_modes(): void
    {
        $this->provisioned('monthly');

        $this->asStaff()->get('/admin/addons/hostedai/page/service/' . $this->serviceId)
            ->assertOk()
            ->assertSee('Gpus', false);

        $this->asStaff()->post('/admin/addons/hostedai/page/service/' . $this->serviceId, ['billing_mode' => 'prepaid'])
            ->assertOk()
            ->assertSee('Billing mode changed to prepaid', false);

        $team = $this->team();
        self::assertSame('prepaid', $team->billing_mode);
        self::assertNotNull($team->last_billed_hour);
    }

    public function test_staff_add_a_plan_from_the_policies_hosted_ai_offers(): void
    {
        $this->asStaff()->get('/admin/addons/hostedai/page/plans/new')
            ->assertOk()
            ->assertSee('Standard GPU', false)
            ->assertSee('All images', false);

        $this->asStaff()->post('/admin/addons/hostedai/page/plans/new', [
            'name' => 'GPU large', 'code' => 'gpu-large', 'server_id' => (string) $this->serverId,
            'pricing_policy_id' => self::PRICING, 'resource_policy_id' => self::RESOURCE, 'service_policy_id' => '',
            'instance_type_policy_id' => '', 'image_policy_id' => self::IMAGE, 'color' => '#FF5738',
            'billing_mode' => 'prepaid', 'min_balance' => '2.50',
        ])->assertOk()->assertSee('GPU large', false);

        $plan = DB::table('addon_hostedai_plans')->where('code', 'gpu-large')->first();
        self::assertSame('prepaid', $plan->billing_mode);
        self::assertSame(250, (int) $plan->min_balance_minor);
        self::assertSame('#FF5738', $plan->color);
        self::assertSame($this->serverId, (int) $plan->server_id);
    }

    public function test_the_plan_form_offers_only_general_policies(): void
    {
        $this->answer('GET pricing-policy', [
            ['policy' => ['id' => self::PRICING, 'name' => 'Standard GPU', 'nature' => 'general']],
            ['policy' => ['id' => '66666666-6666-4666-8666-666666666666', 'name' => 'Bare metal pricing', 'nature' => 'baremetal']],
        ]);
        $this->answer('GET resource-policy', [
            ['id' => self::RESOURCE, 'name' => 'Small', 'nature' => 'general'],
            ['id' => '77777777-7777-4777-8777-777777777777', 'name' => 'Bare metal resources', 'nature' => 'baremetal'],
        ]);

        $this->asStaff()->get('/admin/addons/hostedai/page/plans/new')
            ->assertOk()
            ->assertSee('Standard GPU', false)
            ->assertSee('Small', false)
            ->assertDontSee('Bare metal pricing', false)
            ->assertDontSee('Bare metal resources', false);
    }

    public function test_a_plan_without_its_policies_or_with_a_taken_code_is_refused(): void
    {
        $this->asStaff()->post('/admin/addons/hostedai/page/plans/new', [
            'name' => 'Copy', 'code' => 'gpu-small', 'pricing_policy_id' => '', 'resource_policy_id' => '', 'min_balance' => '-1',
        ])->assertOk()
            ->assertSee('Another plan already has that code.', false)
            ->assertSee('A plan needs a pricing policy and a resource policy.', false)
            ->assertSee('The minimum balance is an amount of zero or more.', false);

        self::assertSame(1, DB::table('addon_hostedai_plans')->count());
    }

    public function test_the_plan_form_takes_ids_by_hand_when_hosted_ai_cannot_list_them(): void
    {
        $this->answer('GET pricing-policy', ['message' => 'down'], 503);

        $this->asStaff()->get('/admin/addons/hostedai/page/plans/new')
            ->assertOk()
            ->assertSee('enter the policy ids by hand', false);
    }

    public function test_staff_delete_a_plan(): void
    {
        $id = (int) DB::table('addon_hostedai_plans')->where('code', 'gpu-small')->value('id');

        $this->asStaff()->post('/admin/addons/hostedai/page/plans/' . $id, ['delete' => '1'])->assertOk();

        self::assertSame(0, DB::table('addon_hostedai_plans')->count());
    }
}
