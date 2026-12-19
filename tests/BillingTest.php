<?php

declare(strict_types=1);

namespace Tests\HostedAi;

use App\Domain\Addons\AddonHooks;
use App\Domain\Addons\AddonRegistry;
use App\Domain\Billing\CreditLedger;
use App\Domain\Billing\InvoiceGenerator;
use App\Domain\Billing\InvoiceIssuer;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Keel\Addons\hostedai\Billing;

require_once __DIR__ . '/HostedAiCase.php';

final class BillingTest extends HostedAiCase
{
    protected function setUp(): void
    {
        parent::setUp();

        DB::table('usage_metrics')->insert([
            'tenant_id' => $this->tenantId, 'key' => 'hostedai', 'name' => 'hosted·ai usage', 'unit' => 'unit',
            'currency' => 'GBP', 'unit_price_minor' => 100, 'included' => 0, 'rounding' => 'exact', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function runBilling(string $at = '2026-05-10 14:07:00'): void
    {
        (new Billing($this->context()))->run(CarbonImmutable::parse($at, 'UTC'), microtime(true) + 50);
    }

    private function prepaid(int $minimum = 100): object
    {
        DB::table('addon_hostedai_plans')->where('code', 'gpu-small')->update(['billing_mode' => 'prepaid', 'min_balance_minor' => $minimum]);

        return $this->provisioned('prepaid');
    }

    private function balance(): int
    {
        return (int) DB::table('credit_entries')->where('client_id', $this->clientId)->sum('amount_minor');
    }

    private function serviceStatus(): string
    {
        return (string) DB::table('services')->where('id', $this->serviceId)->value('status');
    }

    /** One instance that cost this much in the hour, in the platform's own answer shape. */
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

    /** @return list<int> the subtotal of each invoice raised for the customer, oldest first */
    private function invoiceSubtotals(): array
    {
        return DB::table('invoices')->where('client_id', $this->clientId)->where('status', '!=', 'draft')->orderBy('id')
            ->pluck('subtotal_minor')->map(static fn ($minor): int => (int) $minor)->all();
    }

    public function test_a_prepaid_hour_is_invoiced_and_paid_from_credit(): void
    {
        $this->prepaid();
        $this->credit(5000);
        $this->bill(1.20, 0.30, 0.40, 0.10);

        $this->runBilling();

        $invoice = DB::table('invoices')->where('client_id', $this->clientId)->where('status', '!=', 'draft')->first();
        self::assertNotNull($invoice);
        self::assertSame(200, (int) $invoice->subtotal_minor);
        self::assertSame('paid', $invoice->status);
        self::assertSame(4, DB::table('invoice_items')->where('invoice_id', $invoice->id)->count());
        self::assertStringContainsString('trainer', (string) DB::table('invoice_items')->where('invoice_id', $invoice->id)->orderBy('id')->value('description'));
        self::assertSame(5000 - (int) $invoice->total_minor, $this->balance());

        $team = $this->team();
        self::assertSame('2026-05-10 13', $team->last_billed_hour);
        self::assertSame($this->balance(), (int) $team->balance_minor);
        self::assertSame('active', $this->serviceStatus());

        $window = $this->sentToHai('GET', 'team-billing/group-by-workspace/' . self::TEAM . '/2026-05-10T13:00/2026-05-10T13:59/hourly');
        self::assertCount(1, $window);
    }

    public function test_the_same_hour_is_never_billed_twice(): void
    {
        $this->prepaid();
        $this->credit(5000);
        $this->bill(1.00, 0, 0, 0);

        $this->runBilling('2026-05-10 14:07:00');
        $this->runBilling('2026-05-10 14:12:00');

        self::assertSame(1, DB::table('invoices')->where('client_id', $this->clientId)->count());

        $this->runBilling('2026-05-10 15:01:00');

        self::assertSame(2, DB::table('invoices')->where('client_id', $this->clientId)->count());
    }

    public function test_an_hour_the_credit_cannot_cover_is_not_invoiced_and_the_service_is_suspended(): void
    {
        $this->prepaid();
        $this->credit(150);
        $this->bill(3.00, 0, 0, 0);

        $this->runBilling();
        $this->runPendingTasks();

        self::assertSame(0, DB::table('invoices')->where('client_id', $this->clientId)->count());
        self::assertSame('suspended', $this->serviceStatus());
        self::assertSame('balance', $this->team()->suspended_reason);
        self::assertCount(1, $this->sentToHai('POST', 'team/' . self::TEAM . '/suspend'));
    }

    public function test_credit_falling_to_the_minimum_suspends_the_service(): void
    {
        $this->prepaid(500);
        $this->credit(600);
        $this->bill(1.50, 0, 0, 0);

        $this->runBilling();

        self::assertSame(1, DB::table('invoices')->where('client_id', $this->clientId)->count());
        self::assertSame('suspended', $this->serviceStatus());
        self::assertSame('balance', $this->team()->suspended_reason);
    }

    public function test_a_top_up_brings_a_balance_suspension_back_on_the_next_run(): void
    {
        $this->prepaid();
        $this->credit(50);
        $this->runBilling();
        $this->runPendingTasks();
        self::assertSame('suspended', $this->serviceStatus());

        $this->credit(2000);
        $this->runBilling('2026-05-10 14:12:00');
        $this->runPendingTasks();

        self::assertSame('active', $this->serviceStatus());
        self::assertNull($this->team()->suspended_reason);
        self::assertCount(1, $this->sentToHai('POST', 'team/' . self::TEAM . '/unsuspend'));
    }

    public function test_a_paid_invoice_brings_a_balance_suspension_back_at_once(): void
    {
        $this->prepaid();
        $this->credit(50);
        $this->runBilling();
        self::assertSame('suspended', $this->serviceStatus());

        $this->credit(2000);
        $invoiceId = (int) DB::table('invoices')->insertGetId([
            'tenant_id' => $this->tenantId, 'client_id' => $this->clientId, 'document_type' => 'invoice', 'status' => 'paid',
            'currency' => 'GBP', 'subtotal_minor' => 2000, 'tax_minor' => 0, 'total_minor' => 2000, 'paid_minor' => 2000,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        AddonHooks::fire($this->tenantId, 'invoice.paid', ['invoice_id' => $invoiceId, 'amount_minor' => 2000, 'currency' => 'GBP', 'gateway' => 'stripe']);

        self::assertSame('active', $this->serviceStatus());
        self::assertNull($this->team()->suspended_reason);
    }

    public function test_a_top_up_credited_after_the_paid_hook_brings_the_service_back_when_the_request_ends(): void
    {
        $this->prepaid();
        $this->credit(50);
        $this->runBilling();
        self::assertSame('suspended', $this->serviceStatus());

        $invoiceId = (int) DB::table('invoices')->insertGetId([
            'tenant_id' => $this->tenantId, 'client_id' => $this->clientId, 'document_type' => 'invoice', 'status' => 'paid',
            'currency' => 'GBP', 'subtotal_minor' => 2000, 'tax_minor' => 0, 'total_minor' => 2000, 'paid_minor' => 2000,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        AddonHooks::fire($this->tenantId, 'invoice.paid', ['invoice_id' => $invoiceId, 'amount_minor' => 2000, 'currency' => 'GBP', 'gateway' => 'banktransfer']);
        (new CreditLedger())->add($this->tenantId, $this->clientId, Money::of(2000, 'GBP'), 'payment_on_account', 'Funds added', invoiceId: $invoiceId);
        self::assertSame('suspended', $this->serviceStatus());

        $this->app->terminate();

        self::assertSame('active', $this->serviceStatus());
        self::assertNull($this->team()->suspended_reason);
    }

    public function test_a_top_up_that_leaves_credit_at_the_minimum_keeps_the_service_suspended(): void
    {
        $this->prepaid(500);
        $this->credit(50);
        $this->runBilling();

        $this->credit(450);
        $this->runBilling('2026-05-10 14:12:00');

        self::assertSame('suspended', $this->serviceStatus());
        self::assertSame('balance', $this->team()->suspended_reason);
    }

    public function test_a_suspension_by_staff_is_not_lifted_by_a_top_up(): void
    {
        $this->prepaid();
        $this->credit(5000);

        $this->withHeader('X-Keel-Key', (string) $this->context()->setting('keel_api_key'))
            ->postJson('/api/v1/services/' . $this->serviceId . '/suspend', ['reason' => 'Abuse report'])->assertStatus(202);
        $this->flushHeaders();

        self::assertSame('external', $this->team()->suspended_reason);

        $this->credit(5000);
        $this->runBilling();

        self::assertSame('suspended', $this->serviceStatus());
        self::assertSame('external', $this->team()->suspended_reason);
        self::assertSame(0, DB::table('invoices')->where('client_id', $this->clientId)->count());
    }

    public function test_an_unsuspension_by_staff_clears_the_reason(): void
    {
        $this->prepaid();
        $this->credit(50);
        $this->runBilling();
        self::assertSame('balance', $this->team()->suspended_reason);

        $this->withHeader('X-Keel-Key', (string) $this->context()->setting('keel_api_key'))
            ->postJson('/api/v1/services/' . $this->serviceId . '/unsuspend', ['reason' => 'Goodwill'])->assertStatus(202);

        self::assertNull($this->team()->suspended_reason);
    }

    public function test_nothing_is_charged_when_hosted_ai_bills_in_another_currency(): void
    {
        $this->prepaid();
        $this->credit(5000);
        $this->bill(1.00, 0, 0, 0, 'USD');

        $this->runBilling();

        self::assertSame(0, DB::table('invoices')->where('client_id', $this->clientId)->count());
        self::assertStringContainsString('USD', (string) $this->team()->last_error);
        self::assertNull($this->team()->last_billed_hour);
    }

    public function test_the_currency_is_taken_from_whichever_billing_answer_names_it(): void
    {
        $this->prepaid();
        $this->credit(5000);
        $this->bill(1.00, 0, 0, 0, '');
        $this->answer('GET team-billing/shared-storage/*', ['currency_code' => 'USD', 'details' => []]);

        $this->runBilling();

        self::assertSame(0, DB::table('invoices')->where('client_id', $this->clientId)->count());
        self::assertStringContainsString('USD', (string) $this->team()->last_error);
    }

    public function test_the_currency_comes_from_the_teams_pricing_policy_when_no_billing_answer_names_it(): void
    {
        $this->prepaid();
        $this->credit(5000);
        $this->bill(1.00, 0, 0, 0, '');
        $this->answer('GET pricing-policy', [['policy' => ['id' => self::PRICING, 'name' => 'Standard GPU', 'nature' => 'general', 'currency_code' => 'USD']]]);
        $this->hai['GET team-billing/group-by-workspace/*'][0]['pricing_policy'] = self::PRICING;

        $this->runBilling();

        self::assertSame(0, DB::table('invoices')->where('client_id', $this->clientId)->count());
        self::assertStringContainsString('USD', (string) $this->team()->last_error);
    }

    public function test_an_hour_hosted_ai_cannot_report_is_left_to_the_next_run(): void
    {
        $this->prepaid();
        $this->credit(5000);
        $this->answer('GET team-billing/group-by-workspace/*', ['message' => 'unavailable'], 503);

        $this->runBilling();

        self::assertNull($this->team()->last_billed_hour);
        self::assertSame('active', $this->serviceStatus());
        self::assertNotNull($this->team()->last_error);

        $this->bill(1.00, 0, 0, 0);
        $this->runBilling('2026-05-10 14:12:00');

        self::assertSame('2026-05-10 13', $this->team()->last_billed_hour);
        self::assertSame(1, DB::table('invoices')->where('client_id', $this->clientId)->count());
    }

    public function test_an_instance_reported_with_lowercase_sections_is_charged_in_full(): void
    {
        $this->prepaid();
        $this->credit(200000);
        $this->bill(0, 0, 0, 0);
        $this->answer('GET team-billing/group-by-workspace/*', [
            'currency_code' => 'GBP', 'monthly_cost' => 0,
            'billing_by_workspace' => ['ws-1' => ['workspace_name' => 'Default workspace', 'instances' => ['i-1' => [
                'instance_name' => 'Instance_1',
                'intervals'     => [
                    '2026-05-10T13:00' => [
                        'resources' => [
                            'CPU'               => ['cost' => '0.01', 'price' => '0.005'],
                            'Ephemeral Storage' => ['cost' => '0.02', 'price' => '0.0002'],
                            'GPU'               => ['cost' => '0', 'price' => '0'],
                            'RAM'               => ['cost' => '0.018', 'price' => '0.002'],
                            'TFlops'            => ['cost' => '1353.106318359375', 'price' => '0.01'],
                            'total_cost'        => '1353.3145740505820607',
                            'vRAM'              => ['cost' => '0.160242001953125', 'price' => '0.001'],
                        ],
                        'services' => ['Custom GPUaaS Instance (Service Monthly)' => ['price' => '0.01', 'cost' => '0.0000136892539357']],
                    ],
                    '2026-05-10T14:00' => ['resources' => ['CPU' => ['cost' => '0'], 'total_cost' => '0'], 'services' => []],
                ],
                'total_cost' => '1353.3145740505820607',
            ]]]],
        ]);

        $this->runBilling();

        $invoice = DB::table('invoices')->where('client_id', $this->clientId)->where('status', '!=', 'draft')->first();
        self::assertNotNull($invoice);
        self::assertSame(135331, (int) $invoice->subtotal_minor);
        self::assertSame('paid', $invoice->status);
        self::assertStringContainsString('TFlops 1353.1063', (string) DB::table('invoice_items')->where('invoice_id', $invoice->id)->value('description'));
    }

    public function test_the_fraction_of_a_cent_left_over_is_carried_into_the_next_hour(): void
    {
        $this->prepaid();
        $this->credit(5000);

        foreach (['14:07' => '0.01818964', '15:07' => '0.04801369', '16:07' => '0.00735502'] as $at => $cost) {
            $this->hourCost($cost);
            $this->runBilling('2026-05-10 ' . $at . ':00');
        }

        self::assertSame([1, 5, 1], $this->invoiceSubtotals());
        self::assertSame(5000 - 7, $this->balance());
        self::assertSame(355835, (int) $this->team()->carry_millionths);
    }

    public function test_hours_under_a_cent_are_carried_until_they_make_one(): void
    {
        $this->prepaid();
        $this->credit(5000);
        $this->hourCost('0.004');

        $this->runBilling('2026-05-10 14:07:00');
        $this->runBilling('2026-05-10 15:07:00');
        self::assertSame([], $this->invoiceSubtotals());
        self::assertSame(800000, (int) $this->team()->carry_millionths);

        $this->runBilling('2026-05-10 16:07:00');

        self::assertSame([1], $this->invoiceSubtotals());
        self::assertSame(200000, (int) $this->team()->carry_millionths);
    }

    public function test_an_hour_the_credit_cannot_cover_leaves_the_carry_as_it_was(): void
    {
        $this->prepaid();
        $this->credit(5000);
        $this->hourCost('0.004');
        $this->runBilling('2026-05-10 14:07:00');

        DB::table('credit_entries')->where('client_id', $this->clientId)->delete();
        $this->credit(150);
        $this->hourCost('3.00');
        $this->runBilling('2026-05-10 15:07:00');

        self::assertSame([], $this->invoiceSubtotals());
        self::assertSame(400000, (int) $this->team()->carry_millionths);
    }

    public function test_switching_the_add_on_on_again_adds_the_carry_to_an_existing_teams_table(): void
    {
        $this->prepaid();
        Schema::table('addon_hostedai_teams', static function (Blueprint $table): void {
            $table->dropColumn('carry_millionths');
        });

        AddonRegistry::activate($this->tenantId, 'hostedai');

        self::assertTrue(Schema::hasColumn('addon_hostedai_teams', 'carry_millionths'));
        self::assertSame(0, (int) $this->team()->carry_millionths);
    }

    public function test_an_hour_with_no_usage_raises_no_invoice(): void
    {
        $this->prepaid();
        $this->credit(5000);

        $this->runBilling();

        self::assertSame(0, DB::table('invoices')->where('client_id', $this->clientId)->count());
        self::assertSame('2026-05-10 13', $this->team()->last_billed_hour);
    }

    public function test_last_month_is_invoiced_on_the_first_once(): void
    {
        $this->provisioned('monthly');
        $this->bill(10.00, 2.50, 4.00, 1.25, 'GBP', 5.00);

        $this->runBilling('2026-06-01 00:05:00');
        $this->runBilling('2026-06-01 00:10:00');

        $invoices = DB::table('invoices')->where('client_id', $this->clientId)->get();
        self::assertCount(1, $invoices);
        self::assertNotSame('draft', $invoices[0]->status);
        self::assertSame(2275, (int) $invoices[0]->subtotal_minor);

        $lines = DB::table('invoice_items')->where('invoice_id', $invoices[0]->id)->pluck('description')->all();
        self::assertCount(5, $lines);

        foreach ($lines as $line) {
            self::assertStringContainsString('May 2026', (string) $line);
        }

        self::assertSame(0, DB::table('usage_records')->count());
        self::assertSame('2026-05', $this->team()->last_billed_month);
        self::assertNull($this->team()->last_error);
        self::assertCount(1, $this->sentToHai('GET', 'team-billing/group-by-workspace/' . self::TEAM . '/2026-05-01T00:00/2026-05-31T23:59/monthly'));
    }

    public function test_monthly_usage_is_not_added_to_the_month_end_invoice(): void
    {
        $this->provisioned('monthly');
        $this->bill(10.00, 0, 0, 0);

        $this->runBilling('2026-06-01 00:05:00');
        self::assertSame(1, DB::table('invoices')->where('client_id', $this->clientId)->count());
        $items = DB::table('invoice_items')->count();

        (new InvoiceGenerator(app(InvoiceIssuer::class)))->run($this->tenantId, CarbonImmutable::parse('2026-06-30'));

        self::assertSame($items, DB::table('invoice_items')->count());
        self::assertSame(1, DB::table('invoices')->where('client_id', $this->clientId)->count());
    }

    public function test_monthly_usage_is_priced_at_the_metrics_price_in_the_customers_currency(): void
    {
        $this->provisioned('monthly');
        DB::table('usage_metrics')->where('key', 'hostedai')->update(['unit_price_minor' => 80]);
        $this->bill(10.00, 2.50, 4.00, 1.25, 'USD', 5.00);

        $this->runBilling('2026-06-01 00:05:00');

        self::assertSame([1820], $this->invoiceSubtotals());
    }

    public function test_a_metric_with_no_price_in_the_customers_currency_is_reported_and_tried_again(): void
    {
        $this->provisioned('monthly');
        DB::table('usage_metrics')->where('key', 'hostedai')->update(['currency' => 'EUR']);
        $this->bill(3.00, 0, 0, 0);

        $this->runBilling('2026-06-01 00:05:00');

        self::assertSame(0, DB::table('invoices')->count());
        self::assertNull($this->team()->last_billed_month);
        self::assertStringContainsString('GBP', (string) $this->team()->last_error);
    }

    public function test_a_month_with_no_cost_raises_no_invoice(): void
    {
        $this->provisioned('monthly');

        $this->runBilling('2026-06-01 00:05:00');

        self::assertSame(0, DB::table('invoices')->count());
        self::assertSame('2026-05', $this->team()->last_billed_month);
    }

    public function test_a_team_made_after_the_month_is_not_billed_for_it(): void
    {
        $this->provisioned('monthly', '2026-06-01 00:01:00');
        $this->bill(10.00, 0, 0, 0);

        $this->runBilling('2026-06-01 00:05:00');

        self::assertSame(0, DB::table('invoices')->count());
        self::assertCount(0, $this->sentToHai('GET', 'team-billing/group-by-workspace/' . self::TEAM . '/2026-05-01T00:00/2026-05-31T23:59/monthly'));
    }

    public function test_a_month_hosted_ai_cannot_report_is_tried_again(): void
    {
        $this->provisioned('monthly');
        $this->answer('GET team-billing/group-by-workspace/*', ['message' => 'unavailable'], 500);

        $this->runBilling('2026-06-01 00:05:00');

        self::assertSame(0, DB::table('invoices')->count());
        self::assertNull($this->team()->last_billed_month);

        $this->bill(3.00, 0, 0, 0);
        $this->runBilling('2026-06-01 00:10:00');

        self::assertSame([300], $this->invoiceSubtotals());
    }

    public function test_an_unknown_usage_metric_is_reported_and_tried_again(): void
    {
        $this->provisioned('monthly');
        $this->settings(['usage_metric' => 'no_such_metric']);
        $this->bill(3.00, 0, 0, 0);

        $this->runBilling('2026-06-01 00:05:00');

        self::assertSame(0, DB::table('invoices')->count());
        self::assertNull($this->team()->last_billed_month);
        self::assertNotNull($this->team()->last_error);
    }

    public function test_nothing_runs_without_a_keel_api_key(): void
    {
        $this->prepaid();
        $this->clearSetting('keel_api_key');

        $this->runBilling();

        self::assertNull($this->team()->last_billed_hour);
        self::assertCount(0, $this->sentToHai('GET', 'team-billing/group-by-workspace/' . self::TEAM . '/2026-05-10T13:00/2026-05-10T13:59/hourly'));
    }

    public function test_a_wrong_keel_api_key_is_reported_and_charges_nothing(): void
    {
        $this->prepaid();
        $this->settings(['keel_api_key' => 'keel_not_a_real_key']);
        $this->bill(1.00, 0, 0, 0);

        $this->runBilling();

        self::assertSame(0, DB::table('invoices')->count());
        self::assertStringContainsString('401', (string) $this->team()->last_error);
    }

    public function test_the_scheduled_run_bills_through_keels_own_runner(): void
    {
        $this->prepaid();
        $this->credit(5000);
        $this->bill(1.00, 0, 0, 0);

        $this->artisan('hbp:addons-often')->assertSuccessful();

        self::assertNotNull($this->team()->last_billed_hour);
    }
}
