<?php

declare(strict_types=1);

namespace Keel\Extensions\hostedai;

use App\Domain\Addons\AddonRegistry;
use App\Domain\Provisioning\ListsItsPlans;
use App\Domain\Provisioning\ProvisioningModule;
use App\Domain\Provisioning\ProvisionRequest;
use App\Domain\Provisioning\ProvisionResult;
use App\Domain\Provisioning\Server;
use App\Domain\Provisioning\SignsInToThePanel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Throwable;

final class HostedAiModule implements ProvisioningModule, ListsItsPlans, SignsInToThePanel
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function __construct(private readonly Server $server)
    {
    }

    public function key(): string
    {
        return 'hostedai';
    }

    public function displayName(): string
    {
        return 'hosted·ai';
    }

    public function testConnection(): ProvisionResult
    {
        return $this->attempt(function (HostedAiApi $api): ProvisionResult {
            $answer = $api->get('pricing-policy');

            return $answer['status'] === 200
                ? ProvisionResult::succeeded('Connected to hosted·ai.')
                : $this->failed($answer, 'hosted·ai refused the connection test');
        });
    }

    public function plans(): array
    {
        return Store::plans($this->server->tenantId, $this->server->id);
    }

    public function create(ProvisionRequest $request): ProvisionResult
    {
        $existing = (string) ($request->options['team_id'] ?? '');

        if ($existing !== '') {
            return ProvisionResult::alreadyDone('This service already has hosted·ai team ' . $existing . '.', ['team_id' => $existing]);
        }

        $plan = Store::plan($this->server->tenantId, (string) $request->package);

        if ($plan === null) {
            return ProvisionResult::refused('No hosted·ai plan is set for this product. Add one on the hosted·ai add-on and choose it on the product.');
        }

        $email = trim((string) $request->email);

        if ($email === '') {
            return ProvisionResult::refused('The customer has no email address to make the team administrator.');
        }

        return $this->attempt(function (HostedAiApi $api) use ($request, $plan, $email): ProvisionResult {
            $name = trim(trim((string) $request->firstName) . ' ' . trim((string) $request->lastName));
            $name = $name !== '' ? $name : $email;

            $answer = $api->post('team', [
                'color'                => (string) ($plan->color ?: '#414141'),
                'description'          => '',
                'has_general_policies' => true,
                'general'              => [
                    'image_policy_id'         => (string) $plan->image_policy_id,
                    'instance_type_policy_id' => (string) $plan->instance_type_policy_id,
                    'pricing_policy_id'       => (string) $plan->pricing_policy_id,
                    'resource_policy_id'      => (string) $plan->resource_policy_id,
                    'service_policy_id'       => (string) $plan->service_policy_id,
                ],
                'members' => [[
                    'email'       => $email,
                    'name'        => $name,
                    'role'        => $this->adminRole($api),
                    'pre_onboard' => true,
                ]],
                'name' => preg_replace('/\s+/', '-', $name) . '-' . $request->serviceId,
            ]);

            $teamId = is_array($answer['body']) ? (string) ($answer['body']['id'] ?? '') : '';

            if ($answer['status'] !== 200 || $teamId === '') {
                return $this->failed($answer, 'hosted·ai did not create the team');
            }

            $clientId = (int) DB::table('services')->where('id', $request->serviceId)->value('client_id');
            [$allowed, $userId, $why] = $this->identityCheck($api, $teamId, $email, $clientId, $request->serviceId);

            if (! $allowed) {
                $this->removeRefusedTeam($api, $teamId, $request->serviceId);

                return ProvisionResult::refused('Provisioning refused: ' . $why . '. Verify the customer\'s email address in Keel, or link the account by hand.');
            }

            if (Store::ready()) {
                Store::recordTeam($this->server->tenantId, $request->serviceId, $clientId, $this->server->id, $teamId, $email, $userId, $plan);
            }

            return ProvisionResult::succeeded('hosted·ai team ' . $teamId . ' created.', [
                'team_id'      => $teamId,
                'member_email' => $email,
                'member_id'    => $userId,
            ]);
        });
    }

    public function suspend(ProvisionRequest $request, string $reason = ''): ProvisionResult
    {
        return $this->onTeam($request, function (HostedAiApi $api, string $teamId): ProvisionResult {
            $answer = $api->post('team/' . rawurlencode($teamId) . '/suspend');

            return match (true) {
                HostedAiApi::ok($answer)              => ProvisionResult::succeeded('hosted·ai team suspended.'),
                $this->says($answer, 'already suspended') => ProvisionResult::alreadyDone('The hosted·ai team was already suspended.'),
                default                               => $this->failed($answer, 'hosted·ai did not suspend the team'),
            };
        });
    }

    public function unsuspend(ProvisionRequest $request): ProvisionResult
    {
        return $this->onTeam($request, function (HostedAiApi $api, string $teamId): ProvisionResult {
            $answer = $api->post('team/' . rawurlencode($teamId) . '/unsuspend');

            return match (true) {
                HostedAiApi::ok($answer)           => ProvisionResult::succeeded('hosted·ai team unsuspended.'),
                $this->says($answer, 'already active') => ProvisionResult::alreadyDone('The hosted·ai team was already active.'),
                default                            => $this->failed($answer, 'hosted·ai did not unsuspend the team'),
            };
        });
    }

    public function terminate(ProvisionRequest $request): ProvisionResult
    {
        return $this->onTeam($request, function (HostedAiApi $api, string $teamId) use ($request): ProvisionResult {
            $unbilled = $this->billUsage($api, $teamId, $request->serviceId);

            if ($unbilled !== null) {
                return $unbilled;
            }

            $answer = $api->send('DELETE', 'team/' . rawurlencode($teamId));

            if (HostedAiApi::ok($answer) || $answer['status'] === 404) {
                if (Store::ready()) {
                    Store::terminated($this->server->tenantId, $request->serviceId);
                }

                return $answer['status'] === 404
                    ? ProvisionResult::alreadyDone('The hosted·ai team was already gone.')
                    : ProvisionResult::succeeded('hosted·ai team deleted.');
            }

            return $this->failed($answer, 'hosted·ai did not delete the team');
        });
    }

    public function changePackage(ProvisionRequest $request, string $package): ProvisionResult
    {
        $plan = Store::plan($this->server->tenantId, $package);

        if ($plan === null) {
            return ProvisionResult::refused('No hosted·ai plan is named "' . $package . '".');
        }

        return $this->onTeam($request, function (HostedAiApi $api, string $teamId) use ($plan, $package, $request): ProvisionResult {
            $calls = [
                'pricing'  => $api->post('pricing-policy/' . rawurlencode((string) $plan->pricing_policy_id) . '/assign-team', ['team_id' => $teamId]),
                'resource' => $api->post('resource-policy/assign-team', ['policy_id' => (string) $plan->resource_policy_id, 'team_id' => $teamId]),
            ];

            foreach (['service' => $plan->service_policy_id, 'instance-type' => $plan->instance_type_policy_id, 'image' => $plan->image_policy_id] as $type => $id) {
                if (preg_match(self::UUID, (string) $id) === 1) {
                    $calls[$type] = $api->post('policy/' . $type . '/assign-team', ['team_id' => $teamId, 'policy_id' => (string) $id]);
                }
            }

            $failures = [];

            foreach ($calls as $label => $answer) {
                if (! $this->policyAssigned($answer)) {
                    $failures[] = $label . ': ' . HostedAiApi::message($answer, 'refused');
                }
            }

            if ($failures !== []) {
                return ProvisionResult::refused('hosted·ai did not apply the plan (' . implode('; ', $failures) . ').');
            }

            if (Store::ready()) {
                Store::changePlan($this->server->tenantId, $request->serviceId, $package);
            }

            return ProvisionResult::succeeded('hosted·ai team moved to plan ' . $plan->name . '.');
        });
    }

    public function changePassword(ProvisionRequest $request, string $password): ProvisionResult
    {
        return ProvisionResult::notSupported('hosted·ai users sign in with a one-time link or their own hosted·ai password.');
    }

    public function panelLogin(ProvisionRequest $request, ?string $userIp = null, ?string $shortcut = null): ProvisionResult
    {
        $email = (string) ($request->options['member_email'] ?? '');
        $team  = Store::team($this->server->tenantId, $request->serviceId);

        if ($team !== null) {
            $owner = (int) DB::table('services')->where('id', $request->serviceId)->value('client_id');

            if ((int) $team->client_id !== $owner) {
                return ProvisionResult::refused('This service has moved to another customer since its team was made, so its hosted·ai sign-in must be linked again by staff.');
            }

            $email = (string) $team->email;
        }

        if ($email === '') {
            return ProvisionResult::refused('This service has no hosted·ai user recorded to sign in as.');
        }

        return $this->onTeam($request, function (HostedAiApi $api, string $teamId) use ($email): ProvisionResult {
            $answer = $api->post('login-link', ['email' => $email, 'team_id' => $teamId]);

            if (in_array($answer['status'], [404, 405], true) && $answer['body'] === null) {
                if (! $this->isActiveMember($api, $teamId, $email)) {
                    return ProvisionResult::refused('That user is not an active member of this hosted·ai team.');
                }

                $answer = $api->post('create-otl', ['email' => $email, 'send_email_invite' => false]);
            }

            $url = is_array($answer['body']) ? (string) ($answer['body']['url'] ?? '') : '';

            return HostedAiApi::ok($answer) && $url !== ''
                ? ProvisionResult::succeeded('Signed in to hosted·ai.', ['url' => $url])
                : $this->failed($answer, 'hosted·ai did not issue a sign-in link');
        });
    }

    /** The team's status, resource use and members, or null when hosted·ai cannot be read. */
    public function overview(string $teamId): ?array
    {
        if (! $this->server->hasToken()) {
            return null;
        }

        try {
            $api    = new HostedAiApi($this->server);
            $detail = $api->get('team/' . rawurlencode($teamId));

            if ($detail['status'] !== 200 || ! is_array($detail['body']['team'] ?? null)) {
                return null;
            }

            $resources = $api->get('team/' . rawurlencode($teamId) . '/resource-overview');

            return [
                'team'      => $detail['body']['team'],
                'resources' => $resources['status'] === 200 && is_array($resources['body']) ? $resources['body'] : [],
                'members'   => $api->members($teamId) ?? [],
            ];
        } catch (ConnectionException) {
            return null;
        }
    }

    /** The policies a plan can choose from, id => name by kind, or null when hosted·ai cannot be read. */
    public function policies(): ?array
    {
        if (! $this->server->hasToken()) {
            return null;
        }

        try {
            $api  = new HostedAiApi($this->server);
            $out  = [];
            $from = ['pricing' => 'pricing-policy', 'resource' => 'resource-policy', 'service' => 'policy/service', 'instance-type' => 'policy/instance-type', 'image' => 'policy/image'];

            foreach ($from as $kind => $path) {
                $answer = $api->get($path);

                if ($answer['status'] !== 200 || ! is_array($answer['body'])) {
                    return null;
                }

                $out[$kind] = [];

                foreach ($answer['body'] as $item) {
                    $item = is_array($item['policy'] ?? null) ? $item['policy'] : $item;

                    if (is_array($item) && isset($item['id']) && in_array($item['nature'] ?? 'general', ['general', ''], true)) {
                        $out[$kind][(string) $item['id']] = (string) ($item['name'] ?? $item['id']);
                    }
                }
            }

            return $out;
        } catch (ConnectionException) {
            return null;
        }
    }

    public function signInAddress(): string
    {
        $address = $this->server->moduleSetting('login_url');

        return $address !== '' ? $address : 'https://' . $this->server->urlHost();
    }

    /** What one team cost over a UTC window, as invoice lines, or null when hosted·ai cannot be read. */
    public function costs(string $teamId, string $start, string $end, string $interval, string $label): ?array
    {
        if (! $this->server->hasToken()) {
            return null;
        }

        try {
            $api   = new HostedAiApi($this->server);
            $range = rawurlencode($teamId) . '/' . $start . '/' . $end . '/' . $interval;
            $main  = $api->get('team-billing/group-by-workspace/' . $range . '?timezone=UTC');

            if ($main['status'] !== 200 || ! is_array($main['body'])) {
                return null;
            }

            $body  = $main['body'];
            $lines = [];

            if ($interval === 'monthly' && (float) ($body['monthly_cost'] ?? 0) > 0) {
                $lines[] = ['Monthly base service fee, ' . $label, (float) $body['monthly_cost']];
            }

            foreach ((array) ($body['billing_by_workspace'] ?? []) as $workspace) {
                foreach ((array) ($workspace['instances'] ?? []) as $id => $instance) {
                    $parts = self::instanceBreakdown((array) $instance);
                    $cost  = array_sum($parts);

                    if ($cost <= 0) {
                        continue;
                    }

                    $detail = [];

                    foreach ($parts as $name => $amount) {
                        if ($amount != 0) {
                            $detail[] = $name . ' ' . number_format($amount, 4, '.', '');
                        }
                    }

                    $lines[] = [
                        'Compute, ' . ($instance['instance_name'] ?? $id) . ', ' . $label . ($detail !== [] ? ' (' . implode(', ', $detail) . ')' : ''),
                        $cost,
                    ];
                }
            }

            if ($interval === 'monthly') {
                foreach ((array) ($body['gpuaas_billing_by_pool'] ?? []) as $id => $pool) {
                    $first = self::firstInterval($pool['intervals'] ?? []);
                    $cost  = (float) ($first['total_cost'] ?? 0);

                    if ($cost > 0) {
                        $lines[] = ['GPU pool ' . ($pool['pool_name'] ?? $id) . ', ' . $label, $cost];
                    }
                }

                foreach ((array) ($body['pci_devices']['pci_devices'] ?? []) as $card => $usage) {
                    $first = self::firstInterval($usage);
                    $cost  = (float) ($first['total_cost'] ?? 0);

                    if ($cost > 0) {
                        $lines[] = ['GPU card ' . $card . ', ' . $label, $cost];
                    }
                }
            }

            $storage = $api->get('team-billing/shared-storage/' . $range . '?region_id=all&timezone=UTC');

            foreach ($storage['status'] === 200 ? (array) ($storage['body']['details'] ?? []) : [] as $id => $volume) {
                $cost = 0.0;

                foreach ((array) ($volume['intervals'] ?? []) as $part) {
                    $cost += (float) ($part['cost'] ?? 0);
                }

                if ($cost > 0) {
                    $lines[] = ['Shared storage ' . ($volume['storage_name'] ?? $id) . ', ' . $label, $cost];
                }
            }

            $pools = $api->get('team-billing/gpuaas-pool/' . $range . '?region_id=all&timezone=UTC');

            foreach ($pools['status'] === 200 ? (array) ($pools['body']['details'] ?? []) : [] as $name => $pool) {
                $cost = 0.0;

                foreach ((array) ($pool['intervals'] ?? []) as $part) {
                    $cost += (float) ($part['interval_cost'] ?? 0);
                }

                if ($cost > 0) {
                    $lines[] = ['GPU pool ' . $name . ' (' . ($pool['model_type'] ?? '') . ' ' . ($pool['vendor_type'] ?? '') . '), ' . $label, $cost];
                }
            }

            $metrics = $api->get('team-billing/' . $range . '?timezone=UTC');
            $first   = $metrics['status'] === 200 ? self::firstInterval($metrics['body']['team_metrics'] ?? []) : [];
            $cost    = (float) ($first['total_cost'] ?? 0);

            if ($cost > 0) {
                $lines[] = ['Team resource usage, ' . $label, $cost];
            }

            $currency = '';

            foreach ([$body, $storage['body'] ?? null, $pools['body'] ?? null, $metrics['body'] ?? null] as $answer) {
                if ($currency === '' && is_array($answer) && is_string($answer['currency_code'] ?? null)) {
                    $currency = strtoupper(trim($answer['currency_code']));
                }
            }

            if ($currency === '' && is_string($body['pricing_policy'] ?? null) && $body['pricing_policy'] !== '') {
                $currency = $this->policyCurrency($api, $body['pricing_policy']);
            }

            return [
                'currency' => $currency,
                'lines'    => array_map(static fn (array $line): array => ['description' => mb_substr($line[0], 0, 500), 'amount' => $line[1]], $lines),
            ];
        } catch (ConnectionException) {
            return null;
        }
    }

    public function removeTeam(string $teamId): bool
    {
        if (! $this->server->hasToken()) {
            return false;
        }

        try {
            $api = new HostedAiApi($this->server);
            $api->post('team/' . rawurlencode($teamId) . '/suspend');
            $answer = $api->send('DELETE', 'team/' . rawurlencode($teamId));

            return HostedAiApi::ok($answer) || $answer['status'] === 404;
        } catch (ConnectionException) {
            return false;
        }
    }

    /** Resources, Services and PCI costs of one instance, summed across its intervals. */
    private static function instanceBreakdown(array $instance): array
    {
        $out = [];

        foreach ((array) ($instance['intervals'] ?? []) as $interval) {
            $interval = array_change_key_case((array) $interval, CASE_LOWER);

            foreach ((array) ($interval['resources'] ?? []) as $key => $entry) {
                if ($key !== 'total_cost' && is_array($entry) && isset($entry['cost'])) {
                    $out[$key] = ($out[$key] ?? 0) + (float) $entry['cost'];
                }
            }

            foreach ((array) ($interval['services'] ?? []) as $entry) {
                if (is_array($entry) && isset($entry['cost'])) {
                    $out['Service'] = ($out['Service'] ?? 0) + (float) $entry['cost'];
                }
            }

            foreach ((array) ($interval['pci_dev'] ?? []) as $entry) {
                if (is_array($entry) && isset($entry['cost'])) {
                    $out['PCI'] = ($out['PCI'] ?? 0) + (float) $entry['cost'];
                }
            }
        }

        return $out;
    }

    private static function firstInterval(mixed $intervals): array
    {
        $first = is_array($intervals) && $intervals !== [] ? reset($intervals) : [];

        return is_array($first) ? $first : [];
    }

    private function policyCurrency(HostedAiApi $api, string $policyId): string
    {
        $answer = $api->get('pricing-policy');

        foreach ($answer['status'] === 200 && is_array($answer['body']) ? $answer['body'] : [] as $item) {
            $item = is_array($item['policy'] ?? null) ? $item['policy'] : $item;

            if (is_array($item) && (string) ($item['id'] ?? '') === $policyId) {
                return strtoupper(trim((string) ($item['currency_code'] ?? '')));
            }
        }

        return '';
    }

    private function adminRole(HostedAiApi $api): string
    {
        $answer = $api->get('roles');

        foreach ((array) ($answer['body']['roles'] ?? []) as $role) {
            if (is_array($role) && ($role['name'] ?? '') === 'team_admin') {
                return (string) ($role['id'] ?? '');
            }
        }

        return '';
    }

    /** Whether the new team's member may be bound to this customer; an account older than the team needs proof of ownership. */
    private function identityCheck(HostedAiApi $api, string $teamId, string $email, int $clientId, int $serviceId): array
    {
        $team    = $api->get('team/' . rawurlencode($teamId));
        $created = self::preciseTime($team['body']['team']['created_at'] ?? null);

        if ($team['status'] !== 200 || $created === null) {
            return [false, '', 'the new team could not be read back'];
        }

        $member = null;

        foreach ($api->members($teamId) ?? [] as $candidate) {
            if (strcasecmp((string) ($candidate['user']['email'] ?? ''), $email) === 0) {
                $member = $candidate;
                break;
            }
        }

        $userId      = (string) ($member['user']['id'] ?? '');
        $userCreated = self::preciseTime($member['user']['created_at'] ?? null);

        if ($userCreated === null) {
            return [false, $userId, 'the team member could not be read back'];
        }

        if ($userCreated >= $created
            || Store::knownUser($this->server->tenantId, $clientId, $this->server->id, $userId, $serviceId)
            || $this->verifiedOwnerEmail($clientId, $email)) {
            return [true, $userId, ''];
        }

        return [false, $userId, 'this email already belongs to a hosted·ai account'];
    }

    private function verifiedOwnerEmail(int $clientId, string $email): bool
    {
        return DB::table('client_users')
            ->join('client_user_permissions', 'client_user_permissions.client_user_id', '=', 'client_users.id')
            ->where('client_user_permissions.client_id', $clientId)
            ->where('client_user_permissions.is_owner', true)
            ->whereRaw('LOWER(client_users.email) = ?', [strtolower($email)])
            ->whereNotNull('client_users.email_verified_at')
            ->exists();
    }

    /** Bills the team's usage up to now through the billing add-on; a retryable failure when it was not billed and the team still exists. */
    private function billUsage(HostedAiApi $api, string $teamId, int $serviceId): ?ProvisionResult
    {
        $addon = AddonRegistry::activeByKey($this->server->tenantId, 'hostedai');

        if ($addon === null || ! method_exists($addon['addon'], 'billTermination')) {
            return null;
        }

        try {
            $addon['addon']->billTermination($serviceId, $addon['context']);

            return null;
        } catch (Throwable $e) {
            if ($api->get('team/' . rawurlencode($teamId))['status'] === 404) {
                return null;
            }

            return ProvisionResult::unreachable('The hosted·ai usage up to termination was not billed, so the team was not deleted: ' . $e->getMessage());
        }
    }

    private function removeRefusedTeam(HostedAiApi $api, string $teamId, int $serviceId): void
    {
        $api->post('team/' . rawurlencode($teamId) . '/suspend');
        $answer = $api->send('DELETE', 'team/' . rawurlencode($teamId));

        if (! HostedAiApi::ok($answer) && $answer['status'] !== 404) {
            Store::queueCleanup($this->server->tenantId, $this->server->id, $teamId, $serviceId, HostedAiApi::message($answer, 'delete refused'));
        }
    }

    private function isActiveMember(HostedAiApi $api, string $teamId, string $email): bool
    {
        foreach ($api->members($teamId) ?? [] as $member) {
            if (strcasecmp((string) ($member['user']['email'] ?? ''), $email) === 0 && ($member['status'] ?? '') === 'active') {
                return true;
            }
        }

        return false;
    }

    private function policyAssigned(array $answer): bool
    {
        if (HostedAiApi::ok($answer)) {
            return true;
        }

        if ($answer['status'] !== 400 || ! is_array($answer['body'])) {
            return false;
        }

        $texts = [(string) ($answer['body']['message'] ?? '')];

        foreach ((array) ($answer['body']['errors'] ?? []) as $error) {
            $texts[] = (string) ($error['message'] ?? '');
            $texts[] = (string) ($error['detail'] ?? '');
        }

        $all = strtolower(implode(' | ', $texts));

        return str_contains($all, 'already linked') || str_contains($all, 'already assigned');
    }

    private function says(array $answer, string $phrase): bool
    {
        return is_array($answer['body']) && str_contains(strtolower((string) ($answer['body']['message'] ?? '')), $phrase);
    }

    private function failed(array $answer, string $what): ProvisionResult
    {
        $message = HostedAiApi::message($answer, $what);

        return $answer['status'] >= 500 ? ProvisionResult::unreachable($message) : ProvisionResult::refused($message);
    }

    private function onTeam(ProvisionRequest $request, callable $work): ProvisionResult
    {
        $teamId = (string) ($request->options['team_id'] ?? '');

        if ($teamId === '') {
            return ProvisionResult::refused('This service has no hosted·ai team recorded.');
        }

        return $this->attempt(fn (HostedAiApi $api): ProvisionResult => $work($api, $teamId));
    }

    private function attempt(callable $work): ProvisionResult
    {
        if (! $this->server->hasToken()) {
            return ProvisionResult::refused('This server has no hosted·ai API key. Enter it on the server screen.');
        }

        try {
            return $work(new HostedAiApi($this->server));
        } catch (ConnectionException $e) {
            return ProvisionResult::unreachable('hosted·ai could not be reached: ' . $e->getMessage());
        }
    }

    private static function preciseTime(mixed $value): ?float
    {
        $value = trim((string) $value);

        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}/', $value) !== 1) {
            return null;
        }

        try {
            return (float) (new \DateTimeImmutable($value))->format('U.u');
        } catch (\Exception) {
            return null;
        }
    }
}
