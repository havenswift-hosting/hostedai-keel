<?php

declare(strict_types=1);

namespace Keel\Addons\hostedai;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

final class Tables
{
    public const PLANS   = 'addon_hostedai_plans';
    public const TEAMS   = 'addon_hostedai_teams';
    public const CLEANUP = 'addon_hostedai_cleanup';

    public static function create(): void
    {
        if (! Schema::hasTable(self::PLANS)) {
            Schema::create(self::PLANS, static function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->string('code', 64);
                $table->string('name', 191);
                $table->unsignedBigInteger('server_id')->nullable();
                $table->string('pricing_policy_id', 64)->default('');
                $table->string('resource_policy_id', 64)->default('');
                $table->string('service_policy_id', 64)->default('');
                $table->string('instance_type_policy_id', 64)->default('');
                $table->string('image_policy_id', 64)->default('');
                $table->string('color', 7)->default('#414141');
                $table->string('billing_mode', 16)->default('monthly');
                $table->bigInteger('min_balance_minor')->default(100);
                $table->timestamps();
                $table->unique(['tenant_id', 'code']);
            });
        }

        if (! Schema::hasTable(self::TEAMS)) {
            Schema::create(self::TEAMS, static function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('service_id');
                $table->unsignedBigInteger('client_id')->index();
                $table->unsignedBigInteger('server_id');
                $table->string('team_id', 64);
                $table->string('email', 191);
                $table->string('hai_user_id', 64)->default('');
                $table->string('plan_code', 64);
                $table->string('billing_mode', 16)->default('monthly');
                $table->string('suspended_reason', 16)->nullable();
                $table->string('last_billed_hour', 13)->nullable();
                $table->string('last_billed_month', 7)->nullable();
                $table->bigInteger('balance_minor')->nullable();
                $table->char('balance_currency', 3)->nullable();
                $table->string('last_error', 255)->nullable();
                $table->timestamp('terminated_at')->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'service_id']);
            });
        }

        if (! Schema::hasColumn(self::TEAMS, 'carry_millionths')) {
            Schema::table(self::TEAMS, static function (Blueprint $table): void {
                $table->bigInteger('carry_millionths')->default(0);
            });
        }

        if (! Schema::hasColumn(self::TEAMS, 'billed_until')) {
            Schema::table(self::TEAMS, static function (Blueprint $table): void {
                $table->timestamp('billed_until')->nullable();
            });
        }

        if (! Schema::hasTable(self::CLEANUP)) {
            Schema::create(self::CLEANUP, static function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('server_id');
                $table->string('team_id', 64);
                $table->unsignedBigInteger('service_id');
                $table->unsignedInteger('attempts')->default(0);
                $table->string('last_error', 255)->nullable();
                $table->timestamps();
            });
        }
    }
}
