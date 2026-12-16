<?php

declare(strict_types=1);

namespace Keel\Extensions\hostedai;

use App\Domain\Extensions\AsksForServerSettings;
use App\Domain\Extensions\ExtensionApi;
use App\Domain\Extensions\ProvidesProvisioning;
use App\Domain\Provisioning\ProvisioningModule;
use App\Domain\Provisioning\Server;

require_once __DIR__ . '/HostedAiApi.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/HostedAiModule.php';

final class Extension implements ProvidesProvisioning, AsksForServerSettings
{
    public function key(): string
    {
        return 'hostedai';
    }

    public function name(): string
    {
        return 'hosted·ai';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function author(): string
    {
        return 'Havenswift Hosting Ltd';
    }

    public function description(): string
    {
        return 'GPU cloud teams on a hosted·ai platform.';
    }

    public function apiVersion(): int
    {
        return ExtensionApi::CURRENT;
    }

    public function module(Server $server): ProvisioningModule
    {
        return new HostedAiModule($server);
    }

    public function serverSettingFields(): array
    {
        return [
            'login_url' => [
                'label' => 'Customer sign-in address',
                'help'  => 'The hosted·ai page your customers sign in on, such as https://gpu.example.com. Leave empty to use the server host name.',
            ],
        ];
    }
}
