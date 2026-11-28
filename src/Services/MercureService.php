<?php

declare(strict_types=1);

namespace Ship\Services;

use Ship\Contracts\ExposesHttp;
use Ship\Contracts\ServiceDefinition;
use Ship\Contracts\ShipEnvironment;
use Ship\Docker\DevPortBinding;
use Ship\Docker\RequiredEnv;

final class MercureService implements ServiceDefinition, ExposesHttp
{
    private const JWT_SECRET = 'ship-mercure-development-secret-only';

    private const JWT_ISSUER = 'http://localhost';

    private const PUBLIC_URL = 'http://localhost:8002/.well-known/mercure';

    public function key(): string
    {
        return 'mercure';
    }

    public function label(): string
    {
        return 'Mercure (Server-Sent Events, any framework)';
    }

    public function group(): string
    {
        return 'broadcasting';
    }

    public function composeFragment(ShipEnvironment $environment, ?string $instanceName = null): array
    {
        $secret = RequiredEnv::expr('MERCURE_JWT_SECRET', self::JWT_SECRET, $environment);
        $issuer = RequiredEnv::expr('MERCURE_JWT_ISSUER', self::JWT_ISSUER, $environment);
        $publicUrl = RequiredEnv::expr('MERCURE_PUBLIC_URL', self::PUBLIC_URL, $environment);
        $origins = RequiredEnv::expr('MERCURE_ALLOWED_ORIGINS', '*', $environment);

        // Compatibility keeps the 0.x Symfony clients working alongside 1.x clients.
        $directives = [
            'protocol_version_compatibility 8',
            'resource_identifier ' . $publicUrl,
            'cors_origins ' . $origins,
        ];
        if ($environment->isDevelopment()) {
            array_push($directives, 'anonymous', 'cookie_name mercure_access_token');
        }

        return [
            'mercure' => [
                'image' => 'dunglas/mercure:v1.1.6',
                'environment' => [
                    'SERVER_NAME' => ':80',
                    'MERCURE_PUBLISHER_JWT_KEY' => $secret,
                    'MERCURE_SUBSCRIBER_JWT_KEY' => $secret,
                    'MERCURE_TRUSTED_ISSUERS' => $issuer,
                    'MERCURE_EXTRA_DIRECTIVES' => implode("\n", $directives),
                ],
                'ports' => [DevPortBinding::bind('${MERCURE_PORT:-8002}:80', $environment)],
                'volumes' => ['ship-mercure-data:/data', 'ship-mercure-config:/config'],
                'healthcheck' => [
                    'test' => ['CMD', 'wget', '-q', '--spider', 'http://127.0.0.1:2019/mercure/health/ready'],
                    'interval' => '5s',
                    'timeout' => '5s',
                    'retries' => 5,
                ],
            ],
        ];
    }

    public function environmentVariables(?string $instanceName = null): array
    {
        $publicUrl = '${MERCURE_PUBLIC_URL:-' . self::PUBLIC_URL . '}';

        return [
            'MERCURE_URL' => 'http://mercure:80/.well-known/mercure',
            'MERCURE_PUBLIC_URL' => $publicUrl,
            'MERCURE_JWT_SECRET' => '${MERCURE_JWT_SECRET:-' . self::JWT_SECRET . '}',
            'MERCURE_JWT_ISSUER' => '${MERCURE_JWT_ISSUER:-' . self::JWT_ISSUER . '}',
            'VITE_MERCURE_HUB_URL' => $publicUrl,
        ];
    }

    public function removes(): array
    {
        return [];
    }

    public function httpEntryPoints(): array
    {
        return ['mercure' => ['port' => 80, 'role' => 'sse', 'health' => '/', 'urlSetting' => 'MERCURE_PUBLIC_URL']];
    }
}
