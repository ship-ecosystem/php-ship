<?php

declare(strict_types=1);

namespace Ship\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ship\Config\ShipConfig;
use Ship\Contracts\ShipEnvironment;
use Ship\Docker\ComposeFileBuilder;
use Ship\Docker\HttpEntryPoints;
use Ship\Docker\ProjectEnv;
use Ship\Docker\RequiredEnv;
use Ship\Services\ServiceRegistry;
use Symfony\Component\Yaml\Yaml;

final class MercureServiceTest extends TestCase
{
    public function test_the_hub_and_app_share_credentials_and_follow_the_renamed_service(): void
    {
        $registry = new ServiceRegistry(ServiceRegistry::defaults());
        $config = new ShipConfig(phpVersion: '8.5', services: ['broadcasting' => 'mercure'], serviceNames: ['mercure' => 'client-hub'], externalNetwork: 'proxy');
        $model = Yaml::parse((new ComposeFileBuilder($registry))->build($config, ShipEnvironment::Development));
        $services = $model['services'];
        $hub = $services['client-hub'];
        $appEnv = $services['app']['environment'];

        self::assertSame('http://client-hub:80/.well-known/mercure', $appEnv['MERCURE_URL']);
        self::assertSame($appEnv['MERCURE_URL'], ProjectEnv::development($config, $registry)['MERCURE_URL']);
        self::assertSame($appEnv['MERCURE_PUBLIC_URL'], $appEnv['VITE_MERCURE_HUB_URL']);
        self::assertSame($appEnv['MERCURE_JWT_SECRET'], $hub['environment']['MERCURE_PUBLISHER_JWT_KEY']);
        self::assertSame($appEnv['MERCURE_JWT_SECRET'], $hub['environment']['MERCURE_SUBSCRIBER_JWT_KEY']);
        self::assertStringContainsString('anonymous', $hub['environment']['MERCURE_EXTRA_DIRECTIVES']);
        self::assertSame(['127.0.0.1:${MERCURE_PORT:-8002}:80'], $hub['ports']);
        self::assertArrayHasKey('ship-mercure-data', $model['volumes']);
        self::assertSame(
            ['service' => 'client-hub', 'port' => 80, 'role' => 'sse', 'health' => '/', 'urlSetting' => 'MERCURE_PUBLIC_URL'],
            HttpEntryPoints::resolve($services, $config, $registry, ShipEnvironment::Development)[1],
        );
    }

    public function test_production_requires_mercure_settings_and_disables_anonymous_subscriptions(): void
    {
        $registry = new ServiceRegistry(ServiceRegistry::defaults());
        $config = new ShipConfig(phpVersion: '8.5', services: ['broadcasting' => 'mercure']);
        $yaml = (new ComposeFileBuilder($registry))->build($config, ShipEnvironment::Production);
        $hub = Yaml::parse($yaml)['services']['mercure'];

        self::assertEqualsCanonicalizing(['MERCURE_JWT_SECRET', 'MERCURE_JWT_ISSUER', 'MERCURE_PUBLIC_URL', 'MERCURE_ALLOWED_ORIGINS'], RequiredEnv::requiredIn($yaml));
        self::assertStringNotContainsString('anonymous', $hub['environment']['MERCURE_EXTRA_DIRECTIVES']);
        self::assertSame([], $hub['ports']);
    }
}
