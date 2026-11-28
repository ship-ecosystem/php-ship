<?php

declare(strict_types=1);

namespace Ship\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ship\Config\ShipConfig;
use Ship\Contracts\ShipEnvironment;
use Ship\Docker\ComposeFileBuilder;
use Ship\Services\OctaneRoadRunnerService;
use Ship\Services\ServiceRegistry;
use Ship\Support\PhpSecurityFloor;
use Symfony\Component\Yaml\Yaml;

final class OctaneRoadRunnerServiceTest extends TestCase
{
    public function test_it_starts_octane_with_the_roadrunner_server(): void
    {
        $fragment = (new OctaneRoadRunnerService())->composeFragment(ShipEnvironment::Production);

        $command = $fragment['app']['command'];
        self::assertSame(['sh', '-c'], array_slice($command, 0, 2));
        self::assertStringContainsString('rr_config=/usr/local/share/ship/octane-roadrunner.yaml', $command[2]);
        self::assertStringContainsString('if [ -f .rr.yaml ]; then rr_config=.rr.yaml; fi', $command[2]);
        self::assertStringContainsString('exec php artisan octane:start --server=roadrunner --host=0.0.0.0 --port=8000 --rr-config="$$rr_config"', $command[2]);
        self::assertSame(['${APP_PORT:-80}:8000'], $fragment['app']['ports']);
    }

    public function test_dev_and_prod_select_the_images_that_bundle_roadrunner(): void
    {
        $builder = new ComposeFileBuilder(new ServiceRegistry([new OctaneRoadRunnerService()]));
        $config = new ShipConfig(phpVersion: '8.5', services: ['runtime' => 'octane-roadrunner']);
        $dev = Yaml::parse($builder->build($config, ShipEnvironment::Development));
        $prod = Yaml::parse($builder->build($config, ShipEnvironment::Production));

        self::assertSame('dev-octane-roadrunner', $dev['services']['app']['build']['target']);
        self::assertSame('prod-octane-roadrunner', $prod['services']['app']['build']['target']);
        self::assertSame(PhpSecurityFloor::buildArg(), $dev['services']['app']['build']['args']['PHP_SECURITY_FLOOR']);
        self::assertSame(PhpSecurityFloor::buildArg(), $prod['services']['app']['build']['args']['PHP_SECURITY_FLOOR']);
    }

    /**
     * Dev only, and gated at container boot on node_modules/chokidar existing (see
     * OctaneSwooleServiceTest).
     */
    public function test_watch_is_conditional_on_chokidar_and_only_checked_in_development(): void
    {
        $dev = (new OctaneRoadRunnerService())->composeFragment(ShipEnvironment::Development);
        $prod = (new OctaneRoadRunnerService())->composeFragment(ShipEnvironment::Production);

        self::assertStringContainsString('if [ -d node_modules/chokidar ]; then', $dev['app']['command'][2]);
        self::assertStringContainsString('--watch; else', $dev['app']['command'][2]);
        self::assertStringNotContainsString('chokidar', $prod['app']['command'][2]);
        self::assertStringNotContainsString('--watch', $prod['app']['command'][2]);
    }

    public function test_octane_server_env_var_matches_the_server_flag(): void
    {
        self::assertSame('roadrunner', (new OctaneRoadRunnerService())->environmentVariables()['OCTANE_SERVER']);
    }

    /**
     * Every Octane runtime serves HTTP itself, so nginx ("webserver") isn't needed.
     */
    public function test_it_removes_the_webserver_service(): void
    {
        self::assertSame(['webserver'], (new OctaneRoadRunnerService())->removes());
    }

    /**
     * An Octane server would otherwise run as root in production (see EntrypointScriptBuilder).
     * Dev doesn't read SHIP_RUN_AS.
     */
    public function test_it_asks_the_entrypoint_to_drop_to_www_data_in_production_only(): void
    {
        $dev = (new OctaneRoadRunnerService())->composeFragment(ShipEnvironment::Development);
        $prod = (new OctaneRoadRunnerService())->composeFragment(ShipEnvironment::Production);

        self::assertSame(['SHIP_RUN_AS' => 'www-data'], $prod['app']['environment']);
        self::assertSame([], $dev['app']['environment']);
    }
}
