<?php

declare(strict_types=1);

namespace Ship\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ship\Config\ShipConfig;
use Ship\Console\Commands\InitCommand;
use Ship\Contracts\ShipEnvironment;
use Ship\Docker\ComposeFileBuilder;
use Ship\Docker\EnvFile;
use Ship\Docker\PortPublishing;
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

    public function test_new_init_defaults_to_the_site_in_both_environments(): void
    {
        $tester = $this->init();
        self::assertSame(0, $tester->execute([], ['interactive' => false]));

        $config = ShipConfig::fromFile($this->projectRoot . '/ship.json');
        self::assertSame(['development' => ['webserver:80'], 'production' => ['webserver:80']], $config->portPublishing);
        self::assertSame('80', EnvFile::parse($this->projectRoot . '/.env')['APP_PORT']);
        self::assertSame('80', EnvFile::parse($this->projectRoot . '/.env.production')['APP_PORT']);
        self::assertStringContainsString('Host binding', $tester->getDisplay());
    }

    public function test_init_can_publish_different_ports_for_local_and_production_clients(): void
    {
        file_put_contents($this->projectRoot . '/.env', "APP_URL=http://localhost\nPOSTGRES_HOST_PORT_5432=15432\n");
        $tester = $this->init();
        $tester->setInputs([
            '', 'Database', 'PostgreSQL', 'no', 'no',
            '', '', '', '', '', '8.5', '24',
            '1,3', '8084', '', '2', '25432',
        ]);

        self::assertSame(0, $tester->execute([]));
        $config = ShipConfig::fromFile($this->projectRoot . '/ship.json');
        self::assertSame(['development' => ['webserver:80', 'postgres:5432'], 'production' => ['postgres:5432']], $config->portPublishing);
        self::assertSame('http://localhost:8084', EnvFile::parse($this->projectRoot . '/.env')['APP_URL']);
        self::assertSame('15432', EnvFile::parse($this->projectRoot . '/.env')['POSTGRES_HOST_PORT_5432']);
        self::assertSame('25432', EnvFile::parse($this->projectRoot . '/.env.production')['POSTGRES_HOST_PORT_5432']);
        self::assertStringContainsString('127.0.0.1:15432', $tester->getDisplay());
        self::assertStringContainsString('25432', $tester->getDisplay());
        self::assertStringContainsString('Published ports may be public', $tester->getDisplay());

        $rerun = $this->init();
        $rerun->setInputs(['']);
        self::assertSame(0, $rerun->execute([]));
        self::assertSame($config->portPublishing, ShipConfig::fromFile($this->projectRoot . '/ship.json')->portPublishing);
        self::assertSame('25432', EnvFile::parse($this->projectRoot . '/.env.production')['POSTGRES_HOST_PORT_5432']);
    }

    public function test_conflicting_redis_and_valkey_defaults_skip_a_reserved_host_port(): void
    {
        $config = new ShipConfig(
            phpVersion: '8.5',
            services: ['cache' => 'redis'],
            additionalServices: [
                ['group' => 'cache', 'service' => 'valkey', 'name' => 'queue'],
                ['group' => 'cache', 'service' => 'redis', 'name' => 'sessions'],
            ],
            portPublishing: [
                'development' => ['webserver:80', 'redis:6379', 'valkey-queue:6379', 'redis-sessions:6379'],
                'production' => [],
            ],
        );
        $config->toFile($this->projectRoot . '/ship.json');
        file_put_contents($this->projectRoot . '/.env', "REDIS_SESSIONS_HOST_PORT_6379=6380\n");
        $tester = $this->init();
        $tester->setInputs(['']);

        self::assertSame(0, $tester->execute([]));
        $development = EnvFile::parse($this->projectRoot . '/.env');
        self::assertSame('6379', $development['REDIS_HOST_PORT_6379']);
        self::assertSame('6380', $development['REDIS_SESSIONS_HOST_PORT_6379']);
        self::assertSame('6381', $development['VALKEY_QUEUE_HOST_PORT_6379']);
        $production = EnvFile::parse($this->projectRoot . '/.env.production');
        self::assertArrayNotHasKey('VALKEY_QUEUE_HOST_PORT_6379', $production);
        self::assertSame([], ShipConfig::fromFile($this->projectRoot . '/ship.json')->portPublishing['production']);
    }

    public function test_suggestions_respect_confirmed_ports_and_their_protocols(): void
    {
        $suggestions = PortPublishing::suggest([
            'redis' => ['port' => 6379, 'protocol' => 'tcp', 'configured' => false],
            'valkey' => ['port' => 6380, 'protocol' => 'tcp', 'configured' => true],
            'telemetry' => ['port' => 6379, 'protocol' => 'udp', 'configured' => false],
        ], ['tcp' => [6379 => 'cache']]);

        self::assertSame(6381, $suggestions['redis']);
        self::assertSame(6380, $suggestions['valkey']);
        self::assertSame(6379, $suggestions['telemetry']);
    }

    public function test_init_keeps_an_existing_production_bind_address(): void
    {
        file_put_contents($this->projectRoot . '/.env.production', "APP_PORT=127.0.0.1:8080\n");
        $tester = $this->init();
        self::assertSame(0, $tester->execute([], ['interactive' => false]));

        self::assertSame('127.0.0.1:8080', EnvFile::parse($this->projectRoot . '/.env.production')['APP_PORT']);
        self::assertStringContainsString('127.0.0.1:8080', $tester->getDisplay());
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
        self::assertSame(['development' => ['webserver:80', 'app:5173', 'silo:9001'], 'production' => ['webserver:80', 'silo:9001']], $config->portPublishing);
        self::assertFalse($config->publishPorts);
    }

    public function test_storage_and_search_interfaces_can_be_selected_in_each_environment(): void
    {
        $config = new ShipConfig(
            phpVersion: '8.5',
            services: ['storage' => 'seaweedfs', 'search' => 'meilisearch'],
            additionalServices: [['group' => 'storage', 'service' => 'seaweedfs', 'name' => 'archive']],
            serviceNames: ['seaweedfs' => 'files', 'seaweedfs-archive' => 'archive'],
            portPublishing: [
                'development' => ['files:8333', 'files:8888', 'meilisearch:7700'],
                'production' => ['archive:8888', 'meilisearch:7700'],
            ],
        );
        $config->toFile($this->projectRoot . '/ship.json');
        $tester = $this->init();
        $tester->setInputs(['']);

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('SeaweedFS filer UI (files)', $tester->getDisplay());
        self::assertStringContainsString('SeaweedFS filer UI (archive)', $tester->getDisplay());
        self::assertStringContainsString('SeaweedFS S3 API (files)', $tester->getDisplay());
        self::assertStringContainsString('Meilisearch API and search preview (meilisearch)', $tester->getDisplay());

        $saved = ShipConfig::fromFile($this->projectRoot . '/ship.json');
        self::assertEqualsCanonicalizing($config->portPublishing, $saved->portPublishing);
        $builder = new ComposeFileBuilder(new ServiceRegistry(ServiceRegistry::defaults()));
        $dev = Yaml::parse($builder->build($saved, ShipEnvironment::Development))['services'];
        $prod = Yaml::parse($builder->build($saved, ShipEnvironment::Production))['services'];

        self::assertSame([
            '127.0.0.1:${FILES_HOST_PORT_8333:-8333}:8333',
            '127.0.0.1:${FILES_HOST_PORT_8888:-8888}:8888',
        ], $dev['files']['ports']);
        self::assertSame(['${ARCHIVE_HOST_PORT_8888:-8888}:8888'], $prod['archive']['ports']);
        self::assertSame(['127.0.0.1:${MEILISEARCH_HOST_PORT_7700:-7700}:7700'], $dev['meilisearch']['ports']);
        self::assertSame(['${MEILISEARCH_HOST_PORT_7700:-7700}:7700'], $prod['meilisearch']['ports']);
        self::assertArrayNotHasKey('ports', $dev['archive']);
        self::assertArrayNotHasKey('ports', $prod['files']);
    }

    public function test_bad_explicit_config_cannot_fall_back_to_the_legacy_public_setting(): void
    {
        $path = $this->projectRoot . '/ship.json';
        file_put_contents($path, '{"publishPorts":true,"portPublishing":{"development":[],"production":["postgres:65536"]}}');
        $tester = $this->init();
        self::assertSame(0, $tester->execute([], ['interactive' => false]));
        self::assertSame(['development' => [], 'production' => []], ShipConfig::fromFile($path)->portPublishing);
    }

    public function test_garage_admin_ui_is_a_separate_port_in_both_environments(): void
    {
        $config = new ShipConfig(
            phpVersion: '8.5',
            services: ['storage' => 'garage'],
            portPublishing: [
                'development' => ['garage:3900', 'garage:3903'],
                'production' => ['garage:3903'],
            ],
        );
        $config->toFile($this->projectRoot . '/ship.json');
        $tester = $this->init();
        $tester->setInputs(['']);

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Garage S3 API (garage)', $tester->getDisplay());
        self::assertStringContainsString('Garage admin UI and API (garage)', $tester->getDisplay());

        $saved = ShipConfig::fromFile($this->projectRoot . '/ship.json');
        self::assertSame($config->portPublishing, $saved->portPublishing);
        $builder = new ComposeFileBuilder(new ServiceRegistry(ServiceRegistry::defaults()));
        $dev = Yaml::parse($builder->build($saved, ShipEnvironment::Development))['services'];
        $prod = Yaml::parse($builder->build($saved, ShipEnvironment::Production))['services'];

        self::assertSame([
            '127.0.0.1:${GARAGE_HOST_PORT_3900:-3900}:3900',
            '127.0.0.1:${GARAGE_HOST_PORT_3903:-3903}:3903',
        ], $dev['garage']['ports']);
        self::assertSame(['${GARAGE_HOST_PORT_3903:-3903}:3903'], $prod['garage']['ports']);
    }

    private function init(): CommandTester
    {
        return new CommandTester(new InitCommand($this->projectRoot, new ServiceRegistry(ServiceRegistry::defaults())));
    }
}
