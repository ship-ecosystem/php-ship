<?php

declare(strict_types=1);

namespace Ship\Docker;

use Ship\Runtime\ProcessRunner;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

final class ImageBuilder
{
    public function __construct(private readonly ProcessRunner $runner)
    {
    }

    /**
     * @param list<string> $compose Compose prefix with the files and project directory
     * @param list<string> $services Limit the build to these services, or use the active project
     * @param ?array<string, string> $env
     */
    public function build(array $compose, string $cwd, string $message, OutputInterface $output, array $services = [], ?array $env = null): int
    {
        $command = [...$compose, '--progress', 'plain', 'build', ...$services];
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        if ($output->isVerbose()) {
            $output->writeln($message, OutputInterface::OUTPUT_RAW);

            return $this->runner->runBuild($command, $cwd, $env, static function (string $type, string $chunk) use ($output, $errors): void {
                ($type === Process::ERR ? $errors : $output)->write($chunk, options: OutputInterface::OUTPUT_RAW);
            }, null);
        }

        // Keep stdout and stderr in order. Large build logs can spill to disk.
        $log = fopen('php://temp', 'w+b');
        if ($log === false) {
            throw new \RuntimeException('Could not open a temporary image build log.');
        }

        $animate = $output->isDecorated() && !$output->isQuiet()
            && stream_isatty(STDIN) && stream_isatty(STDOUT)
            && getenv('TERM') !== 'dumb' && getenv('CI') === false;
        $progress = null;
        try {
            if ($animate) {
                $frames = ['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏'];
                $frame = 0;
                $progress = static function () use ($output, $message, $frames, &$frame): void {
                    $output->write("\r\e[2K" . $frames[$frame++ % count($frames)] . ' ' . $message, options: OutputInterface::OUTPUT_RAW);
                };
                $progress();
            } else {
                $output->writeln($message, OutputInterface::OUTPUT_RAW);
            }

            try {
                $exitCode = $this->runner->runBuild($command, $cwd, $env, static function (string $type, string $chunk) use ($log): void {
                    fwrite($log, $chunk);
                }, $progress);
            } finally {
                if ($animate) {
                    $output->writeln("\r\e[2K" . $message, OutputInterface::OUTPUT_RAW);
                }
            }

            if ($exitCode !== 0) {
                rewind($log);
                while (($chunk = fread($log, 8192)) !== false && $chunk !== '') {
                    $errors->write($chunk, options: OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);
                }
            }

            return $exitCode;
        } finally {
            fclose($log);
        }
    }

    /**
     * Compose's --build also disables pulls for services it builds. Apply that policy when a
     * user override gives a buildable service an image tag that Compose would otherwise pull.
     *
     * @param list<string> $prefix
     * @param callable(list<string>): int $start
     */
    public function startBuiltStack(array $prefix, string $cwd, OutputInterface $output, callable $start): int
    {
        $services = $this->overriddenServices($prefix, $cwd, $output);
        if (is_int($services)) {
            return $services;
        }
        $policies = [];
        foreach ($services ?? [] as $name => $service) {
            if (isset($service['build'], $service['image']) && !in_array($service['pull_policy'] ?? '', ['never', 'build'], true)) {
                $policies[$name] = ['pull_policy' => 'build'];
            }
        }
        if ($policies === []) {
            return $start($prefix);
        }

        $path = tempnam(sys_get_temp_dir(), 'ship-compose-');
        if ($path === false) {
            throw new \RuntimeException('Could not create a temporary Compose override.');
        }
        try {
            if (file_put_contents($path, json_encode(['services' => $policies], JSON_THROW_ON_ERROR)) === false) {
                throw new \RuntimeException('Could not write the temporary Compose override.');
            }

            return $start([...$prefix, '-f', $path]);
        } finally {
            unlink($path);
        }
    }

    /**
     * The generated one-off app is buildable unless a Compose override replaces its build.
     *
     * @param list<string> $prefix
     * @return list<string>|int
     */
    public function runPullArgs(array $prefix, string $cwd, OutputInterface $output, string $service): array|int
    {
        $services = $this->overriddenServices($prefix, $cwd, $output, $service);
        if (is_int($services)) {
            return $services;
        }

        return $services === null || isset($services[$service]['build']) ? ['--pull', 'never'] : [];
    }

    /**
     * Let Compose resolve merges, includes, and !reset rather than parsing the override alone.
     *
     * @param list<string> $prefix
     * @return array<string, array{build?: mixed, image?: string, pull_policy?: string}>|int|null
     */
    private function overriddenServices(array $prefix, string $cwd, OutputInterface $output, ?string $service = null): array|int|null
    {
        if (count(array_keys($prefix, '-f', true)) < 2) {
            return null;
        }
        $arguments = [...$prefix, 'config', '--no-env-resolution', '--format', 'json'];
        if ($service !== null) {
            $arguments[] = $service;
        }
        $result = $this->runner->runQuietWithResult($arguments, $cwd);
        if ($result['exitCode'] !== 0) {
            $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $errors->writeln($result['errorOutput'] !== '' ? $result['errorOutput'] : 'Ship could not resolve the Compose override.', OutputInterface::OUTPUT_RAW);

            return $result['exitCode'] > 0 ? $result['exitCode'] : 1;
        }
        /** @var array{services: array<string, array{build?: mixed, image?: string, pull_policy?: string}>} $model */
        $model = json_decode($result['output'], true, flags: JSON_THROW_ON_ERROR);

        return $model['services'];
    }
}
