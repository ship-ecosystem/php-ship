<?php

declare(strict_types=1);

namespace Ship\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ship\Config\ShipConfig;
use Ship\Contracts\ShipEnvironment;
use Ship\Docker\ComposeFileBuilder;
use Ship\Docker\RequiredEnv;
use Ship\Services\ClickHouseService;
use Ship\Services\ServiceRegistry;
use Symfony\Component\Yaml\Yaml;

final class ClickHouseServiceTest extends TestCase
{
    public function test_primary_instance_provisions_the_application_database_and_exposes_both_protocols(): void
    {
        $service = new ClickHouseService();
        $definition = $service->composeFragment(ShipEnvironment::Development)['clickhouse'];
        $settings = $service->environmentVariables();

        self::assertSame([8123, 9000], $definition['expose']);
        self::assertArrayNotHasKey('ports', $definition);
        self::assertArrayNotHasKey('DB_CONNECTION', $settings);
        self::assertSame('http://clickhouse:8123', $settings['CLICKHOUSE_HTTP_URL']);
        self::assertSame('9000', $settings['CLICKHOUSE_PORT']);
        foreach (['CLICKHOUSE_DB', 'CLICKHOUSE_USER', 'CLICKHOUSE_PASSWORD'] as $variable) {
            self::assertSame($settings[$variable], $definition['environment'][$variable]);
        }
        self::assertStringContainsString('"$$CLICKHOUSE_PASSWORD"', $definition['healthcheck']['test'][1]);
        self::assertSame('clickhouse', $service->databaseShellCommand()['service']);
    }

    public function test_named_instance_keeps_its_volume_when_renamed_and_requires_its_own_production_password(): void
    {
        $service = new ClickHouseService();
        $config = new ShipConfig(
            phpVersion: ShipConfig::DEFAULT_PHP_VERSION,
            services: ['database' => 'postgres'],
            additionalServices: [['group' => 'database', 'service' => 'clickhouse', 'name' => 'warehouse']],
            serviceNames: ['clickhouse-warehouse' => 'reporting-db'],
        );
        $builder = new ComposeFileBuilder(new ServiceRegistry(ServiceRegistry::defaults()));
        $yaml = $builder->build($config, ShipEnvironment::Production);
        $services = Yaml::parse($yaml)['services'];

        self::assertSame('postgres', $services['app']['environment']['DB_HOST']);
        self::assertSame('reporting-db', $services['app']['environment']['WAREHOUSE_CLICKHOUSE_HOST']);
        self::assertSame('http://reporting-db:8123', $services['app']['environment']['WAREHOUSE_CLICKHOUSE_HTTP_URL']);
        self::assertSame(['ship-clickhouse-warehouse-data:/var/lib/clickhouse'], $services['reporting-db']['volumes']);
        self::assertContains('WAREHOUSE_CLICKHOUSE_PASSWORD', RequiredEnv::requiredIn($yaml));
        self::assertSame('clickhouse-warehouse', $service->databaseShellCommand('warehouse')['service']);
    }
}
