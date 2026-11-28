<?php

declare(strict_types=1);

namespace Ship\Services;

final class DuskService extends SeleniumService
{
    public function key(): string
    {
        return 'dusk';
    }

    public function label(): string
    {
        return 'Dusk (Selenium/Chromium)';
    }

    public function environmentVariables(?string $instanceName = null): array
    {
        return [
            'DUSK_DRIVER_URL' => self::REMOTE_URL,
            ...parent::environmentVariables($instanceName),
        ];
    }

    /**
     * Dusk's browser visits APP_URL, so on "app" it must be the internal address Selenium can
     * reach, not the project's own.
     */
    public function appUrlVariables(): array
    {
        return ['app' => 'APP_URL'];
    }
}
