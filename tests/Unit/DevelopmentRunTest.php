<?php

declare(strict_types=1);

namespace Ship\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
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
        $tempDirectory = sys_get_temp_dir();
        $this->projectRoot = (realpath($tempDirectory) ?: $tempDirectory) . '/ship-development-run-' . bin2hex(random_bytes(8));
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
            $files = array_keys($args, '-f', true);
            $overlay = count($files) === 3 ? file_get_contents($args[end($files) + 1]) : null;
            file_put_contents('docker.log', json_encode(['args' => $args, 'compose' => $compose, 'overlay' => $overlay], JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
            if (in_array('config', $args, true)) {
                echo file_get_contents('resolved-compose.json');
                exit(0);
            }
            if (in_array('build', $args, true)) {
                if (getenv('SHIP_TEST_BUILD_PROGRESS') === '1') {
                    echo "\e[31m#8 Installing packages\e[0m\n";
                    usleep(200_000);
                    fwrite(STDERR, '#9 Exporting');
                    usleep(120_000);
                    fwrite(STDERR, ' layers ' . str_repeat('界', 80) . "\r\n");
                    usleep(200_000);
                    exit(0);
                }
                echo "#8 CACHED\n";
                fwrite(STDERR, "Build stderr <detail>\n");
                exit(getenv('SHIP_TEST_BUILD_FAIL') === '1' ? 37 : 0);
            }
            if (in_array('up', $args, true)) {
                echo "Container client-app Starting\n";
                exit(13);
            }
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
        [$build, $call] = $this->calls();
        self::assertSame(['--progress', 'plain', 'build', 'client-app'], array_slice($build['args'], -4));
        self::assertSame($call['compose'], $build['compose']);
        $args = $call['args'];
        self::assertContains('--rm', $args);
        self::assertContains('--no-deps', $args);
        self::assertNotContains('--build', $args);
        self::assertSame(['--pull', 'never'], array_slice($args, array_search('--pull', $args, true), 2));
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
        [, $run, $cleanup] = $this->calls();
        $container = $run['args'][array_search('--name', $run['args'], true) + 1];
        self::assertSame(['rm', '--force', '--volumes', $container], $cleanup['args']);
        self::assertSame([], glob($this->projectRoot . '/docker/ship/.run-*'));
    }

    public function test_run_preserves_stdin_for_setup_prompts(): void
    {
        $process = $this->ship('run', 'php', 'artisan', 'install:broadcasting');

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        self::assertMatchesRegularExpression('/^Building the development app image for [^\r\n]+…\nWhich broadcaster\?\nSelected Laravel Reverb\n$/', $process->getOutput());
        self::assertStringContainsString("Which broadcaster?\nSelected Laravel Reverb\n", $process->getOutput());
        self::assertSame('', $process->getErrorOutput());
        [, $call] = $this->calls();
        self::assertContains('--interactive', $call['args']);
        self::assertContains('-T', $call['args']);
    }

    public function test_failed_build_is_replayed_without_starting_the_command(): void
    {
        $process = $this->shipWithEnvironment(['SHIP_TEST_BUILD_FAIL' => '1'], 'run', 'php', 'fail-test');

        self::assertSame(37, $process->getExitCode());
        self::assertStringContainsString("#8 CACHED\n", $process->getErrorOutput());
        self::assertStringContainsString("Build stderr <detail>\n", $process->getErrorOutput());
        self::assertCount(1, $this->calls());
        self::assertSame([], glob($this->projectRoot . '/docker/ship/.run-*'));
    }

    public function test_verbose_run_prints_build_output_and_keeps_command_input(): void
    {
        $process = $this->ship('-v', 'run', 'php', 'artisan', 'install:broadcasting');

        self::assertSame(0, $process->getExitCode());
        self::assertStringContainsString("#8 CACHED\nWhich broadcaster?\nSelected Laravel Reverb\n", $process->getOutput());
        self::assertStringContainsString("Build stderr <detail>\n", $process->getErrorOutput());
    }

    public function test_up_builds_then_shows_compose_startup_progress(): void
    {
        $process = $this->shipWithEnvironment(['CI' => 'true'], '--ansi', 'up');

        self::assertSame(13, $process->getExitCode());
        self::assertMatchesRegularExpression('/Building development images for [^\r\n]+…\nContainer client-app Starting\n/', $process->getOutput());
        self::assertStringNotContainsString("\e[2K", $process->getOutput());
        self::assertStringNotContainsString('CACHED', $process->getOutput());
        [$build, $startup] = $this->calls();
        self::assertSame(['--progress', 'plain', 'build'], array_slice($build['args'], -3));
        self::assertSame(['up', '--no-build', '-d'], array_slice($startup['args'], -3));
    }

    public function test_interactive_build_shows_dimmed_activity_before_starting_containers(): void
    {
        if (!Process::isPtySupported()) {
            self::markTestSkipped('This test needs a pseudo-terminal.');
        }

        $compose = $this->projectRoot . '/docker/ship/docker-compose.generated.yml';
        file_put_contents($compose, 'services: {}');
        $script = <<<'PHP'
            require $argv[1];
            $builder = new \Ship\Docker\ImageBuilder(new \Ship\Runtime\ProcessRunner());
            $output = new \Symfony\Component\Console\Output\ConsoleOutput(decorated: true);
            $status = $builder->build(['docker', 'compose', '-f', $argv[2]], getcwd(), 'Building development images…', $output);
            echo "Container client-app Starting\n";
            exit($status);
            PHP;
        $process = new Process([PHP_BINARY, '-r', $script, dirname(__DIR__, 2) . '/vendor/autoload.php', $compose], $this->projectRoot, [
            'PATH' => $this->projectRoot . '/bin' . PATH_SEPARATOR . getenv('PATH'),
            'TERM' => 'xterm',
            'CI' => false,
            'COLUMNS' => '55',
            'SHIP_TEST_BUILD_PROGRESS' => '1',
        ]);
        $process->setPty(true);
        $process->run();

        $output = $process->getOutput();
        self::assertSame(0, $process->getExitCode(), $output . $process->getErrorOutput());
        self::assertStringContainsString("\e[2m  #8 Installing packages\e[0m", $output);
        self::assertMatchesRegularExpression('/\x1b\[2m  #9 Exporting layers 界+…\x1b\[0m/u', $output);
        self::assertStringNotContainsString("\e[31m#8", $output);
        self::assertStringNotContainsString(str_repeat('界', 80), $output);
        self::assertMatchesRegularExpression('/\x1b\[1A\r\x1b\[2KBuilding development images…\r?\nContainer client-app Starting/', $output);
    }

    public function test_up_keeps_the_built_local_tag_without_changing_image_only_pull_policies(): void
    {
        touch($this->projectRoot . '/docker-compose.override.yml');
        file_put_contents($this->projectRoot . '/resolved-compose.json', '{"services":{"client-app":{"build":{"target":"dev"},"image":"app:dev","pull_policy":"always"},"db":{"image":"postgres:17","pull_policy":"always"}}}');

        self::assertSame(13, $this->ship('up')->getExitCode());
        [, , $startup] = $this->calls();
        self::assertSame(['services' => ['client-app' => ['pull_policy' => 'build']]], json_decode($startup['overlay'], true));
        $path = $startup['args'][array_keys($startup['args'], '-f', true)[2] + 1];
        self::assertFileDoesNotExist($path);
    }

    public function test_run_allows_pulling_an_image_when_the_override_removes_the_build(): void
    {
        touch($this->projectRoot . '/docker-compose.override.yml');
        file_put_contents($this->projectRoot . '/resolved-compose.json', '{"services":{"client-app":{"image":"php:8.4"}}}');

        self::assertSame(0, $this->ship('run', 'php', '--version')->getExitCode());
        [, $config, $run] = $this->calls();
        self::assertSame(['config', '--no-env-resolution', '--format', 'json', 'client-app'], array_slice($config['args'], -5));
        self::assertNotContains('--pull', $run['args']);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function productionCommands(): iterable
    {
        yield 'build' => [['build']];
        yield 'release' => [['release', '--tag', 'test-release']];
    }

    /** @param list<string> $command */
    #[DataProvider('productionCommands')]
    public function test_production_commands_replay_build_failures_and_preserve_the_exit_code(array $command): void
    {
        self::assertSame(0, $this->ship('init', '--no-interaction')->getExitCode());
        file_put_contents($this->projectRoot . '/docker.log', '');
        $process = $this->shipWithEnvironment(['SHIP_TEST_BUILD_FAIL' => '1'], ...$command);

        self::assertSame(37, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        self::assertStringContainsString('Building production images for ', $process->getOutput());
        self::assertStringContainsString("Build stderr <detail>\n", $process->getErrorOutput());
        self::assertCount(1, $this->calls());
        [$build] = $this->calls();
        self::assertContains($this->projectRoot . '/docker/ship/docker-compose.production.yml', $build['args']);
        self::assertSame(['build', 'client-app'], array_slice($build['args'], -2));
        self::assertDirectoryDoesNotExist($this->projectRoot . '/dist/ship/test-release');
    }

    private function ship(string ...$args): Process
    {
        return $this->shipWithEnvironment([], ...$args);
    }

    private function shipWithEnvironment(array $env, string ...$args): Process
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/bin/ship', ...$args], $this->projectRoot, $env + [
            'PATH' => $this->projectRoot . '/bin' . PATH_SEPARATOR . getenv('PATH'),
        ]);
        $process->setInput("Laravel Reverb\n");
        $process->run();

        return $process;
    }

    /** @return list<array{args: list<string>, compose: ?string, overlay: ?string}> */
    private function calls(): array
    {
        return array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($this->projectRoot . '/docker.log', FILE_IGNORE_NEW_LINES));
    }
}
