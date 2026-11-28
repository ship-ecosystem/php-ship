<?php

declare(strict_types=1);

namespace Ship\Console\Commands;

use Ship\Config\ShipConfig;
use Ship\Console\ShipStyle;
use Ship\Docker\ComposeCommand;
use Ship\Docker\ProjectName;
use Ship\Docker\StackHealth;
use Ship\Runtime\ProcessRunner;
use Ship\Support\ProjectLayout;
use Ship\Support\ShipVersion;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reports versions and the state and health of every container in the development stack, with a
 * recovery hint for anything that isn't running. Python Ship has the same command.
 *
 * It reads the compose file `ship up` last generated instead of regenerating it, so it never
 * changes what `ship exec` and friends run against (the hostUser marker, Mutagen's volume).
 */
#[AsCommand(name: 'doctor', description: 'Report versions and the state and health of every container')]
final class DoctorCommand extends Command
{
    public function __construct(
        private readonly string $projectRoot,
        private readonly ProcessRunner $runner,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new ShipStyle($input, $output);
        $io->title('Ship doctor');
        try {
            $config = ShipConfig::fromFile($this->projectRoot . '/ship.json');
        } catch (\JsonException | \RuntimeException $e) {
            $io->failed($e->getMessage());

            return Command::FAILURE;
        }
        $recordedVersionFile = $this->projectRoot . '/' . ProjectLayout::DOCKER_DIRECTORY . '/.ship-version';
        $recorded = is_file($recordedVersionFile) ? trim((string) file_get_contents($recordedVersionFile)) : '';
        $installed = ShipVersion::current() ?? 'unknown';

        $io->table(['Project', 'PHP', 'Node.js', 'Ship', 'Published stubs'], [[
            OutputFormatter::escape(ProjectName::resolve($config, $this->projectRoot)),
            OutputFormatter::escape($config->phpVersion),
            OutputFormatter::escape($config->nodeVersion),
            OutputFormatter::escape($installed),
            OutputFormatter::escape($recorded !== '' ? $recorded : 'unknown'),
        ]]);

        if ($recorded !== '' && $installed !== 'unknown' && $recorded !== $installed) {
            $io->writeln('<comment>' . OutputFormatter::escape("Ship {$recorded} published docker/ship/. Run `php ship init` to refresh it for version {$installed}.") . '</comment>');
        }

        $composePath = ComposeCommand::developmentPath($this->projectRoot);

        if (!is_file($composePath)) {
            $io->failed('To start the development stack, run `php ship up`.');

            return Command::FAILURE;
        }

        try {
            $compose = Yaml::parseFile($composePath);
        } catch (ParseException $e) {
            $io->failed($e->getMessage());

            return Command::FAILURE;
        }
        /** @var array<string, array<string, mixed>> $services */
        $services = is_array($compose) && is_array($compose['services'] ?? null) ? $compose['services'] : [];

        $result = $this->runner->runQuietWithResult(
            [...ComposeCommand::baseArgs($this->projectRoot), 'ps', '--all', '--format', 'json'],
            $this->projectRoot,
        );

        if ($result['exitCode'] !== 0) {
            $io->failed(sprintf(
                'Could not inspect Docker Compose. %s Check that Docker is running.',
                $result['errorOutput'] !== '' ? $result['errorOutput'] : 'no output.',
            ));

            return Command::FAILURE;
        }

        $report = StackHealth::diagnose($services, StackHealth::parseRecords($result['output']));

        $io->section('Development services');
        $io->table(['Service', 'State', 'Health', 'Image or build source'], array_map(static fn (array $service): array => [
            OutputFormatter::escape($service['name']),
            self::formatStatus($service['state']),
            self::formatStatus($service['health']),
            OutputFormatter::escape($service['image']),
        ], $report['services']));

        if ($report['problems'] !== []) {
            $io->section('Needs attention');
            $io->listing(array_map(OutputFormatter::escape(...), $report['problems']));
            $io->failed('Run `php ship logs SERVICE` for details, then `php ship up` to restart or rebuild.');

            return Command::FAILURE;
        }

        $io->passed('Every service is running.');

        return Command::SUCCESS;
    }

    private static function formatStatus(string $status): string
    {
        return match ($status) {
            '' => '—',
            'running', 'healthy' => "<fg=green>{$status}</>",
            'missing', 'exited', 'dead', 'unhealthy' => "<fg=red>{$status}</>",
            default => '<fg=yellow>' . OutputFormatter::escape($status) . '</>',
        };
    }
}
