<?php

declare(strict_types=1);

namespace Ship\Console\Commands;

use Ship\Config\ShipConfig;
use Ship\Console\ShipStyle;
use Ship\Contracts\FrameworkAdapter;
use Ship\Contracts\ShipEnvironment;
use Ship\Docker\ComposeFileBuilder;
use Ship\Docker\EnvFile;
use Ship\Docker\MySqlUsernameGuard;
use Ship\Docker\NginxUpstreamMismatch;
use Ship\Docker\ProjectEnv;
use Ship\Docker\ProjectName;
use Ship\Docker\RequiredEnv;
use Ship\Extensions\ExtensionLoader;
use Ship\Frameworks\Frameworks;
use Ship\Node\PackageManager;
use Ship\Services\ServiceRegistry;
use Ship\Services\SqlServerService;
use Ship\Support\StubRevision;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `ship.json`'s equivalent of `nginx -t`: runs every check that needs no Docker and reports all
 * the problems it finds in one pass. `ship up`/`build`/`release` run subsets of the same checks
 * but stop at the first failure.
 */
#[AsCommand(name: 'check', description: 'Validate ship.json and both Compose models without Docker')]
final class CheckCommand extends Command
{
    /** @var list<string> */
    private array $problems = [];

    /** @var list<string> */
    private array $warnings = [];

    /**
     * $registry is the one Application already populated. Optional so the command can be
     * constructed directly (tests).
     */
    /**
     * @param list<FrameworkAdapter> $extensionFrameworkAdapters
     */
    public function __construct(
        private readonly string $projectRoot,
        private readonly ?ServiceRegistry $registry = null,
        private readonly array $extensionFrameworkAdapters = [],
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->problems = [];
        $this->warnings = [];
        $io = new ShipStyle($input, $output);
        $io->writeln('<fg=bright-cyan;options=bold>Ship configuration check</>');
        $io->newLine();

        try {
            $config = ShipConfig::fromFile($this->projectRoot . '/ship.json');
        } catch (\Throwable $e) {
            // Nothing else can be checked without a valid config.
            $this->problems[] = "ship.json: {$e->getMessage()}";

            return $this->showResults($io);
        }

        $registry = $this->registry ?? (new ExtensionLoader())->loadProject($this->projectRoot, $config)['registry'];

        // ComposeFileBuilder::build() throws on the first problem it hits, so its two known
        // failure causes are checked here first to report all of them. Both are
        // environment-independent, so one pass covers the dev and production builds.
        $this->checkServiceKeysAreRegistered($registry, $config);
        $this->checkProcessNames($config);

        // Skipped when the checks above found something: both builds would only re-report it.
        // That also skips checkRequiredProductionEnv(), which needs the generated compose file.
        $prodCompose = null;
        if ($this->problems === []) {
            $this->buildCompose($registry, $config, ShipEnvironment::Development, 'development');
            $prodCompose = $this->buildCompose($registry, $config, ShipEnvironment::Production, 'production');
        }

        if ($prodCompose !== null) {
            // A warning, not a problem: a release may be tried on a server before it's licensed.
            $this->warnings = SqlServerService::licenseWarnings($config, EnvFile::parse($this->projectRoot . '/.env.production'));

            $this->checkRequiredProductionEnv($prodCompose);
            $this->checkEnvFiles($registry, $config, $prodCompose);
        }

        // A warning, not a problem, as in `ship up`/`build`/`release`.
        $nginxWarning = NginxUpstreamMismatch::warning($this->projectRoot, $config);
        if ($nginxWarning !== null) {
            $this->warnings[] = strip_tags($nginxWarning);
        }

        $packageManagerProblem = PackageManager::inspect($this->projectRoot)->problem();
        if ($packageManagerProblem !== null) {
            $this->problems[] = $packageManagerProblem;
        }

        $phpProblem = Frameworks::phpVersionProblem($this->projectRoot, $config->phpVersion, $this->extensionFrameworkAdapters);
        if ($phpProblem !== null) {
            $this->problems[] = "{$phpProblem} Set \"php\" in ship.json (or re-run `php ship init`).";
        }

        $stubProblem = StubRevision::problem($this->projectRoot, $config->services['runtime'] ?? null);
        if ($stubProblem !== null) {
            $this->problems[] = $stubProblem;
        }

        $this->checkMySqlUsername($config, $this->projectRoot . '/.env', 'development');
        $this->checkMySqlUsername($config, $this->projectRoot . '/.env.production', 'production');

        return $this->showResults($io);
    }

    private function showResults(ShipStyle $io): int
    {
        $this->diagnostics($io, 'Problems', 'bright-red', $this->problems);
        $this->diagnostics($io, 'Warnings', 'bright-yellow', $this->warnings);

        $count = count($this->problems);
        if ($count === 0) {
            $io->passed('ship.json and the generated Compose files look sound.');

            return Command::SUCCESS;
        }

        $io->failed(sprintf('%d problem%s found.', $count, $count === 1 ? '' : 's'));

        return Command::FAILURE;
    }

    /** @param list<string> $messages */
    private function diagnostics(ShipStyle $io, string $title, string $color, array $messages): void
    {
        if ($messages === []) {
            return;
        }

        $io->writeln("<fg={$color};options=bold>{$title}</>");
        foreach ($messages as $message) {
            $io->writeln("  <fg={$color}>-</> " . OutputFormatter::escape($message));
        }
        $io->newLine();
    }

    /**
     * Every service key under "services" and "additionalServices" must be registered, or
     * ComposeFileBuilder throws a raw OutOfBoundsException. Checked against the registry directly
     * so every bad key is reported.
     */
    private function checkServiceKeysAreRegistered(ServiceRegistry $registry, ShipConfig $config): void
    {
        $keys = array_values($config->services);

        foreach ($config->additionalServices as $additional) {
            $keys[] = $additional['service'];
        }

        foreach (array_unique($keys) as $key) {
            if (!$registry->has($key)) {
                $this->problems[] = sprintf(
                    'ship.json: "%s" is not a registered service -- check ship.json\'s services/'
                        . 'additionalServices for a typo, or that the extension providing it is actually '
                        . 'listed in ship.json\'s extensions.',
                    $key,
                );
            }
        }
    }

    /**
     * The same name rule ComposeFileBuilder::addProcessServices() enforces, checked here so every
     * bad name is reported. A collision with a generated service depends on the rest of ship.json
     * and is left to the real build.
     */
    private function checkProcessNames(ShipConfig $config): void
    {
        foreach ($config->processes as $name => $command) {
            if (preg_match('/^[a-z][a-z0-9_-]*$/', $name) !== 1) {
                $this->problems[] = sprintf(
                    'ship.json processes: "%s" is not a valid name -- it becomes a compose '
                        . 'service name, so lowercase letters, digits, "-" and "_" only, starting with a '
                        . 'letter.',
                    $name,
                );
            }
        }
    }

    /**
     * The same build `ship up`/`build`/`release` run. A safety net for anything
     * ComposeFileBuilder or a service's composeFragment() might still throw.
     */
    private function buildCompose(
        ServiceRegistry $registry,
        ShipConfig $config,
        ShipEnvironment $environment,
        string $label,
    ): ?string {
        try {
            return (new ComposeFileBuilder($registry))->build(
                $config,
                $environment,
                projectName: ProjectName::resolve($config, $this->projectRoot),
                projectRoot: $this->projectRoot,
            );
        } catch (\Throwable $e) {
            $this->problems[] = "ship.json ({$label}): {$e->getMessage()}";

            return null;
        }
    }

    /**
     * Warnings, not problems, so a CI run without the project's env files still passes: the
     * settings the services use missing from .env.example or .env, a file giving a setting ship
     * fixes another value, and the framework's own production settings missing from
     * .env.production (the services' credentials are checkRequiredProductionEnv()'s problems).
     * `ship init` adds what's missing (see ProjectEnv).
     */
    private function checkEnvFiles(ServiceRegistry $registry, ShipConfig $config, string $prodCompose): void
    {
        $development = array_keys(ProjectEnv::development($config, $registry));

        foreach (['.env.example', '.env'] as $file) {
            $missing = ProjectEnv::missingFrom($this->projectRoot . '/' . $file, $development);
            if ($missing !== []) {
                $this->warnings[] = sprintf(
                    '%s doesn\'t set %s, which your services use. `php ship init` adds %s.',
                    $file,
                    implode(', ', $missing),
                    count($missing) === 1 ? 'it' : 'them',
                );
            }
        }

        $fixed = ProjectEnv::fixed($config, $registry);
        $productionFixed = ProjectEnv::fixed($config, $registry, ShipEnvironment::Production);
        foreach (['.env.example' => $fixed, '.env' => $fixed, '.env.production' => $productionFixed] as $file => $settings) {
            foreach (ProjectEnv::conflicts($this->projectRoot . '/' . $file, $settings) as $key => [$theirs, $ships]) {
                if (ProjectEnv::containsCredentials($key, $theirs) || ProjectEnv::containsCredentials($key, $ships)) {
                    $this->warnings[] = "{$file} sets {$key} to a different value from the generated Compose model.";
                } else {
                    $this->warnings[] = "{$file} sets {$key}={$theirs}, but ship's containers use {$key}={$ships}.";
                }
            }
        }

        $frameworkRequired = array_diff(
            ProjectEnv::productionRequired($config, $registry, $this->projectRoot, $this->extensionFrameworkAdapters),
            RequiredEnv::requiredIn($prodCompose),
        );
        $production = EnvFile::parse($this->projectRoot . '/.env.production');
        $unset = array_values(array_filter($frameworkRequired, static fn (string $key): bool => ($production[$key] ?? '') === ''));
        if ($unset !== []) {
            $this->warnings[] = sprintf(
                '.env.production doesn\'t set %s, which `php ship release` requires.',
                implode(', ', $unset),
            );
        }
    }

    /**
     * A missing `${VAR:?message}` value is still valid YAML, so this checks .env.production for
     * every required variable the way `docker compose` would (see RequiredEnv::missingFrom()).
     */
    private function checkRequiredProductionEnv(string $compose): void
    {
        $missing = RequiredEnv::missingFrom($compose, EnvFile::parse($this->projectRoot . '/.env.production'));

        if ($missing === []) {
            return;
        }

        $this->problems[] = sprintf(
            'ship.json (production): %s %s required in .env.production. Set %s before building or starting the stack.',
            implode(', ', $missing),
            count($missing) === 1 ? 'is' : 'are',
            count($missing) === 1 ? 'it' : 'them',
        );
    }

    private function checkMySqlUsername(ShipConfig $config, string $envPath, string $label): void
    {
        if (!is_file($envPath)) {
            return;
        }

        $problems = MySqlUsernameGuard::problems($config, EnvFile::parse($envPath));

        if ($problems === []) {
            return;
        }

        $this->problems[] = sprintf(
            'ship.json (%s): %s is set to "root". Choose a separate application user for MySQL or MariaDB.',
            $label,
            implode(', ', $problems),
        );
    }
}
