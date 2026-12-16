<?php

declare(strict_types=1);

namespace Keel\Extensions\hostedai;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class Store
{
    public const PLANS   = 'addon_hostedai_plans';
    public const TEAMS   = 'addon_hostedai_teams';
    public const CLEANUP = 'addon_hostedai_cleanup';

    public static function ready(): bool
    {
        return Schema::hasTable(self::PLANS) && Schema::hasTable(self::TEAMS);
    }

    public static function plan(int $tenantId, string $code): ?object
    {
        if ($code === '' || ! self::ready()) {
            return null;
        }

        return DB::table(self::PLANS)->where('tenant_id', $tenantId)->where('code', $code)->first();
    }

    /** Plans offered on one server: those tied to it and those tied to none. */
    public static function plans(int $tenantId, int $serverId): array
    {
        if (! self::ready()) {
            return [];
        }

        return DB::table(self::PLANS)
            ->where('tenant_id', $tenantId)
            ->where(static fn ($q) => $q->whereNull('server_id')->orWhere('server_id', $serverId))
            ->orderBy('name')
            ->pluck('name', 'code')
            ->all();
    }

    public static function team(int $tenantId, int $serviceId): ?object
    {
        if (! self::ready()) {
            return null;
        }

        return DB::table(self::TEAMS)->where('tenant_id', $tenantId)->where('service_id', $serviceId)->first();
    }

    public static function recordTeam(int $tenantId, int $serviceId, int $clientId, int $serverId, string $teamId, string $email, string $userId, object $plan): void
    {
        DB::table(self::TEAMS)->updateOrInsert(
            ['tenant_id' => $tenantId, 'service_id' => $serviceId],
            [
                'client_id'        => $clientId,
                'server_id'        => $serverId,
                'team_id'          => $teamId,
                'email'            => $email,
                'hai_user_id'      => $userId,
                'plan_code'        => (string) $plan->code,
                'billing_mode'     => (string) $plan->billing_mode,
                'suspended_reason' => null,
                'last_billed_hour' => null,
                'last_billed_month' => null,
                'terminated_at'    => null,
                'created_at'       => now(),
                'updated_at'       => now(),
            ],
        );
    }

    public static function changePlan(int $tenantId, int $serviceId, string $code): void
    {
        DB::table(self::TEAMS)->where('tenant_id', $tenantId)->where('service_id', $serviceId)
            ->update(['plan_code' => $code, 'updated_at' => now()]);
    }

    public static function terminated(int $tenantId, int $serviceId): void
    {
        DB::table(self::TEAMS)->where('tenant_id', $tenantId)->where('service_id', $serviceId)
            ->update(['terminated_at' => now(), 'updated_at' => now()]);
    }

    /** Whether this customer was bound to this hosted·ai user on this server by an earlier service. */
    public static function knownUser(int $tenantId, int $clientId, int $serverId, string $userId, int $exceptServiceId): bool
    {
        if ($userId === '' || ! self::ready()) {
            return false;
        }

        return DB::table(self::TEAMS)
            ->where('tenant_id', $tenantId)
            ->where('client_id', $clientId)
            ->where('server_id', $serverId)
            ->where('hai_user_id', $userId)
            ->where('service_id', '!=', $exceptServiceId)
            ->exists();
    }

    public static function queueCleanup(int $tenantId, int $serverId, string $teamId, int $serviceId, string $error): bool
    {
        if (! Schema::hasTable(self::CLEANUP)) {
            return false;
        }

        DB::table(self::CLEANUP)->insert([
            'tenant_id'  => $tenantId,
            'server_id'  => $serverId,
            'team_id'    => $teamId,
            'service_id' => $serviceId,
            'attempts'   => 0,
            'last_error' => mb_substr($error, 0, 255),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return true;
    }
}
