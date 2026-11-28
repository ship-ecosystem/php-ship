<?php

declare(strict_types=1);

namespace Ship\Services;

use Ship\Contracts\NeedsAppUrl;
use Ship\Contracts\ServiceDefinition;
use Ship\Contracts\ShipEnvironment;

class SeleniumService implements ServiceDefinition, NeedsAppUrl
{
    protected const REMOTE_URL = 'http://selenium:4444/wd/hub';

    public function key(): string
    {
        return 'selenium';
    }

    public function label(): string
    {
        return 'Selenium (standalone Chromium)';
    }

    public function group(): string
    {
        return 'testing';
    }

    public function composeFragment(ShipEnvironment $environment, ?string $instanceName = null): array
    {
        if (!$environment->isDevelopment()) {
            return [];
        }

        return [
            'selenium' => [
                'expose' => [4444],
                // A Chrome upgrade can change test behaviour, so bump it deliberately.
                'image' => 'selenium/standalone-chromium:4.53.0-20261120',
                'shm_size' => '2gb',
            ],
        ];
    }

    public function environmentVariables(?string $instanceName = null): array
    {
        return ['SELENIUM_REMOTE_URL' => self::REMOTE_URL];
    }

    public function removes(): array
    {
        return [];
    }

    public function appUrlVariables(): array
    {
        return ['app' => 'SELENIUM_BASE_URL'];
    }
}
