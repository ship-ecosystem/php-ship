<?php

declare(strict_types=1);

namespace Ship\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ship\Config\ShipConfig;
use Ship\Console\Commands\InitCommand;
use Ship\Contracts\ShipEnvironment;
use Ship\Docker\ComposeFileBuilder;
use Ship\Services\ServiceRegistry;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

final class PortPublishingTest extends TestCase
{
    private string $projectRoot;

    protected function setUp(): void
    {
        $this->projectRoot = sys_get_temp_dir() . '/ship-ports-' . bin2hex(random_bytes(8));
        mkdir($this->projectRoot);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectRoot);
    }

    public function test_new_init_publishes_only_the_site_in_development(): void
    {
        $tester = $this->init();
        self::assertSame(0, $tester->execute([], ['interactive' => false]));

        $config = ShipConfig::fromFile($this->projectRoot . '/ship.json');
        self::assertSame(['development' => ['webserver:80'], 'production' => []], $config->portPublishing);
        self::assertStringContainsString('Published host → container ports', $tester->getDisplay());
    }

    public function test_init_can_publish_different_ports_for_local_and_production_clients(): void
    {
        file_put_contents($this->projectRoot . '/.env', "POSTGRES_HOST_PORT_5432=15432\n");
        $tester = $this->init();
        $tester->setInputs([
            '', 'Database', 'PostgreSQL', 'no', 'no',
            '', '', '', '', '', '8.5', '24',
            '2,3', '2',
        ]);

        self::assertSame(0, $tester->execute([]));
        $config = ShipConfig::fromFile($this->projectRoot . '/ship.json');
        self::assertSame(['development' => ['webserver:80', 'postgres:5432'], 'production' => ['postgres:5432']], $config->portPublishing);
        self::assertStringContainsString('postgres  15432 → 5432/TCP', $tester->getDisplay());
        self::assertStringContainsString('Published ports can be reached from outside the server', $tester->getDisplay());

        $rerun = $this->init();
        $rerun->setInputs(['']);
        self::assertSame(0, $rerun->execute([]));
        self::assertSame($config->portPublishing, ShipConfig::fromFile($this->projectRoot . '/ship.json')->portPublishing);
    }

    public function test_new_selection_is_applied_per_port_after_renames_and_named_instances(): void
    {
        $config = new ShipConfig(
            phpVersion: '8.5',
            services: ['database' => 'postgres', 'storage' => 'silo', 'testing' => 'selenium'],
            additionalServices: [['group' => 'database', 'service' => 'postgres', 'name' => 'reporting']],
            serviceNames: ['postgres' => 'main-db'],
            publishPorts: true,
            processes: ['stream' => 'php stream.php'],
            processHttp: ['stream' => ['port' => 8080, 'role' => 'site', 'health' => null, 'urlSetting' => null]],
            portPublishing: [
                'development' => ['webserver:80', 'main-db:5432', 'silo:9001'],
                'production' => ['postgres-reporting:5432', 'stream:8080', 'selenium:4444'],
            ],
        );
        $builder = new ComposeFileBuilder(new ServiceRegistry(ServiceRegistry::defaults()));
        $development = Yaml::parse($builder->build($config, ShipEnvironment::Development))['services'];
        $production = Yaml::parse($builder->build($config, ShipEnvironment::Production))['services'];

        self::assertSame(['127.0.0.1:${APP_PORT:-80}:80'], $development['webserver']['ports']);
        self::assertSame(['127.0.0.1:${MAIN_DB_HOST_PORT_5432:-5432}:5432'], $development['main-db']['ports']);
        self::assertSame(['127.0.0.1:${SILO_CONSOLE_PORT:-9001}:9001'], $development['silo']['ports']);
        self::assertSame('main-db', $development['app']['environment']['DB_HOST']);
        self::assertSame('5432', $development['app']['environment']['DB_PORT']);
        self::assertArrayNotHasKey('ports', $development['postgres-reporting']);
        self::assertArrayNotHasKey('ports', $development['selenium']);
        self::assertArrayNotHasKey('ports', $development['app']);
        self::assertArrayNotHasKey('ports', $production['main-db']);
        self::assertArrayNotHasKey('ports', $production['silo']);
        self::assertArrayNotHasKey('ports', $production['webserver']);
        self::assertArrayNotHasKey('selenium', $production);
        self::assertSame(['${POSTGRES_REPORTING_HOST_PORT_5432:-5432}:5432'], $production['postgres-reporting']['ports']);
        self::assertSame(['${STREAM_PORT:-8080}:8080'], $production['stream']['ports']);
    }

    public function test_init_defaults_to_legacy_mappings_for_an_existing_project(): void
    {
        $path = $this->projectRoot . '/ship.json';
        (new ShipConfig(phpVersion: '8.5', services: ['database' => 'postgres', 'storage' => 'silo'], publishPorts: true))->toFile($path);
        $tester = $this->init();
        $tester->setInputs(['']);

        self::assertSame(0, $tester->execute([]));
        $config = ShipConfig::fromFile($path);
        self::assertSame(['development' => ['app:5173', 'webserver:80', 'silo:9001'], 'production' => ['webserver:80', 'silo:9001']], $config->portPublishing);
        self::assertFalse($config->publishPorts);
    }

    public function test_bad_explicit_config_cannot_fall_back_to_the_legacy_public_setting(): void
    {
        $path = $this->projectRoot . '/ship.json';
        file_put_contents($path, '{"publishPorts":true,"portPublishing":{"development":[],"production":["postgres:65536"]}}');
        $tester = $this->init();
        self::assertSame(0, $tester->execute([], ['interactive' => false]));
        self::assertSame(['development' => [], 'production' => []], ShipConfig::fromFile($path)->portPublishing);
    }

    private function init(): CommandTester
    {
        return new CommandTester(new InitCommand($this->projectRoot, new ServiceRegistry(ServiceRegistry::defaults())));
    }
}
