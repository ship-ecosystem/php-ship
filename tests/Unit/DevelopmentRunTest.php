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
        mkdir($this->projectRoot . '/docker/ship', recursive: true);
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
            if ($command === ['php', 'artisan', 'install:broadcasting']) {
                echo "Which broadcaster?\n";
                echo 'Selected ' . trim((string) fgets(STDIN)) . "\n";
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
        $generated = $this->projectRoot . '/docker/ship/docker-compose.generated.yml';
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
        self::assertSame('docker/ship/Dockerfile.frankenphp', $service['build']['dockerfile']);
        self::assertSame([], glob($this->projectRoot . '/docker/ship/.run-*'));
        self::assertSame('existing model', file_get_contents($generated));
    }

    public function test_a_failed_command_preserves_the_exit_code_and_cleans_up_its_container(): void
    {
        $process = $this->ship('run', 'php', 'fail-test');

        self::assertSame(47, $process->getExitCode());
        [$run, $cleanup] = $this->calls();
        $container = $run['args'][array_search('--name', $run['args'], true) + 1];
        self::assertSame(['rm', '--force', '--volumes', $container], $cleanup['args']);
        self::assertSame([], glob($this->projectRoot . '/docker/ship/.run-*'));
    }

    public function test_run_preserves_stdin_for_setup_prompts(): void
    {
        $process = $this->ship('run', 'php', 'artisan', 'install:broadcasting');

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        self::assertStringContainsString("Which broadcaster?\nSelected Laravel Reverb\n", $process->getOutput());
        [$call] = $this->calls();
        self::assertContains('--interactive', $call['args']);
        self::assertContains('-T', $call['args']);
    }

    private function ship(string ...$args): Process
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/bin/ship', ...$args], $this->projectRoot, [
            'PATH' => $this->projectRoot . '/bin' . PATH_SEPARATOR . getenv('PATH'),
        ]);
        $process->setInput("Laravel Reverb\n");
        $process->run();

        return $process;
    }

    /** @return list<array{args: list<string>, compose: ?string}> */
    private function calls(): array
    {
        return array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($this->projectRoot . '/docker.log', FILE_IGNORE_NEW_LINES));
    }
}
