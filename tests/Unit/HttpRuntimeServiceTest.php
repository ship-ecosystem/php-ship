<?php

declare(strict_types=1);

namespace Ship\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ship\Config\ShipConfig;
use Ship\Contracts\ShipEnvironment;
use Ship\Docker\ComposeFileBuilder;
use Ship\Frameworks\SymfonyAdapter;
use Ship\Frameworks\TempestAdapter;
use Ship\Services\ServiceRegistry;
use Symfony\Component\Yaml\Yaml;

final class HttpRuntimeServiceTest extends TestCase
{
    /** @return iterable<string, array{string, string, list<string>, ?string}> */
    public static function runtimes(): iterable
    {
        foreach (['swoole', 'reactphp'] as $runtime) {
            yield $runtime => [$runtime, 'Dockerfile', ['php', '${APP_SERVER_SCRIPT:-server.php}'], null];
        }
        yield 'roadrunner' => ['roadrunner', 'Dockerfile', ['rr', 'serve', '-c', '${ROADRUNNER_CONFIG:-.rr.yaml}'], null];
        yield 'frankenphp' => ['frankenphp', 'Dockerfile.frankenphp', [
            'frankenphp', 'php-server', '--root', '${FRANKENPHP_DOCUMENT_ROOT:-public}', '--listen', '0.0.0.0:8000',
        ], null];

        foreach (['symfony' => 'index', 'tempest' => 'worker'] as $framework => $worker) {
            yield $framework => [$framework . '-frankenphp', 'Dockerfile.frankenphp', [
                'frankenphp', 'run', '--config', '/usr/local/share/ship/frankenphp.Caddyfile', '--adapter', 'caddyfile',
            ], '${FRANKENPHP_WORKER:-/var/www/html/public/' . $worker . '.php}'];
        }
    }

    /** @param list<string> $command */
    #[DataProvider('runtimes')]
    public function test_app_serves_http_in_both_environments(string $runtime, string $dockerfile, array $command, ?string $worker): void
    {
        $registry = new ServiceRegistry([
            ...ServiceRegistry::defaults(),
            ...(new SymfonyAdapter())->services(),
            ...(new TempestAdapter())->services(),
        ]);
        $builder = new ComposeFileBuilder($registry);
        $config = new ShipConfig(
            phpVersion: '8.5',
            services: ['runtime' => $runtime],
            serviceNames: ['app' => 'my-app'],
            publishPorts: false,
        );

        foreach ([ShipEnvironment::Development, ShipEnvironment::Production] as $environment) {
            $services = Yaml::parse($builder->build($config, $environment))['services'];

            self::assertArrayNotHasKey('webserver', $services);
            $app = $services['my-app'];
            self::assertSame($command, $app['command']);
            self::assertSame($worker, $app['environment']['FRANKENPHP_WORKER'] ?? null);
            self::assertSame('docker/ship/' . $dockerfile, $app['build']['dockerfile']);
            self::assertSame($environment->isDevelopment() ? 'dev' : 'prod', $app['build']['target']);
            self::assertSame('8.5', $app['build']['args']['PHP_VERSION']);
            self::assertSame($runtime === 'swoole' ? 'swoole' : 'fpm', $app['build']['args']['OCTANE_RUNTIME']);
            self::assertSame($runtime === 'roadrunner' ? 'php-with-roadrunner' : null, $app['build']['args']['SHIP_PHP_BASE'] ?? null);
            self::assertStringContainsString('127.0.0.1:8000', $app['healthcheck']['test'][3]);
            if ($environment->isDevelopment()) {
                self::assertContains('127.0.0.1:${APP_PORT:-80}:8000', $app['ports']);
            } else {
                self::assertSame([], $app['ports']);
            }
            self::assertSame($environment->isDevelopment() ? null : 'www-data', $app['environment']['SHIP_RUN_AS'] ?? null);
        }
    }

    public function test_standalone_swoole_uses_the_pinned_extension_once(): void
    {
        $builder = new ComposeFileBuilder(new ServiceRegistry(ServiceRegistry::defaults()));
        $config = new ShipConfig(phpVersion: '8.5', services: ['runtime' => 'swoole'], phpExtensions: ['swoole', 'bcmath']);

        $args = Yaml::parse($builder->build($config, ShipEnvironment::Development))['services']['app']['build']['args'];

        self::assertSame('swoole', $args['OCTANE_RUNTIME']);
        self::assertSame('bcmath', $args['PHP_EXTENSIONS']);
    }
}
