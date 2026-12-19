<?php

declare(strict_types=1);

namespace Keel\Addons\hostedai;

use App\Domain\Addons\AddonContext;
use App\Domain\Addons\AddonPage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class Screens
{
    private const COLOURS = ['#414141' => 'Black', '#305EFB' => 'Blue', '#104822' => 'Green', '#FF5738' => 'Orange', '#FFC352' => 'Yellow'];

    private const POLICIES = [
        'pricing_policy_id'       => ['Pricing policy', 'pricing'],
        'resource_policy_id'      => ['Resource policy', 'resource'],
        'service_policy_id'       => ['Service policy', 'service'],
        'instance_type_policy_id' => ['Instance type policy', 'instance-type'],
        'image_policy_id'         => ['Image policy', 'image'],
    ];

    public function __construct(private readonly AddonContext $context)
    {
    }

    public function team(int $serviceId): ?object
    {
        return DB::table(Tables::TEAMS)->where('tenant_id', $this->context->tenantId)->where('service_id', $serviceId)->first();
    }

    public function customerPanel(int $serviceId): ?string
    {
        $team = $this->team($serviceId);

        if ($team === null || $team->terminated_at !== null) {
            return null;
        }

        $html = '<h4>hosted·ai</h4><table><tbody>'
            . $this->row('Team', (string) $team->team_id)
            . $this->row('Billing', $team->billing_mode === 'prepaid' ? 'Prepaid from your account credit, charged hourly' : 'Monthly, invoiced on the 1st for the month before');

        if ($team->billing_mode === 'prepaid') {
            $html .= $this->row('Account credit', $this->money($team->balance_minor, $team->balance_currency))
                . $this->row('Kept running while credit is above', $this->money($this->minimum($team), $team->balance_currency))
                . $this->row('Last charged hour', $team->last_billed_hour !== null ? $team->last_billed_hour . ':00 UTC' : 'Not yet charged');
        }

        $html .= '</tbody></table>';

        if ($team->suspended_reason === 'balance') {
            $html .= '<p><strong>This service is suspended because your account credit ran low.</strong> Add funds on <a href="' . e(url('/account/billing')) . '">Billing</a> and it is brought back within a few minutes.</p>';
        } elseif ($team->billing_mode === 'prepaid' && $team->balance_minor !== null && (int) $team->balance_minor <= 2 * $this->minimum($team)) {
            $html .= '<p><strong>Your account credit is running low.</strong> Add funds on <a href="' . e(url('/account/billing')) . '">Billing</a> to keep this service running.</p>';
        }

        return $html . '<p><a href="' . e(url('/account/addons/hostedai/service/' . $serviceId)) . '">Resources and team members</a></p>';
    }

    public function staffPanel(int $serviceId): ?string
    {
        $team = $this->team($serviceId);

        if ($team === null) {
            return null;
        }

        return '<h4>hosted·ai</h4><table><tbody>'
            . $this->row('Team', (string) $team->team_id)
            . $this->row('Team administrator', (string) $team->email)
            . $this->row('Plan', (string) $team->plan_code)
            . $this->row('Billing mode', (string) $team->billing_mode)
            . $this->row('Credit when last read', $this->money($team->balance_minor, $team->balance_currency))
            . $this->row('Minimum balance', $this->money($this->minimum($team), $team->balance_currency))
            . $this->row('Suspended by the add-on', match ($team->suspended_reason) {
                'balance'  => 'Yes, for a low balance',
                'external' => 'No, suspended by staff or by an overdue invoice',
                default    => 'No',
            })
            . $this->row('Last billed hour', $team->last_billed_hour !== null ? $team->last_billed_hour . ':00 UTC' : 'None')
            . $this->row('Last billed month', $team->last_billed_month ?? 'None')
            . $this->row('Last problem', $team->last_error ?? 'None')
            . $this->row('Ended', $team->terminated_at ?? 'No')
            . '</tbody></table><p><a href="' . e(url('/admin/addons/hostedai/page/service/' . $serviceId)) . '">Team details and billing mode</a></p>';
    }

    public function customerPage(int $serviceId, int $clientId, Billing $billing): ?AddonPage
    {
        $service = $this->context->service($serviceId);
        $team    = $this->team($serviceId);

        if ($service === null || $service['client_id'] !== $clientId || $team === null || $team->terminated_at !== null) {
            return null;
        }

        $html = (string) $this->customerPanel($serviceId);
        $html .= $this->overview($team, $billing);
        $module = $billing->module((int) $team->server_id);

        if ($module !== null) {
            $html .= '<p>Sign in with the button on your <a href="' . e(url('/account/services/' . $serviceId)) . '">service page</a>, or at <a href="' . e($module->signInAddress()) . '">' . e($module->signInAddress()) . '</a>.</p>';
        }

        return new AddonPage('hosted·ai team', $html);
    }

    public function staffServicePage(int $serviceId, Request $request, Billing $billing): ?AddonPage
    {
        $team = $this->team($serviceId);

        if ($team === null) {
            return null;
        }

        $said = '';

        if ($request->isMethod('POST')) {
            $mode = (string) $request->input('billing_mode');

            if (in_array($mode, ['monthly', 'prepaid'], true) && $mode !== $team->billing_mode) {
                $now = now()->utc();
                DB::table(Tables::TEAMS)->where('id', $team->id)->update([
                    'billing_mode'      => $mode,
                    'suspended_reason'  => null,
                    'last_billed_hour'  => $now->copy()->startOfHour()->subHour()->format('Y-m-d H'),
                    'last_billed_month' => $now->copy()->startOfMonth()->subMonth()->format('Y-m'),
                    'updated_at'        => now(),
                ]);
                $said = '<p><strong>Billing mode changed to ' . e($mode) . '.</strong></p>';
                $team = $this->team($serviceId);
            }
        }

        $form = '<form method="post">' . csrf_field()
            . '<p><label>Billing mode <select name="billing_mode">'
            . $this->option('monthly', 'Monthly, invoiced on the 1st for the month before', (string) $team->billing_mode)
            . $this->option('prepaid', 'Prepaid, charged hourly from credit', (string) $team->billing_mode)
            . '</select></label> <button type="submit">Save</button></p></form>';

        return new AddonPage('hosted·ai team for service ' . $serviceId, $said . $this->staffPanel($serviceId) . $form . $this->overview($team, $billing));
    }

    public function index(): AddonPage
    {
        $plans = DB::table(Tables::PLANS)->where('tenant_id', $this->context->tenantId)->orderBy('name')->get();
        $html  = '<p>A plan is what a product provisions: the hosted·ai policies a new team gets and how it is billed. Choose the plan on the product\'s module settings.</p>'
            . '<table><thead><tr><th>Plan</th><th>Code</th><th>Billing</th><th>Minimum balance</th><th></th></tr></thead><tbody>';

        foreach ($plans as $plan) {
            $html .= '<tr><td>' . e($plan->name) . '</td><td>' . e($plan->code) . '</td><td>' . e($plan->billing_mode) . '</td><td>'
                . e(number_format($plan->min_balance_minor / 100, 2)) . '</td><td><a href="' . e(url('/admin/addons/hostedai/page/plans/' . $plan->id)) . '">Edit</a></td></tr>';
        }

        $waiting = DB::table(Tables::CLEANUP)->where('tenant_id', $this->context->tenantId)->count();

        return new AddonPage('hosted·ai', $html . '</tbody></table><p><a href="' . e(url('/admin/addons/hostedai/page/plans/new')) . '">Add a plan</a></p>'
            . ($waiting > 0 ? '<p>' . e((string) $waiting) . ' refused team(s) are waiting to be removed from hosted·ai.</p>' : ''));
    }

    public function planPage(string $id, Request $request, Billing $billing): ?AddonPage
    {
        $plan = $id === 'new' ? null : DB::table(Tables::PLANS)->where('tenant_id', $this->context->tenantId)->where('id', (int) $id)->first();

        if ($id !== 'new' && $plan === null) {
            return null;
        }

        $errors = [];

        if ($request->isMethod('POST')) {
            if ($plan !== null && $request->input('delete') === '1') {
                DB::table(Tables::PLANS)->where('id', $plan->id)->delete();

                return $this->index();
            }

            [$values, $errors] = $this->planValues($request, $plan);

            if ($errors === []) {
                if ($plan === null) {
                    DB::table(Tables::PLANS)->insert($values + ['tenant_id' => $this->context->tenantId, 'created_at' => now(), 'updated_at' => now()]);
                } else {
                    DB::table(Tables::PLANS)->where('id', $plan->id)->update($values + ['updated_at' => now()]);
                }

                return $this->index();
            }
        }

        $servers  = DB::table('servers')->where('tenant_id', $this->context->tenantId)->where('module', 'hostedai')->orderBy('name')->pluck('name', 'id')->all();
        $serverId = (int) ($request->input('server_id', $plan->server_id ?? (array_key_first($servers) ?? 0)));
        $lists    = $serverId > 0 ? $billing->module($serverId)?->policies() : null;
        $value    = static fn (string $field, string $default = ''): string => (string) $request->input($field, $plan->{$field} ?? $default);

        $html = '';

        foreach ($errors as $error) {
            $html .= '<p><strong>' . e($error) . '</strong></p>';
        }

        $html .= '<form method="post">' . csrf_field()
            . '<p><label>Name <input name="name" value="' . e($value('name')) . '" required></label></p>'
            . '<p><label>Code, as products name it <input name="code" value="' . e($value('code')) . '" pattern="[a-z0-9_-]+" required></label></p>'
            . '<p><label>Server <select name="server_id">' . $this->option('0', 'Any hosted·ai server', (string) $serverId);

        foreach ($servers as $sid => $name) {
            $html .= $this->option((string) $sid, (string) $name, (string) $serverId);
        }

        $html .= '</select></label></p>';

        if ($lists === null && $servers !== []) {
            $html .= '<p>The policy lists could not be read from hosted·ai, so enter the policy ids by hand.</p>';
        }

        foreach (self::POLICIES as $field => [$label, $type]) {
            $html .= '<p><label>' . e($label) . ' ';

            if (is_array($lists) && $lists[$type] !== []) {
                $html .= '<select name="' . $field . '">' . $this->option('', 'None', $value($field));

                foreach ($lists[$type] as $pid => $pname) {
                    $html .= $this->option((string) $pid, (string) $pname, $value($field));
                }

                $html .= '</select>';
            } else {
                $html .= '<input name="' . $field . '" value="' . e($value($field)) . '">';
            }

            $html .= '</label></p>';
        }

        $html .= '<p><label>Team colour <select name="color">';

        foreach (self::COLOURS as $hex => $name) {
            $html .= $this->option($hex, $name, $value('color', '#414141'));
        }

        $html .= '</select></label></p><p><label>Billing <select name="billing_mode">'
            . $this->option('monthly', 'Monthly, invoiced on the 1st for the month before', $value('billing_mode', 'monthly'))
            . $this->option('prepaid', 'Prepaid, charged hourly from the customer\'s credit', $value('billing_mode', 'monthly'))
            . '</select></label></p>'
            . '<p><label>Minimum balance for prepaid, in the customer\'s currency <input name="min_balance" value="'
            . e((string) $request->input('min_balance', number_format(((int) ($plan->min_balance_minor ?? 100)) / 100, 2, '.', ''))) . '"></label></p>'
            . '<p><button type="submit">Save plan</button></p></form>';

        if ($plan !== null) {
            $html .= '<form method="post">' . csrf_field() . '<input type="hidden" name="delete" value="1"><p><button type="submit">Delete this plan</button></p></form>';
        }

        return new AddonPage($plan === null ? 'Add a hosted·ai plan' : 'hosted·ai plan ' . $plan->name, $html);
    }

    private function planValues(Request $request, ?object $plan): array
    {
        $errors = [];
        $code   = strtolower(trim((string) $request->input('code')));
        $name   = trim((string) $request->input('name'));

        if ($name === '') {
            $errors[] = 'Give the plan a name.';
        }

        if (preg_match('/^[a-z0-9_-]{1,64}$/', $code) !== 1) {
            $errors[] = 'The code is lower-case letters, digits, dashes and underscores.';
        } elseif (DB::table(Tables::PLANS)->where('tenant_id', $this->context->tenantId)->where('code', $code)->where('id', '!=', $plan->id ?? 0)->exists()) {
            $errors[] = 'Another plan already has that code.';
        }

        $values = ['code' => $code, 'name' => mb_substr($name, 0, 191)];

        foreach (array_keys(self::POLICIES) as $field) {
            $values[$field] = mb_substr(trim((string) $request->input($field)), 0, 64);
        }

        if ($values['pricing_policy_id'] === '' || $values['resource_policy_id'] === '') {
            $errors[] = 'A plan needs a pricing policy and a resource policy.';
        }

        $serverId              = (int) $request->input('server_id');
        $values['server_id']   = $serverId > 0 ? $serverId : null;
        $values['color']       = array_key_exists((string) $request->input('color'), self::COLOURS) ? (string) $request->input('color') : '#414141';
        $values['billing_mode'] = $request->input('billing_mode') === 'prepaid' ? 'prepaid' : 'monthly';
        $minimum               = (string) $request->input('min_balance', '1.00');

        if (! is_numeric($minimum) || (float) $minimum < 0) {
            $errors[] = 'The minimum balance is an amount of zero or more.';
        }

        $values['min_balance_minor'] = (int) round((float) $minimum * 100);

        return [$values, $errors];
    }

    private function overview(object $team, Billing $billing): string
    {
        $data = $billing->module((int) $team->server_id)?->overview((string) $team->team_id);

        if ($data === null) {
            return '<p>hosted·ai could not be reached just now, so the team\'s resources cannot be shown.</p>';
        }

        $html = '<h4>Status</h4><p>' . (! empty($data['team']['is_suspended']) ? 'Suspended' : 'Active') . '</p>'
            . '<h4>Resources</h4><table><thead><tr><th>Resource</th><th>Used</th><th>Available</th><th>Used of available</th></tr></thead><tbody>';

        foreach ($data['resources'] as $name => $resource) {
            if (! is_array($resource)) {
                continue;
            }

            $used      = (float) ($resource['used'] ?? 0);
            $available = (float) ($resource['available'] ?? 0);
            $share     = $available > 0 ? number_format(min(100, $used / $available * 100), 1) . '%' : '';

            $html .= '<tr><td>' . e(ucfirst((string) $name)) . '</td><td>' . e(self::figure($used)) . '</td><td>'
                . e($available < 0 ? 'Unlimited' : self::figure($available)) . '</td><td>' . e($share) . '</td></tr>';
        }

        $html .= '</tbody></table><h4>Team members</h4><table><thead><tr><th>Email</th><th>Role</th><th>Status</th><th>Joined</th></tr></thead><tbody>';

        foreach ($data['members'] as $member) {
            $html .= '<tr><td>' . e((string) ($member['user']['email'] ?? '')) . '</td><td>' . e((string) ($member['role']['label'] ?? '')) . '</td><td>'
                . e(ucfirst((string) ($member['status'] ?? ''))) . '</td><td>' . e(substr((string) ($member['user']['created_at'] ?? $member['invited_at'] ?? ''), 0, 10)) . '</td></tr>';
        }

        return $html . '</tbody></table>';
    }

    private function minimum(object $team): int
    {
        return (int) (DB::table(Tables::PLANS)->where('tenant_id', $this->context->tenantId)->where('code', $team->plan_code)->value('min_balance_minor') ?? 100);
    }

    private function row(string $label, string $value): string
    {
        return '<tr><th>' . e($label) . '</th><td>' . e($value) . '</td></tr>';
    }

    private function option(string $value, string $label, string $current): string
    {
        return '<option value="' . e($value) . '"' . ($value === $current ? ' selected' : '') . '>' . e($label) . '</option>';
    }

    private function money(mixed $minor, ?string $currency): string
    {
        return $minor === null ? 'Not read yet' : trim(number_format(((int) $minor) / 100, 2) . ' ' . ($currency ?? ''));
    }

    private static function figure(float $value): string
    {
        return floor($value) === $value ? number_format($value, 0, '.', '') : number_format($value, 2, '.', '');
    }
}
