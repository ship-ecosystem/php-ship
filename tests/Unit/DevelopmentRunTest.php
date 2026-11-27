<?php

declare(strict_types=1);

namespace Ship\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ship\Config\ShipConfig;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

final class DevelopmentRunTest extends TestCase
{
    private string $projectRoot;

    protected function setUp(): void
    {
        $this->projectRoot = sys_get_temp_dir() . '/ship-development-run-' . bin2hex(random_bytes(8));
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('The Docker test double uses a Unix shebang.');
        }
        mkdir($this->projectRoot . '/ship', recursive: true);
        mkdir($this->projectRoot . '/bin');
        (new ShipConfig(phpVersion: '8.4', services: ['runtime' => 'octane-frankenphp'], serviceNames: ['app' => 'client-app']))->toFile($this->projectRoot . '/ship.json');
        $fake = $this->projectRoot . '/bin/docker';
        file_put_contents($fake, '#!' . PHP_BINARY . "\n" . <<<'PHP'
            <?php
            $args = array_slice($argv, 1);
            $path = $args[0] === 'compose' ? $args[2] : null;
            $compose = $path === null ? null : file_get_contents($path);
            file_put_contents('docker.log', json_encode(['args' => $args, 'compose' => $compose], JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
            $marker = array_search('ship-run', $args, true);
            $command = $marker === false ? [] : array_slice($args, $marker + 1);
            if ($command === ['php', 'artisan', 'reverb:install', '--no-interaction']) {
                mkdir('config');
                touch('config/reverb.php');
                file_put_contents('.env', "REVERB_APP_ID=123456\nREVERB_APP_KEY=test-key\nREVERB_APP_SECRET=test-secret\n", FILE_APPEND);
                file_put_contents('.env', 'VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"' . "\n", FILE_APPEND);
            }
            exit(in_array('fail-test', $command, true) ? 47 : 0);
            PHP);
        chmod($fake, 0o755);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectRoot);
    }

    public function test_run_uses_the_development_app_and_removes_its_temporary_files(): void
    {
        $repository = $this->projectRoot . '/local package';
        mkdir($repository);
        file_put_contents($repository . '/composer.json', '{}');
        file_put_contents($this->projectRoot . '/composer.json', json_encode(['repositories' => [['type' => 'path', 'url' => $repository]]], JSON_THROW_ON_ERROR));
        $generated = $this->projectRoot . '/ship/docker-compose.generated.yml';
        file_put_contents($generated, 'existing model');

        $process = $this->ship('run', '--env', 'BOOT_TEST=works', '--', 'php', 'artisan', 'test', '--help', '--no-interaction');

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        [$call] = $this->calls();
        $args = $call['args'];
        self::assertContains('--rm', $args);
        self::assertContains('--no-deps', $args);
        self::assertContains('--build', $args);
        self::assertContains('BOOT_TEST=works', $args);
        self::assertContains("{$repository}:{$repository}:ro", $args);
        self::assertSame(['client-app', '-c', 'exec "$@"', 'ship-run', 'php', 'artisan', 'test', '--help', '--no-interaction'], array_slice($args, -9));
        $service = Yaml::parse($call['compose'])['services']['client-app'];
        self::assertSame('dev', $service['build']['target']);
        self::assertSame('ship/Dockerfile.frankenphp', $service['build']['dockerfile']);
        self::assertSame([], glob($this->projectRoot . '/ship/.run-*'));
        self::assertSame('existing model', file_get_contents($generated));
    }

    public function test_a_failed_command_preserves_the_exit_code_and_cleans_up_its_container(): void
    {
        $process = $this->ship('run', 'php', 'fail-test');

        self::assertSame(47, $process->getExitCode());
        [$run, $cleanup] = $this->calls();
        $container = $run['args'][array_search('--name', $run['args'], true) + 1];
        self::assertSame(['rm', '--force', '--volumes', $container], $cleanup['args']);
        self::assertSame([], glob($this->projectRoot . '/ship/.run-*'));
    }

    public function test_reverb_setup_uses_declared_yarn_even_without_a_lockfile(): void
    {
        touch($this->projectRoot . '/artisan');
        mkdir($this->projectRoot . '/vendor/laravel/reverb', recursive: true);
        touch($this->projectRoot . '/vendor/autoload.php');
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        file_put_contents($this->projectRoot . '/.env', "BROADCAST_CONNECTION=reverb\nREVERB_APP_KEY=\n");
        file_put_contents($this->projectRoot . '/package.json', '{"packageManager":"yarn@4.18.1","scripts":{"build":"vite build"}}');

        $process = $this->ship('reverb:setup');

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        $calls = $this->calls();
        self::assertContains('BROADCAST_CONNECTION=log', $calls[0]['args']);
        self::assertSame([
            ['php', 'artisan', 'install:broadcasting', '--reverb', '--without-node', '--no-interaction'],
            ['php', 'artisan', 'reverb:install', '--no-interaction'],
            ['yarn', 'add', '-D', 'laravel-echo', 'pusher-js'],
            ['yarn', 'run', 'build'],
        ], array_map(static fn (array $call): array => array_slice($call['args'], array_search('ship-run', $call['args'], true) + 1), $calls));
        self::assertStringNotContainsString("REVERB_APP_KEY=\n", (string) file_get_contents($this->projectRoot . '/.env'));
    }

    private function ship(string ...$args): Process
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/bin/ship', ...$args], $this->projectRoot, [
            'PATH' => $this->projectRoot . '/bin' . PATH_SEPARATOR . getenv('PATH'),
        ]);
        $process->run();

        return $process;
    }

    /** @return list<array{args: list<string>, compose: ?string}> */
    private function calls(): array
    {
        return array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($this->projectRoot . '/docker.log', FILE_IGNORE_NEW_LINES));
    }
}
