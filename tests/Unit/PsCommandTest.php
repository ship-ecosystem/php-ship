<?php

declare(strict_types=1);

namespace Ship\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class PsCommandTest extends TestCase
{
    private string $projectRoot;

    protected function setUp(): void
    {
        $tempDirectory = sys_get_temp_dir();
        $this->projectRoot = (realpath($tempDirectory) ?: $tempDirectory) . '/ship-ps-' . bin2hex(random_bytes(8));
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('The Docker test double uses a Unix shebang.');
        }

        mkdir($this->projectRoot . '/bin', recursive: true);
        $docker = $this->projectRoot . '/bin/docker';
        file_put_contents($docker, '#!' . PHP_BINARY . "\n" . <<<'PHP'
            <?php
            $args = array_slice($argv, 1);
            echo json_encode($args, JSON_THROW_ON_ERROR), "\n";
            if (in_array('unknown-service', $args, true)) {
                fwrite(STDERR, "no such service: unknown-service\n");
                exit(1);
            }
            PHP);
        chmod($docker, 0o755);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectRoot);
    }

    public function test_ps_targets_the_development_stack_and_forwards_compose_options(): void
    {
        $compose = $this->projectRoot . '/docker/ship/docker-compose.generated.yml';
        $override = $this->projectRoot . '/docker-compose.override.yml';
        mkdir(dirname($compose), recursive: true);
        file_put_contents($compose, 'services: {}');
        file_put_contents($override, 'services: {}');

        $process = $this->ship('ps', '--quiet', '--status', 'exited', 'client-app');

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame(
            ['compose', '-f', $compose, '-f', $override, '--project-directory', $this->projectRoot, 'ps', '--all', '--quiet', '--status', 'exited', 'client-app'],
            json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR),
        );

        $process = $this->ship('ps', 'unknown-service');

        self::assertSame(1, $process->getExitCode());
        self::assertSame("no such service: unknown-service\n", $process->getErrorOutput());
    }

    public function test_ps_explains_how_to_generate_the_missing_compose_file(): void
    {
        $process = $this->ship('ps');

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('php ship up', $process->getOutput());
    }

    public function test_ps_help_is_available_before_the_stack_exists(): void
    {
        $process = $this->ship('ps', '--help');

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('php ship ps --format json', $process->getOutput());
    }

    private function ship(string ...$args): Process
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/bin/ship', ...$args], $this->projectRoot, [
            'PATH' => $this->projectRoot . '/bin' . PATH_SEPARATOR . getenv('PATH'),
        ]);
        $process->run();

        return $process;
    }
}
