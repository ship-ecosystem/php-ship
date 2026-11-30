<?php

declare(strict_types=1);

namespace Ship\Console\Commands;

use FilesystemIterator;
use Ship\Config\ShipConfig;
use Ship\Console\PromptCancelled;
use Ship\Console\Ui;
use Ship\Contracts\FrameworkAdapter;
use Ship\Contracts\RequiresPhpExtensions;
use Ship\Contracts\ShipEnvironment;
use Ship\Docker\ComposeFileBuilder;
use Ship\Docker\DockerignoreGuard;
use Ship\Docker\EnvFile;
use Ship\Docker\PhpExtensions;
use Ship\Docker\PortPublishing;
use Ship\Docker\ProjectEnv;
use Ship\Frameworks\Frameworks;
use Ship\Node\PackageManager;
use Ship\Node\PackageManagerVersions;
use Ship\Services\HttpRuntimeService;
use Ship\Services\OctaneSwooleService;
use Ship\Services\ServiceRegistry;
use Ship\Support\PhpSecurityFloor;
use Ship\Support\ProjectLayout;
use Ship\Support\ShipVersion;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** @phpstan-import-type Port from PortPublishing */
#[AsCommand(name: 'init', description: 'Select services and publish the launcher and Docker files')]
final class InitCommand extends Command
{
    /** The "None" choice of a service menu. */
    private const NONE = '__none__';

    private const PACKAGE_MANAGERS = ['npm' => 'npm', 'yarn' => 'Yarn', 'pnpm' => 'pnpm'];

    private readonly PackageManagerVersions $packageManagerVersions;

    /** @var \Closure(InputInterface, OutputInterface): Ui */
    private readonly \Closure $ui;

    /**
     * @param ?\Closure(InputInterface, OutputInterface): Ui $ui builds the interface (tests force
     *        Prompts' own, with its terminal faked)
     * @param list<FrameworkAdapter> $extensionFrameworkAdapters
     */
    public function __construct(
        private readonly string          $projectRoot,
        private readonly ServiceRegistry $registry,
        ?PackageManagerVersions $packageManagerVersions = null,
        ?\Closure $ui = null,
        private readonly array $extensionFrameworkAdapters = [],
    ) {
        parent::__construct();
        $this->packageManagerVersions = $packageManagerVersions ?? new PackageManagerVersions();
        $this->ui = $ui ?? static fn (InputInterface $input, OutputInterface $output): Ui => new Ui($input, $output);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Everything `ship init` doesn't ask about (host user, deploy commands, ...) comes
        // from the existing ship.json. One it can't read would be replaced by a new file without
        // them, so it stops instead and leaves the file as it is.
        $path = $this->projectRoot . '/ship.json';
        if (is_file($path) && ShipConfig::tryFromFile($path) === null) {
            json_decode((string) file_get_contents($path));
            $output->writeln(sprintf(
                '<error>ship: ship.json can\'t be read (%s), so `php ship init` stops rather than replace it and lose its settings. Fix it, or move it away to start over.</error>',
                json_last_error() === JSON_ERROR_NONE ? 'it isn\'t a JSON object' : json_last_error_msg(),
            ));

            return Command::FAILURE;
        }

        $dockerDirectory = $this->projectRoot . '/' . ProjectLayout::DOCKER_DIRECTORY;
        if (is_link($dockerDirectory)
            || (file_exists($dockerDirectory) && !is_dir($dockerDirectory))
            || (is_dir($dockerDirectory) && !ProjectLayout::isPublishedDirectory($dockerDirectory)
                && (new FilesystemIterator($dockerDirectory))->valid())) {
            $output->writeln('<error>ship: docker/ship is already in use. Move the existing path aside before initializing Ship.</error>');

            return Command::FAILURE;
        }

        $ui = ($this->ui)($input, $output);
        // The questions get a clean screen; the terminal's earlier content comes back with the
        // summary below it (see Ui::enterFullScreen()).
        $ui->enterFullScreen();
        $ui->intro('Ship setup');

        $existing = $this->readExistingConfig();

        if ($existing !== null) {
            $ui->note('This project already has a ship.json: every question defaults to its current setting, so pressing Enter keeps it.');
        }

        // One checklist of the kinds of service the project needs, then a choice for each one
        // ticked. Keep registered selections available when rerunning setup.
        $hidden = Frameworks::hiddenServiceOptions($this->projectRoot, $this->extensionFrameworkAdapters);
        $offered = [];
        foreach ($this->groups() as $group => [$label]) {
            $current = $existing->services[$group] ?? null;
            $options = array_filter(
                $this->registry->inGroup($group),
                static fn ($service): bool => $service->key() === $current || !isset($hidden[$service->key()]),
            );

            if ($options !== []) {
                $offered[$group] = array_combine(
                    array_map(static fn ($s) => $s->key(), $options),
                    array_map(static fn ($s) => $s->label(), $options),
                );
            }
        }
        $instanceChoices = [];
        foreach ($this->registry->all() as $service) {
            if (!isset($hidden[$service->key()]) && ServiceRegistry::supportsNamedInstances($service)) {
                $instanceChoices[$service->group()][$service->key()] = $service->label();
            }
        }
        $existingInstances = $existing->additionalServices ?? [];
        $kindChoices = [];
        foreach (array_keys($offered) as $group) {
            $kindChoices[$group] = $this->groups()[$group][0];
        }

        $minimumPhp = Frameworks::minimumPhp($this->projectRoot, $this->extensionFrameworkAdapters);
        $defaultPhp = $existing->phpVersion ?? ShipConfig::DEFAULT_PHP_VERSION;
        if ($minimumPhp !== null && version_compare($defaultPhp, $minimumPhp['version'], '<')) {
            $defaultPhp = $minimumPhp['version'];
        }
        $packageManager = PackageManager::inspect($this->projectRoot);
        $localNetworks = self::localNetworks();

        // Every question is a step of one form, so Ctrl+U goes back to the previous one, which
        // then starts at the answer given before. Steps for kinds that weren't ticked are skipped,
        // going forward and back. Nothing is written until the last answer.
        // A step that asks nothing would send Ctrl+U straight back to where it came from, so steps
        // that might not ask (no services at all, Silo not chosen) are conditional: Prompts skips
        // them both ways.
        $form = $ui->form()
            // A release needs it, and it names the containers, images and data volumes on the
            // server, so it's asked first and kept once set.
            ->add(
                fn (array $answers, mixed $previous): string => $ui->text(
                    'Project name',
                    default: is_string($previous) ? $previous : ($existing->name ?? self::nameFromDirectory($this->projectRoot)),
                    hint: 'Names its containers, images and volumes; keep it once deployed',
                    validate: static fn (string $answer): ?string => preg_match(ShipConfig::NAME_PATTERN, trim($answer)) === 1
                        ? null
                        : 'Lowercase letters and digits, words joined by "-" or "_", starting with a letter.',
                ),
                name: 'name',
            )
            ->addIf(
                $kindChoices !== [],
                static fn (array $answers, mixed $previous): array => $ui->multiselect(
                    'Which services does this project need?',
                    $kindChoices,
                    is_array($previous) ? array_values(array_map(strval(...), $previous)) : array_values(array_filter(
                        array_keys($offered),
                        static fn (string $group): bool => isset($offered[$group][$existing->services[$group] ?? '']),
                    )),
                    'Space ticks, Enter continues',
                ),
                name: 'kinds',
            );

        foreach ($offered as $group => $choices) {
            [$label, $hint] = $this->groups()[$group];
            $form->addIf(
                static fn (array $answers): bool => in_array($group, $answers['kinds'] ?? [], true),
                static function (array $answers, mixed $previous) use ($ui, $label, $hint, $choices, $existing, $group): string {
                    // "None" last, so a kind ticked by mistake (a runtime when php-fpm
                    // will do) can still be left out; the menu starts on a real service.
                    $choices += [self::NONE => $group === 'runtime' ? 'None (PHP-FPM behind nginx)' : 'None'];
                    $current = is_string($previous) ? $previous : ($existing->services[$group] ?? null);

                    return $ui->select($label, $choices, $current !== null && isset($choices[$current]) ? $current : null, $hint);
                },
                name: "service:{$group}",
            );
        }

        $form = $form
            ->addIf(
                $instanceChoices !== [] || $existingInstances !== [],
                // Going back to it keeps the instances added before (it then asks to add another).
                fn (array $answers, mixed $previous): array => $this->promptForAdditionalInstances(
                    $ui,
                    $instanceChoices,
                    is_array($previous) ? ShipConfig::filterAdditionalServices($previous) : $existingInstances,
                    hasPrimaryServices: self::selectedServices($answers) !== [],
                ),
                name: 'additionalServices',
            )
            ->addIf(
                static fn (array $answers): bool => $kindChoices !== [] && self::selectedServices($answers) === [] && ($answers['additionalServices'] ?? []) === [],
                static function () use ($ui, $form): void {
                    if ($ui->select('Set up this project with just the app?', [
                        'app-only' => 'Use only the app',
                        'choose-services' => 'Choose services',
                    ]) === 'choose-services') {
                        $form->rewindTo('kinds');
                    }
                },
                name: 'confirmAppOnly',
            )
            ->addIf(
                static fn (array $answers): bool => self::usesSilo(self::selectedServices($answers), is_array($answers['additionalServices'] ?? null) ? $answers['additionalServices'] : []),
                fn (array $answers, mixed $previous): string => $this->promptForSiloImage(
                    $ui,
                    is_string($previous) ? $previous : ($existing->siloImage ?? ShipConfig::SILO_IMAGE_STANDARD),
                ),
                name: 'siloImage',
            )
            ->add(
                fn (array $answers, mixed $previous): array => $this->promptForProcesses(
                    $ui,
                    self::selectedServices($answers),
                    is_array($previous) ? $previous : [
                        'commands' => $existing->processes ?? [],
                        'http' => $existing->processHttp ?? [],
                        'healthchecks' => $existing->processHealthchecks ?? [],
                    ],
                ),
                name: 'processes',
            )
            ->add(
                fn (array $answers, mixed $previous): array => $this->promptForServiceNames($ui, $answers, $previous, $existing),
                name: 'serviceNames',
            )
            // After the services, since some of them add their own (MongoDB's mongodb, say).
            ->add(
                fn (array $answers, mixed $previous): array => $this->promptForPhpExtensions(
                    $ui,
                    self::selectedServices($answers),
                    ShipConfig::filterAdditionalServices($answers['additionalServices'] ?? ($existing->additionalServices ?? [])),
                    is_array($previous) ? array_values(array_map(strval(...), $previous)) : ($existing->phpExtensions ?? []),
                ),
                name: 'phpExtensions',
            )
            // Networks a reverse proxy (Caddy, Traefik, nginx-proxy) shares with the app, which a
            // release needs to exist on the server. Comma-separated; empty for none.
            ->add(
                fn (array $answers, mixed $previous): array => self::networkList($ui->text(
                    'External networks (optional)',
                    default: implode(', ', is_array($previous) ? $previous : ($existing->externalNetworks ?? [])),
                    placeholder: 'proxy',
                    hint: 'Comma-separated, e.g. a reverse proxy\'s'
                        . ($localNetworks !== [] ? '; on this machine: ' . implode(', ', $localNetworks) : ''),
                    validate: static function (string $answer): ?string {
                        foreach (self::networkList($answer) as $name) {
                            if (preg_match(ShipConfig::NETWORK_NAME_PATTERN, $name) !== 1) {
                                return "\"{$name}\" isn't a Docker network name: letters, digits, \"_\", \".\" and \"-\", starting with a letter or digit.";
                            }
                        }

                        return null;
                    },
                    required: false,
                )),
                name: 'externalNetworks',
            )
            // Rejects an end-of-life branch or a pinned patch release with known
            // vulnerabilities, or one older than the project's framework needs (Tempest 3: 8.5),
            // here rather than at the end of the first build.
            ->add(
                fn (array $answers, mixed $previous): string => $ui->text(
                    'PHP version',
                    default: is_string($previous) ? $previous : $defaultPhp,
                    hint: $minimumPhp !== null
                        ? "{$minimumPhp['framework']} needs {$minimumPhp['version']} or newer"
                        : 'A supported branch, such as 8.5 or 8.6, or an exact release',
                    validate: fn (string $answer): ?string => (preg_match(ShipConfig::PHP_VERSION_PATTERN, trim($answer)) === 1 ? null : 'Use a PHP version such as 8.5 or 8.5.13.')
                        ?? PhpSecurityFloor::problemWith(trim($answer))
                        ?? OctaneSwooleService::phpVersionProblem(trim($answer), self::selectedServices($answers)['runtime'] ?? null)
                        ?? Frameworks::phpVersionProblem($this->projectRoot, $answer, $this->extensionFrameworkAdapters),
                ),
                name: 'php',
            )
            ->add(
                static fn (array $answers, mixed $previous): string => $ui->text(
                    'Node.js version',
                    default: is_string($previous) ? $previous : ($existing->nodeVersion ?? '24'),
                    hint: 'A major version, such as 24, or an exact release',
                    validate: static fn (string $answer): ?string => preg_match('/^\d+(\.\d+){0,2}$/', trim($answer)) === 1
                        ? null
                        : 'Use a Node.js version such as 24 or 24.11.',
                ),
                name: 'node',
            )
            ->addIf(
                $packageManager->hasPackageJson,
                fn (array $answers, mixed $previous): string => $this->askPackageManager($ui, $packageManager, is_string($previous) ? $previous : null),
                name: 'packageManager',
            )
            ->addIf(
                $input->isInteractive() || $existing === null,
                fn (array $answers, mixed $previous): array => $this->promptForPorts($ui, self::configFromAnswers($answers, $existing), $existing, ShipEnvironment::Development, $previous),
                name: 'developmentPorts',
            )
            ->addIf(
                static fn (array $answers): bool => ($answers['developmentPorts'] ?? []) !== [],
                fn (array $answers, mixed $previous): array => $this->promptForHostPorts($ui, self::configFromAnswers($answers, $existing), ShipEnvironment::Development, $answers['developmentPorts'], $previous),
                name: 'developmentHostPorts',
            )
            ->addIf(
                $input->isInteractive() || $existing === null,
                fn (array $answers, mixed $previous): array => $this->promptForPorts($ui, self::configFromAnswers($answers, $existing), $existing, ShipEnvironment::Production, $previous),
                name: 'productionPorts',
            )
            ->addIf(
                static fn (array $answers): bool => ($answers['productionPorts'] ?? []) !== [],
                fn (array $answers, mixed $previous): array => $this->promptForHostPorts($ui, self::configFromAnswers($answers, $existing), ShipEnvironment::Production, $answers['productionPorts'], $previous),
                name: 'productionHostPorts',
            );

        // The terminal's own screen comes back however the questions end, before an error is
        // printed (which would otherwise vanish with the alternate screen).
        try {
            $answers = $form->submit();
        } catch (PromptCancelled) {
            $answers = null;
        } finally {
            $ui->leaveFullScreen();
        }

        if ($answers === null) {
            $output->writeln('Ship setup cancelled. No files were written.');

            return Command::SUCCESS;
        }

        if ($ui->rich) {
            $ui->intro('Ship setup');
        }

        $config = self::configFromAnswers($answers, $existing);
        /** @var array<string, array<string, string>> $hostPorts */
        $hostPorts = ['development' => $answers['developmentHostPorts'] ?? [], 'production' => $answers['productionHostPorts'] ?? []];
        $selected = $config->services;
        $additionalServices = $config->additionalServices;
        $summary = [];
        foreach ($selected as $group => $key) {
            $summary[] = [$this->groups()[$group][0], $offered[$group][$key]];
        }
        $chosenPackageManager = is_string($answers['packageManager'] ?? null) ? $answers['packageManager'] : null;

        if ($chosenPackageManager !== null) {
            $this->recordPackageManager($ui, $packageManager, $chosenPackageManager, $config->nodeVersion);
        }

        [$legacyBackedUp, $launcherCreated] = $ui->working('Writing Ship configuration and Docker files', function () use ($config, $selected, $additionalServices): array {
            $config->toFile($this->projectRoot . '/ship.json');
            $this->publishStubs($selected, $additionalServices, $config->serviceNames['app'] ?? 'app');

            return [$this->backupLegacyDockerDirectory(), $this->publishLauncher()];
        });

        if ($legacyBackedUp) {
            $ui->info('Moved the previous Docker files to docker/ship-legacy/. Copy any customizations you need into docker/ship/ and update old paths in your Compose override.');
        }
        $launcherAvailable = $launcherCreated || $this->hasProjectLauncher();
        if (!$launcherAvailable) {
            $ui->warning('Ship could not create the project launcher. Use `composer exec ship -- <command>` to run Ship.');
        }

        foreach ($additionalServices as $instance) {
            $label = $this->groups()[$instance['group']][0] ?? $instance['group'];
            $summary[] = ["{$label} \"{$instance['name']}\"", $this->serviceLabel($instance['group'], $instance['service'])];
        }
        $ui->table(['Service', 'Choice'], [
            ...($summary === [] ? [['Services', 'None']] : $summary),
            ...($config->processes === [] ? [] : [['Processes', implode(', ', array_keys($config->processes))]]),
            ...($config->externalNetworks === [] ? [] : [['External networks', implode(', ', $config->externalNetworks)]]),
            ...($config->serviceNames === [] ? [] : [['Compose service names', self::formatServiceNames($config->serviceNames)]]),
            // What the image installs beyond its own: the packages' declared needs and ship.json's.
            ...(($extensions = array_values(array_unique([...PhpExtensions::missingFromComposer($this->projectRoot, withDev: false), ...$this->serviceExtensions($selected, $additionalServices), ...$config->phpExtensions]))) === []
                ? []
                : [['PHP extensions', implode(', ', $extensions)]]),
            ['PHP', $config->phpVersion],
            ['Node.js', $config->nodeVersion . ($chosenPackageManager !== null ? ', ' . self::PACKAGE_MANAGERS[$chosenPackageManager] : '')],
        ]);

        $this->showPublishedPorts($ui, $config, $hostPorts);
        $this->updateEnvFiles($ui, $config, $hostPorts['development'], $hostPorts['production']);
        $this->warnAboutViteDevServerConfigIfNeeded($ui, $config);
        $runtime = isset($selected['runtime']) && $this->registry->has($selected['runtime'])
            ? $this->registry->get($selected['runtime'])
            : null;
        $needsSetupBeforeUp = $runtime instanceof HttpRuntimeService;
        if ($runtime instanceof HttpRuntimeService) {
            $ui->info($runtime->setupHint());
        }
        foreach (Frameworks::serviceSetup($this->projectRoot, $selected, $this->extensionFrameworkAdapters) as $setup) {
            if (isset($setup['warning'])) {
                $ui->warning($setup['warning']);
            }
            foreach ($setup['steps'] as $step) {
                is_string($step) ? $ui->info($step) : $ui->code(implode("\n", $step));
            }
            $needsSetupBeforeUp = $needsSetupBeforeUp || $setup['beforeUp'];
        }
        if ($launcherCreated) {
            $ui->info('Created ship. Run commands with `php ship <command>`.');
        }

        $up = $launcherAvailable ? 'php ship up' : 'composer exec ship -- up';
        $ui->outro($needsSetupBeforeUp
            ? "Wrote ship.json and docker/ship/. Run `{$up}` after completing the setup above."
            : "Wrote ship.json and docker/ship/. Run `{$up}` to build and start it.");

        return Command::SUCCESS;
    }

    /** @param array<mixed> $answers */
    private static function configFromAnswers(array $answers, ?ShipConfig $existing): ShipConfig
    {
        /** @var array{commands: array<string, string>, http: array<string, array{port: int, role: string, health: ?string, urlSetting: ?string}>, healthchecks: array<string, string>} $processes */
        $processes = $answers['processes'];
        /** @var list<string> $networks */
        $networks = $answers['externalNetworks'];
        /** @var array<string, string> $serviceNames */
        $serviceNames = $answers['serviceNames'];
        /** @var list<string> $phpExtensions */
        $phpExtensions = $answers['phpExtensions'] ?? $existing->phpExtensions ?? [];
        /** @var ?array{development: list<string>, production: list<string>} $publishing */
        $publishing = isset($answers['developmentPorts'], $answers['productionPorts'])
            ? ['development' => $answers['developmentPorts'], 'production' => $answers['productionPorts']]
            : $existing?->portPublishing;

        return new ShipConfig(
            phpVersion: trim((string) $answers['php']),
            services: self::selectedServices($answers),
            extensions: $existing->extensions ?? [],
            nodeVersion: trim((string) $answers['node']),
            additionalServices: ShipConfig::filterAdditionalServices($answers['additionalServices'] ?? $existing?->additionalServices),
            serviceNames: $serviceNames,
            externalNetwork: $networks[0] ?? null,
            externalNetworks: $networks,
            phpExtensions: $phpExtensions,
            publishPorts: $existing->publishPorts ?? false,
            deployCommands: $existing->deployCommands ?? [],
            processes: $processes['commands'],
            hostUser: $existing->hostUser ?? false,
            name: trim((string) $answers['name']),
            siloImage: is_string($answers['siloImage'] ?? null) ? $answers['siloImage'] : ($existing->siloImage ?? ShipConfig::SILO_IMAGE_STANDARD),
            processHttp: $processes['http'],
            processHealthchecks: $processes['healthchecks'],
            portPublishing: $publishing,
        );
    }

    /** @return list<string> */
    private function promptForPorts(Ui $ui, ShipConfig $config, ?ShipConfig $existing, ShipEnvironment $environment, mixed $previous): array
    {
        $builder = new ComposeFileBuilder($this->registry);
        $available = $builder->availablePorts($config, $environment);
        if ($available === []) {
            return [];
        }

        $site = array_filter($available, static fn (array $port): bool => $port['variable'] === 'APP_PORT');
        $options = [];
        foreach ($site + $available as $id => $port) {
            $options[$id] = self::portLabel($port, $config) . ' · ' . $port['target'] . '/' . strtoupper($port['protocol']);
        }
        $defaults = is_array($previous) ? array_filter($previous, is_string(...))
            : $this->initialPortSelection($builder, $config, $existing, $environment, array_keys($site));

        $hint = $environment->isDevelopment()
            ? 'Space selects. Enter configures host ports on localhost.'
            : 'Published ports may be public. Untick App HTTP for a shared-network proxy.';
        if (!$ui->rich) {
            $ui->info($hint);
        }

        return $ui->multiselect(
            $environment->isDevelopment() ? 'Publish ports in development' : 'Publish ports in production',
            $options,
            array_values(array_intersect($defaults, array_keys($options))),
            $hint,
        );
    }

    /**
     * @param list<string> $selected
     * @return array<string, string>
     */
    private function promptForHostPorts(Ui $ui, ShipConfig $config, ShipEnvironment $environment, array $selected, mixed $previous): array
    {
        $available = (new ComposeFileBuilder($this->registry))->availablePorts($config, $environment);
        $settings = $this->portSettings($environment);
        $preferences = $addresses = [];
        foreach (array_intersect_key(array_fill_keys($selected, true), $available) as $id => $_) {
            $port = $available[$id];
            $value = $settings[$port['variable']] ?? '';
            if (is_array($previous) && is_string($previous[$port['variable']] ?? null)) {
                $value = $previous[$port['variable']];
            }
            [$address, $number] = PortPublishing::splitHost($value);
            $configured = PortPublishing::number($number);
            $preferences[$id] = [
                'port' => $configured ?? PortPublishing::number($port['host']) ?? (int) $port['target'],
                'protocol' => $port['protocol'],
                'configured' => $configured !== null,
            ];
            $addresses[$id] = $environment->isDevelopment() ? '' : $address;
        }

        $hostPorts = $claimed = [];
        $count = count($preferences);
        $index = 0;
        foreach ($preferences as $id => $preference) {
            $port = $available[$id];
            $protocol = $port['protocol'];
            $default = PortPublishing::suggest($preferences, $claimed)[$id];
            $step = ++$index;
            $hint = "{$step} of {$count} · Container {$port['target']}/" . strtoupper($protocol);
            if ($default !== $preference['port']) {
                $hint .= " · {$preference['port']} is already assigned";
            }
            $label = ucfirst($environment->value) . ' host port for ' . self::portLabel($port, $config);
            $answer = $ui->text($label, default: (string) $default, hint: $hint, validate: static function (string $value) use ($claimed, $protocol): ?string {
                $number = PortPublishing::number(trim($value));
                if ($number === null) {
                    return 'Enter a port number from 1 to 65535.';
                }

                return isset($claimed[$protocol][$number]) ? "Port {$number} is already assigned to {$claimed[$protocol][$number]}." : null;
            });

            $number = (int) trim($answer);
            $claimed[$protocol][$number] = $port['service'];
            $hostPorts[$port['variable']] = $addresses[$id] . $number;
            unset($preferences[$id]);
        }

        return $hostPorts;
    }

    /** @return array<string, string> */
    private function portSettings(ShipEnvironment $environment): array
    {
        $path = $this->projectRoot . ($environment->isDevelopment() ? '/.env' : '/.env.production');

        return EnvFile::parse($environment->isDevelopment() && !is_file($path) ? $this->projectRoot . '/.env.example' : $path);
    }

    /** @param Port $port */
    private static function portLabel(array $port, ShipConfig $config): string
    {
        $role = match ($port['variable']) {
            'APP_PORT' => 'App HTTP',
            'APP_HTTPS_PORT' => 'App HTTPS',
            'VITE_PORT' => 'Vite',
            default => null,
        };

        if ($role === null) {
            $name = array_search($port['service'], $config->serviceNames, true);
            $name = is_string($name) ? $name : $port['service'];
            $key = in_array($name, $config->services, true) ? $name : null;
            foreach ($config->additionalServices as $instance) {
                if ($name === $instance['service'] . '-' . $instance['name']) {
                    $key = $instance['service'];
                    break;
                }
            }

            $role = match ([$key, $port['target']]) {
                ['garage', '3900'] => 'Garage S3 API',
                ['garage', '3903'] => 'Garage admin UI and API',
                ['seaweedfs', '8333'] => 'SeaweedFS S3 API',
                ['seaweedfs', '8888'] => 'SeaweedFS filer UI',
                ['meilisearch', '7700'] => 'Meilisearch API and search preview',
                default => null,
            };
        }

        return $role === null ? $port['service'] : "{$role} ({$port['service']})";
    }

    /** @param array<string, array<string, string>> $hostPorts */
    private function showPublishedPorts(Ui $ui, ShipConfig $config, array $hostPorts): void
    {
        if ($config->portPublishing === null) {
            return;
        }

        $builder = new ComposeFileBuilder($this->registry);
        $rows = [];
        foreach (ShipEnvironment::cases() as $environment) {
            $available = $builder->availablePorts($config, $environment);
            $settings = $hostPorts[$environment->value] + $this->portSettings($environment);
            $published = array_intersect_key(array_fill_keys($config->portPublishing[$environment->value], true), $available);
            if ($published === []) {
                $rows[] = [ucfirst($environment->value), 'None', '', ''];
            }
            foreach ($published as $id => $_) {
                $port = $available[$id];
                [$address, $number] = PortPublishing::splitHost($settings[$port['variable']] ?? $port['host']);
                $host = PortPublishing::number($number) === null ? 'auto' : $address . $number;
                $target = PortPublishing::number($settings[$port['targetVariable'] ?? ''] ?? '') ?? $port['target'];
                $binding = $environment->isDevelopment() ? '127.0.0.1:' . $host : $host;
                $rows[] = [ucfirst($environment->value), self::portLabel($port, $config), $binding, $target . '/' . strtoupper($port['protocol'])];
            }
        }
        $ui->table(['Environment', 'Service', 'Host binding', 'Container port'], $rows);
    }

    /**
     * @param list<string> $site
     * @return list<string>
     */
    private function initialPortSelection(ComposeFileBuilder $builder, ShipConfig $config, ?ShipConfig $existing, ShipEnvironment $environment, array $site): array
    {
        if ($existing === null) {
            return $site;
        }

        try {
            $oldPorts = $builder->availablePorts($existing, $environment);
        } catch (\InvalidArgumentException | \OutOfBoundsException) {
            // Existing services may be invalid or unavailable while init is repairing them.
            $oldPorts = [];
        }

        if ($existing->portPublishing !== null) {
            $selected = $existing->portPublishing[$environment->value];
        } elseif ($environment->isDevelopment() || $existing->publishPorts) {
            if ($oldPorts === []) {
                return $environment->isDevelopment() ? $site : [];
            }
            $selected = array_keys(array_filter($oldPorts, static fn (array $port): bool => $port['legacy']));
        } else {
            $selected = [];
        }

        // Preserve a checked port if the user renamed its service earlier in the form.
        $oldNames = array_flip($existing->serviceNames);

        return array_values(array_unique(array_map(static function (string $id) use ($config, $oldNames, $oldPorts, $site): string {
            if (isset($site[0]) && ($oldPorts[$id]['variable'] ?? null) === 'APP_PORT') {
                return $site[0];
            }
            [$service, $port] = explode(':', $id, 2);
            $original = $oldNames[$service] ?? $service;

            return ($config->serviceNames[$original] ?? $original) . ':' . $port;
        }, $selected)));
    }

    /**
     * A name for a new project, from its directory ("Client.App 2" gives "client-app-2"), in the
     * form ship.schema.json requires.
     */
    private static function nameFromDirectory(string $projectRoot): string
    {
        $name = strtolower(basename(rtrim($projectRoot, '/\\')));
        $name = trim((string) preg_replace('/[^a-z0-9]+/', '-', $name), '-');
        $name = (string) preg_replace('/^[^a-z]+/', '', $name);

        return $name === '' ? 'app' : $name;
    }

    /**
     * @param array<mixed> $answers
     * @return array<string, string>
     */
    private function promptForServiceNames(Ui $ui, array $answers, mixed $previous, ?ShipConfig $existing): array
    {
        $selected = self::selectedServices($answers);
        $hasNginx = !isset($selected['runtime']);
        $defaults = $hasNginx ? ['app', 'webserver'] : ['app'];
        $productionDefaults = $defaults;
        $additional = ShipConfig::filterAdditionalServices($answers['additionalServices'] ?? ($existing->additionalServices ?? []));
        $instances = [...array_map(static fn (string $key): array => ['service' => $key, 'name' => null], array_values($selected)), ...$additional];
        foreach ($instances as $instance) {
            if (!$this->registry->has($instance['service'])) {
                continue;
            }
            $service = $this->registry->get($instance['service']);
            $production = array_keys($service->composeFragment(ShipEnvironment::Production, $instance['name']));
            array_push($productionDefaults, ...$production);
            array_push($defaults, ...array_keys($service->composeFragment(ShipEnvironment::Development, $instance['name'])), ...$production);
        }
        $defaults = array_values(array_unique($defaults));
        // The Compose builder also checks its base keys and selected provider identifiers.
        $reserved = array_unique([...$defaults, 'webserver', ...array_values($selected)]);
        $names = is_array($previous) ? $previous : ($existing->serviceNames ?? []);
        $processes = array_keys($answers['processes']['commands'] ?? []);
        $example = trim((string) $answers['name']) . '-app';
        $ui->note('Docker Compose uses the app service name as a hostname. Keep the default "app" if you are unsure. '
            . "Use a unique name such as \"{$example}\" when sharing a Docker network with other projects.");

        // With no optional Compose services, only ask about the app. Keep any existing Nginx name.
        $editable = array_diff($defaults, $hasNginx && count($defaults) === 2 ? ['webserver'] : []);
        foreach ($editable as $key) {
            $current = is_string($names[$key] ?? null) ? $names[$key] : $key;
            $taken = array_map(static fn (string $other): string => $names[$other] ?? $other, array_diff($reserved, [$key]));
            if (in_array($key, $productionDefaults, true)) {
                array_push($taken, ...$processes);
            }
            $label = match ($key) {
                'app' => 'App service name',
                'webserver' => 'Nginx service name',
                default => "Compose service name for {$key}",
            };
            $validate = static function (string $answer) use ($key, $current, $taken): ?string {
                $name = trim($answer);
                $pattern = $name === $current ? '/^[a-z][a-z0-9_-]*$/D' : ShipConfig::NAME_PATTERN;

                return match (true) {
                    $name !== $key && preg_match($pattern, $name) !== 1 => 'Use lowercase letters and digits, with words separated by a hyphen or underscore.',
                    in_array($name, $taken, true) => "The name \"{$name}\" is already used by a service or process in this project.",
                    default => null,
                };
            };
            $name = trim($ui->text($label, default: $current, validate: $validate, required: false));
            $name = $name === '' ? $current : $name;
            if (($problem = $validate($name)) !== null) {
                throw new \InvalidArgumentException($problem);
            }
            if ($name === $key) {
                unset($names[$key]);
            } else {
                $names[$key] = $name;
            }
        }

        return $names;
    }

    /** @param array<string, string> $names */
    private static function formatServiceNames(array $names): string
    {
        return implode(', ', array_map(static fn (string $key, string $name): string => "{$key}={$name}", array_keys($names), $names));
    }

    /**
     * The PHP extensions the image gets beyond its own (ship.json's phpExtensions). A note says
     * what's added anyway, and why: what the project's packages declare (see PhpExtensions) and
     * what the chosen services need; one of those listed before is left out of the answer's
     * default, since listing it is no longer needed. The answer is the rest, comma-separated.
     *
     * @param array<string, string> $selected
     * @param list<array{group: string, service: string, name: string}> $additional
     * @param list<string> $current what ship.json lists, or the answer given before going back
     * @return list<string>
     */
    private function promptForPhpExtensions(Ui $ui, array $selected, array $additional, array $current): array
    {
        $automatic = [];
        foreach (PhpExtensions::declaredBy($this->projectRoot) as $extension => $packages) {
            $automatic[$extension] = count($packages) > 2
                ? "{$packages[0]}, {$packages[1]} and " . (count($packages) - 2) . ' more'
                : implode(', ', $packages);
        }
        foreach ([...array_values($selected), ...array_column($additional, 'service')] as $key) {
            $service = $this->registry->has($key) ? $this->registry->get($key) : null;
            if ($service instanceof RequiresPhpExtensions) {
                foreach ($service->requiredPhpExtensions() as $extension) {
                    $automatic[$extension] ??= "the {$service->label()} service";
                }
            }
        }
        ksort($automatic);

        $redundant = array_values(array_filter($current, static fn (string $extension): bool => isset($automatic[$extension]) || PhpExtensions::isInImage($extension)));
        $current = array_values(array_diff($current, $redundant));

        $lines = ['Every image has PHP\'s usual extensions, plus intl, pcntl, pdo_mysql, pdo_pgsql, redis, sockets and zip.'];
        if ($automatic !== []) {
            $lines[] = 'Added for this project: ' . implode(', ', array_map(
                static fn (string $extension, string $why): string => "{$extension} ({$why})",
                array_keys($automatic),
                $automatic,
            )) . '.';
        }
        if ($redundant !== []) {
            $lines[] = 'No longer needed in your list, since the image has them anyway: ' . implode(', ', $redundant) . '.';
        }
        $ui->note(implode("\n", $lines));

        return array_map(strtolower(...), self::networkList($ui->text(
            'Other PHP extensions (optional)',
            default: implode(', ', $current),
            placeholder: 'gd',
            hint: 'Comma-separated, ones your code needs that no package declares',
            validate: static function (string $answer) use ($automatic): ?string {
                foreach (self::networkList(strtolower($answer)) as $extension) {
                    $problem = match (true) {
                        preg_match('/^[a-z][a-z0-9_]*(?:-[0-9][0-9a-z.]*)?$/', $extension) !== 1 => "\"{$extension}\" isn't an extension name, such as gd or imagick.",
                        PhpExtensions::isInImage($extension) => "{$extension} is in every image already.",
                        isset($automatic[$extension]) => "{$extension} is added already ({$automatic[$extension]}).",
                        default => null,
                    };

                    if ($problem !== null) {
                        return $problem;
                    }
                }

                return null;
            },
            required: false,
        )));
    }

    /**
     * The extensions the chosen services add (see RequiresPhpExtensions).
     *
     * @param array<string, string> $selected
     * @param list<array{group: string, service: string, name: string}> $additional
     * @return list<string>
     */
    private function serviceExtensions(array $selected, array $additional): array
    {
        $extensions = [];
        foreach ([...array_values($selected), ...array_column($additional, 'service')] as $key) {
            $service = $this->registry->has($key) ? $this->registry->get($key) : null;
            if ($service instanceof RequiresPhpExtensions) {
                $extensions = [...$extensions, ...$service->requiredPhpExtensions()];
            }
        }

        return $extensions;
    }

    /**
     * The names in a comma-separated answer, in order, without duplicates.
     *
     * @return list<string>
     */
    private static function networkList(string $answer): array
    {
        return array_values(array_unique(array_filter(array_map(trim(...), explode(',', $answer)), static fn (string $name): bool => $name !== '')));
    }

    /**
     * The Docker networks on this machine, as a hint: Docker's own (bridge, host, none) left out.
     * Empty when Docker doesn't answer within a few seconds.
     *
     * @return list<string>
     */
    private static function localNetworks(): array
    {
        try {
            $process = new Process(['docker', 'network', 'ls', '--format', '{{.Name}}'], timeout: 5);
            $process->run();
        } catch (\Throwable) {
            return [];
        }

        if (!$process->isSuccessful()) {
            return [];
        }

        $names = array_filter(array_map(trim(...), explode("\n", $process->getOutput())), static fn (string $name): bool => $name !== '' && !in_array($name, ['bridge', 'host', 'none'], true));
        sort($names);

        return $names;
    }

    /**
     * Whether Silo is the storage service or one of the additional instances.
     *
     * @param array<string, string> $selected
     * @param array<mixed> $additionalServices
     */
    private static function usesSilo(array $selected, array $additionalServices): bool
    {
        return ($selected['storage'] ?? null) === 'silo'
            || in_array('silo', array_column($additionalServices, 'service'), strict: true);
    }

    /**
     * The service chosen for each ticked kind, from the form's answers.
     *
     * @param array<mixed> $answers
     * @return array<string, string>
     */
    private static function selectedServices(array $answers): array
    {
        $selected = [];
        foreach (is_array($answers['kinds'] ?? null) ? $answers['kinds'] : [] as $group) {
            $service = $answers["service:{$group}"] ?? null;
            if (is_string($group) && is_string($service) && $service !== self::NONE) {
                $selected[$group] = $service;
            }
        }

        return $selected;
    }

    private function serviceLabel(string $group, string $key): string
    {
        foreach ($this->registry->inGroup($group) as $service) {
            if ($service->key() === $key) {
                return $service->label();
            }
        }

        return $key;
    }

    /**
     * Reads the existing ship.json to prefill answers and carry over settings such as extensions
     * and deploy commands. The lenient reader preserves the other settings if one is invalid.
     */
    private function readExistingConfig(): ?ShipConfig
    {
        return ShipConfig::tryFromFile($this->projectRoot . '/ship.json');
    }

    /**
     * Complete the project's env files and show their settings without exposing credentials.
     * @param array<string, string> $developmentHostPorts
     * @param array<string, string> $productionHostPorts
     */
    private function updateEnvFiles(Ui $ui, ShipConfig $config, array $developmentHostPorts, array $productionHostPorts): void
    {
        $env = $this->projectRoot . '/.env';
        $example = $this->projectRoot . '/.env.example';
        $production = $this->projectRoot . '/.env.production';
        $paths = [$env, $example, $production];
        $before = array_map(EnvFile::parse(...), $paths);

        if (!is_file($env) && is_file($example)) {
            copy($example, $env);
        }
        $frameworks = Frameworks::detected($this->projectRoot, $this->extensionFrameworkAdapters);
        $ports = ProjectEnv::applicationPorts($config, $this->registry, $this->projectRoot);
        $serviceDefaults = ProjectEnv::development($config, $this->registry);
        $developmentSettings = $developmentHostPorts + EnvFile::parse($env);
        $exampleSettings = EnvFile::parse($example) + $developmentHostPorts;
        $application = ProjectEnv::applicationSettings($this->projectRoot, $frameworks, ShipEnvironment::Development, $ports, $developmentSettings);
        $exampleApplication = ProjectEnv::applicationSettings($this->projectRoot, $frameworks, ShipEnvironment::Development, $ports, $exampleSettings);
        $productionApplication = ProjectEnv::applicationSettings($this->projectRoot, $frameworks, ShipEnvironment::Production, $ports, $before[2]);
        $developmentManaged = ProjectEnv::managed($config, $this->registry, ShipEnvironment::Development);
        $exampleManaged = array_filter($developmentManaged, static fn (string $value, string $key): bool => !ProjectEnv::containsCredentials($key, $value), ARRAY_FILTER_USE_BOTH);
        $developmentManaged = $developmentHostPorts + $developmentManaged;
        $productionManaged = ProjectEnv::managed($config, $this->registry, ShipEnvironment::Production);
        EnvFile::update($env, $serviceDefaults + $application['values'], $developmentManaged + ProjectEnv::localUrls($frameworks, $ports, $developmentSettings));
        $current = EnvFile::parse($env);
        EnvFile::update(
            $example,
            ProjectEnv::example($current, $developmentHostPorts + $serviceDefaults + $exampleApplication['values']),
            $exampleManaged + ProjectEnv::localUrls($frameworks, $ports, $exampleSettings),
        );
        $required = ProjectEnv::productionRequired($config, $this->registry, $this->projectRoot, $this->extensionFrameworkAdapters);
        $developmentDescriptions = ProjectEnv::serviceDescriptions($config, $this->registry, ShipEnvironment::Development)
            + array_fill_keys(array_keys($developmentHostPorts), 'Published host port');
        $productionDescriptions = ProjectEnv::serviceDescriptions($config, $this->registry, ShipEnvironment::Production)
            + array_fill_keys(array_keys($productionHostPorts), 'Published host port');
        $toolKeys = ProjectEnv::developmentToolKeys();
        $developmentOnly = array_diff_key(
            $developmentDescriptions + $toolKeys,
            $productionDescriptions,
            $productionApplication['values'],
            array_fill_keys([...$required, 'APP_URL'], true),
        ) + array_diff_key($developmentHostPorts, $productionHostPorts, $productionApplication['values']);
        // Keep existing settings for services outside Ship. For selected development tools,
        // retain explicit production settings that can be used independently, such as SMTP.
        EnvFile::removeWhere($production, static fn (string $key, string $value): bool => isset($developmentOnly[$key], $developmentDescriptions[$key]) && ($value === '' || isset($toolKeys[$key])));
        $productionSettings = $productionHostPorts + ProjectEnv::production(array_diff_key($current, $developmentOnly), $productionManaged, $required, $productionApplication['values']);
        EnvFile::update($production, $productionSettings, $productionHostPorts + array_diff_key($productionManaged, array_fill_keys($required, true)));

        EnvFile::organize($env, ProjectEnv::sections($developmentDescriptions), $developmentManaged);
        EnvFile::organize($example, ProjectEnv::sections($developmentDescriptions), $exampleManaged);
        EnvFile::organize($production, ProjectEnv::sections($productionDescriptions), $productionManaged);

        $descriptions = [
            $developmentDescriptions + $application['descriptions'],
            $developmentDescriptions + $exampleApplication['descriptions'],
            $productionDescriptions + $productionApplication['descriptions'],
        ];
        foreach ($paths as $index => $path) {
            self::showEnvSettings($ui, $path, $before[$index], $descriptions[$index]);
        }
        if (($application['descriptions']['APP_KEY'] ?? null) === 'Laravel' && ($current['APP_KEY'] ?? null) === '' && !isset($before[0]['APP_KEY'])) {
            $ui->info('Run `php ship run php artisan key:generate` to set the local APP_KEY.');
        }
        if (($application['descriptions']['SIGNING_KEY'] ?? null) === 'Tempest' && ($current['SIGNING_KEY'] ?? null) === '' && !isset($before[0]['SIGNING_KEY'])) {
            $ui->info('Run `php ship run php tempest key:generate` to set the local SIGNING_KEY.');
        }
        $placeholders = array_filter($productionSettings, static fn (string $value): bool => $value === '');
        if (array_diff_key($placeholders, $before[2]) !== []) {
            $ui->info('Set the new .env.production values for your deployment before running `php ship release`.');
        }
    }

    /**
     * @param array<string, string> $before
     * @param array<string, string> $descriptions
     */
    private static function showEnvSettings(Ui $ui, string $path, array $before, array $descriptions): void
    {
        $settings = EnvFile::parse($path);
        $removed = array_diff_key($before, $settings);
        $hasChanges = $removed !== [] || array_diff_assoc($settings, $before) !== [];
        $headers = ['Key', $removed === [] ? 'Current value' : 'Value', 'Description'];
        if ($hasChanges) {
            $headers[] = 'Status';
        }
        $rows = [];
        foreach ($settings + $removed as $key => $value) {
            $status = match (true) {
                isset($removed[$key]) => 'Removed',
                !isset($before[$key]) => 'Added',
                $value !== $before[$key] => 'Updated',
                default => '',
            };
            $color = match ($status) {
                'Updated' => 'yellow',
                'Removed' => 'red',
                default => null,
            };
            $shown = match (true) {
                $value === '' => '',
                ProjectEnv::containsCredentials($key, $value) => '******',
                default => (string) preg_replace('/[\x00-\x1F\x7F]/', ' ', $value),
            };
            $shown = OutputFormatter::escape(mb_strimwidth($shown, 0, 48, '…'));
            $description = OutputFormatter::escape($descriptions[$key] ?? '');
            $row = [
                $key,
                $color === null || $shown === '' ? $shown : "<fg={$color}>{$shown}</>",
                $description === '' ? '' : "<fg=cyan>{$description}</>",
            ];
            if ($hasChanges) {
                $row[] = $color === null ? $status : "<fg={$color}>{$status}</>";
            }
            $rows[] = $row;
        }
        $ui->info(basename($path));
        $ui->table($headers, $rows);
    }

    /**
     * Explain what the Vite dev server needs to be reachable from the host browser.
     */
    private function warnAboutViteDevServerConfigIfNeeded(Ui $ui, ShipConfig $config): void
    {
        if (!$this->projectUsesVite()) {
            return;
        }

        if ($config->portPublishing !== null && !in_array(($config->serviceNames['app'] ?? 'app') . ':5173', $config->portPublishing['development'], true)) {
            $ui->info('To use Vite’s dev server from your browser, select the VITE_PORT mapping under “Publish ports in development”.');
        }

        $configPath = $this->findViteConfigFile();

        if ($configPath !== null && $this->viteConfigLooksAlreadyHandled($configPath)) {
            return;
        }

        $ui->warning(sprintf(
            'This project uses Vite. Its dev server (`php ship npm run dev`) needs one addition to %s '
            . 'to be reachable from your browser through Docker -- add this to the `server` option:',
            $configPath !== null ? basename($configPath) : 'vite.config.js',
        ));

        $ui->code(<<<'JS'
            server: {
                host: '0.0.0.0',           // bind inside the container, not just loopback
                port: Number(process.env.VITE_PORT ?? 5173),
                strictPort: true,          // fail fast instead of silently picking another
                                            // port -- one ship's docker-compose.yml doesn't publish
                hmr: { host: 'localhost' }, // what the *browser* connects back to for HMR
            },
            JS);
    }

    /**
     * Offers extra named instances beyond the one-per-group selection above (a second database, a
     * second Redis). Each answer becomes a ship.json `additionalServices` entry.
     *
     * @param array<string, array<string, string>> $choices eligible providers and labels by group
     * @param list<array{group: string, service: string, name: string}> $existing
     * @return list<array{group: string, service: string, name: string}>
     */
    private function promptForAdditionalInstances(Ui $ui, array $choices, array $existing, bool $hasPrimaryServices): array
    {
        $additional = $existing;

        // The instances ship.json already has, shown so they can be seen and removed (to change
        // one, untick it and add it again: its name and service make its container and volume).
        if ($additional !== []) {
            $options = [];
            foreach ($additional as $index => $instance) {
                $options["instance-{$index}"] = sprintf(
                    '%s "%s": %s',
                    $this->groups()[$instance['group']][0] ?? $instance['group'],
                    $instance['name'],
                    $this->serviceLabel($instance['group'], $instance['service']),
                );
            }

            $kept = $ui->multiselect(
                'Keep these named service instances?',
                $options,
                array_keys($options),
                'Untick to remove; its data volume stays',
            );

            $additional = array_values(array_filter(
                $additional,
                static fn (int $index): bool => in_array("instance-{$index}", $kept, true),
                ARRAY_FILTER_USE_KEY,
            ));
        }

        $usedNames = array_column($additional, 'name');
        $groupChoices = array_keys($choices);
        while ($choices !== [] && $ui->confirm(
            match (true) {
                $additional !== [] => 'Add another named service instance?',
                $hasPrimaryServices => 'Add another service as a named instance?',
                default => 'Add a named service instance?',
            },
            false,
            $additional === [] ? 'Each gets its own Compose service name and environment variable prefix' : '',
        )) {
            $group = $ui->select('Which kind of service?', array_combine(
                $groupChoices,
                array_map(fn (string $group): string => $this->groups()[$group][0] ?? $group, $groupChoices),
            ));
            $service = $ui->select('Which one?', $choices[$group]);

            // The name becomes a compose service suffix and an env var prefix (see
            // SupportsNamedInstances); anything outside this charset breaks one or the other.
            $name = strtolower($ui->text(
                'Name this instance',
                placeholder: 'analytics',
                hint: 'Its env var prefix and compose service suffix',
                validate: static function (string $answer) use ($usedNames): ?string {
                    $name = strtolower(trim($answer));

                    return match (true) {
                        preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1 => "\"{$name}\" can only contain lowercase letters, numbers, and underscores, and must start with a letter.",
                        in_array($name, $usedNames, true) => "\"{$name}\" is already used: pick a different name.",
                        default => null,
                    };
                },
            ));

            $usedNames[] = $name;
            $additional[] = ['group' => $group, 'service' => $service, 'name' => $name];
        }

        return $additional;
    }

    /**
     * The long-running processes that run beside the app in production (ship.json's `processes`):
     * a checklist of what the project's frameworks suggest (see SuggestsProcesses), ticked where
     * ship.json already has them, then processes of the user's own. Unticking a suggestion removes
     * it; ticking one adds it as suggested, but keeps a command already in ship.json under that
     * name. Other processes already in ship.json are kept as they are.
     *
     * @param array<string, string> $services
     * @param array<mixed> $state the processes so far: commands, http and healthchecks by name
     * @return array{commands: array<string, string>, http: array<string, array{port: int, role: string, health: ?string, urlSetting: ?string}>, healthchecks: array<string, string>}
     */
    private function promptForProcesses(Ui $ui, array $services, array $state): array
    {
        /** @var array{commands: array<string, string>, http: array<string, array{port: int, role: string, health: ?string, urlSetting: ?string}>, healthchecks: array<string, string>} $state */
        $suggested = Frameworks::suggestedProcesses($this->projectRoot, $services, $this->extensionFrameworkAdapters);

        // One checklist: the framework's suggestions, then the processes ship.json already has
        // that aren't among them (shown so they can be seen and removed; to change one, untick it
        // and add it again below). Ticked: what ship.json has.
        $options = [];
        foreach ($suggested as $name => $process) {
            $options[$name] = "{$process['label']} ({$name})";
        }
        foreach ($state['commands'] as $name => $command) {
            $options[$name] ??= "{$name}: {$command}";
        }

        if ($options !== []) {
            $ticked = $ui->multiselect(
                'Which processes should run beside the app in production?',
                $options,
                array_values(array_filter(array_keys($options), static fn (string $name): bool => isset($state['commands'][$name]))),
                'Production only; in development you start them yourself',
            );

            foreach (array_keys($options) as $name) {
                if (!in_array($name, $ticked, true)) {
                    unset($state['commands'][$name], $state['http'][$name], $state['healthchecks'][$name]);
                } elseif (!isset($state['commands'][$name]) && isset($suggested[$name])) {
                    $process = $suggested[$name];
                    $state['commands'][$name] = $process['command'];
                    if (isset($process['http'])) {
                        $state['http'][$name] = $process['http'];
                    }
                    if (isset($process['healthcheck'])) {
                        $state['healthchecks'][$name] = $process['healthcheck'];
                    }
                }
            }
        }

        // The compose names ship already uses: the app, nginx and the chosen services.
        $taken = ['app', 'webserver', ...array_values($services)];

        while ($ui->confirm($options === [] && $state['commands'] === [] ? 'Add a long-running process, such as a queue worker?' : 'Add a process of your own?', false)) {
            $name = $ui->text(
                'Process name',
                placeholder: 'worker',
                hint: 'Its container\'s name',
                validate: static function (string $answer) use ($state, $taken): ?string {
                    $name = trim($answer);

                    return match (true) {
                        preg_match(ShipConfig::NAME_PATTERN, $name) !== 1 => 'Lowercase letters and digits, words joined by "-" or "_", starting with a letter.',
                        isset($state['commands'][$name]) || in_array($name, $taken, true) => "\"{$name}\" is already used: pick a different name.",
                        default => null,
                    };
                },
            );
            $name = trim($name);
            $state['commands'][$name] = trim($ui->text(
                'Command',
                placeholder: 'php artisan queue:work --queue=emails',
                hint: 'Runs from the app\'s image, as www-data',
            ));

            $healthcheck = trim($ui->text(
                'Health check command (optional)',
                placeholder: 'php artisan horizon:status',
                hint: 'Exits 0 while it works; empty: healthy once up 10 seconds',
                required: false,
            ));
            if ($healthcheck !== '') {
                $state['healthchecks'][$name] = $healthcheck;
            }
        }

        return $state;
    }

    /**
     * Silo's standard image doesn't run on every CPU (see ShipConfig::$siloImage), which the
     * service list alone can't convey, so whenever Silo is selected the choice is asked for
     * together with the reason.
     */
    private function promptForSiloImage(Ui $ui, string $current): string
    {
        $ui->note(implode("\n\n", [
            'Silo publishes two images of the same release. The standard one is built on RHEL 9, '
                . 'which requires a CPU with the x86-64-v2 instruction set: on an older CPU, or a '
                . 'virtual machine that exposes a generic CPU model, its container fails to start. '
                . 'The distroless one has no such requirement, but no shell either, so `php ship shell` '
                . 'can\'t open one in it.',
            'Pick distroless if any machine that will run this stack (yours, a teammate\'s, the '
                . 'production server) might be affected. On Linux, check a machine with '
                . '`/lib64/ld-linux-x86-64.so.2 --help | grep x86-64-v2`: it prints '
                . '"x86-64-v2 (supported, searched)" when the standard image will run.',
            'You can switch later with ship.json\'s "siloImage"; both images use the same data volume.',
        ]));

        return $ui->select(
            'Which Silo image?',
            [
                ShipConfig::SILO_IMAGE_STANDARD => 'Standard (needs an x86-64-v2 CPU)',
                ShipConfig::SILO_IMAGE_DISTROLESS => 'Distroless (runs on older CPUs too; no shell in the container)',
            ],
            in_array($current, ShipConfig::SILO_IMAGES, true) ? $current : ShipConfig::SILO_IMAGE_STANDARD,
        );
    }

    private function projectUsesVite(): bool
    {
        $path = $this->projectRoot . '/package.json';

        if (!is_file($path)) {
            return false;
        }

        try {
            /** @var array{dependencies?: array<string,string>, devDependencies?: array<string,string>} $data */
            $data = json_decode((string) file_get_contents($path), associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }

        return array_key_exists('vite', $data['dependencies'] ?? [])
            || array_key_exists('vite', $data['devDependencies'] ?? []);
    }

    private function findViteConfigFile(): ?string
    {
        foreach (['vite.config.js', 'vite.config.ts', 'vite.config.mjs', 'vite.config.cjs'] as $name) {
            $path = $this->projectRoot . '/' . $name;

            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * A plain substring check, permissive on purpose: a false "yes" is harmless.
     */
    private function viteConfigLooksAlreadyHandled(string $path): bool
    {
        return str_contains((string) file_get_contents($path), 'hmr');
    }

    /**
     * Which package manager the project uses, for a project with a package.json. The default is
     * what it already uses (see PackageManager), so pressing Enter changes nothing; $previous is
     * the answer given before going back to this question.
     */
    private function askPackageManager(Ui $ui, PackageManager $current, ?string $previous): string
    {
        $default = $previous
            ?? $current->tool()
            ?? (in_array($current->declared, PackageManager::TOOLS, true) ? $current->declared : null)
            ?? ($current->lockfileTools[0] ?? 'npm');

        return $ui->select(
            'JavaScript package manager',
            self::PACKAGE_MANAGERS,
            $default,
            match (true) {
                $current->problem() !== null => 'Mixed lockfiles; finish with php ship package-manager',
                $current->tool() !== null => "The project uses {$current->tool()} now",
                default => 'The project has no lockfile yet',
            },
        );
    }

    /**
     * Records the chosen package manager in package.json's packageManager at its current version
     * (see PackageManagerVersions: the project's own Yarn line for a Yarn 1 lockfile, and for npm
     * the npm its Node version comes with). Recording it is all a project that doesn't use another
     * tool yet needs. Moving a project off another tool also removes its lockfile and installed
     * packages and reinstalls, which needs the container, so it's left to `ship package-manager`:
     * the recorded choice makes `ship up` remind the user, and the production build refuse, until
     * it's done.
     */
    private function recordPackageManager(Ui $ui, PackageManager $current, string $choice, string $nodeVersion): void
    {
        $switching = $current->problem() !== null || ($current->tool() !== null && $current->tool() !== $choice);

        if ($current->declared !== $choice) {
            $spec = $ui->working(
                'Looking up the ' . self::PACKAGE_MANAGERS[$choice] . ' version',
                fn (): ?string => $this->packageManagerVersions->latest($choice, $this->projectRoot, $nodeVersion),
            );

            if ($spec === null) {
                $ui->warning(sprintf(
                    "Couldn't look up %s's current version (is the network down?), so package.json is unchanged. Run `php ship package-manager %s` after `php ship up` to %s.",
                    $choice,
                    $choice,
                    $switching ? 'switch the project to it' : 'record it',
                ));

                return;
            }

            PackageManagerVersions::record($this->projectRoot, $spec);
            $ui->info("Recorded \"packageManager\": \"{$spec}\" in package.json.");
        }

        if ($switching) {
            $ui->note("Switching the project to {$choice} removes the old lockfile and node_modules and reinstalls, in the container: run `php ship up`, then `php ship package-manager {$choice}`.");
        }
    }

    /**
     * Copies the Dockerfile, php.ini overlays and (when needed) the nginx/garage config into the
     * project's docker/ship/ directory, and makes .dockerignore/.gitignore exclude secrets.
     *
     * @param array<string, string> $selected
     * @param list<array{group: string, service: string, name: string}> $additionalServices
     */
    private function publishStubs(array $selected, array $additionalServices, string $appServiceName): void
    {
        $filesystem = new Filesystem();
        $packageRoot = dirname(__DIR__, 3);
        $target = $this->projectRoot . '/' . ProjectLayout::DOCKER_DIRECTORY;

        $filesystem->mirror($packageRoot . '/stubs/docker/php', $target, options: ['override' => true]);

        // nginx is only needed for the default PHP-FPM runtime.
        // It builds through docker/ship/Dockerfile, so only its config is published.
        if (! isset($selected['runtime'])) {
            $filesystem->mkdir($target . '/nginx');
            $filesystem->copy(
                $packageRoot . '/stubs/docker/nginx/default.conf',
                $target . '/nginx/default.conf',
                overwriteNewerFiles: true,
            );

            // The stub hardcodes "app:9000"; follow a renamed app service (ship.json's
            // serviceNames) or nginx would 502 every request.
            if ($appServiceName !== 'app') {
                $confPath = $target . '/nginx/default.conf';
                file_put_contents($confPath, str_replace('app:9000', "{$appServiceName}:9000", (string) file_get_contents($confPath)));
            }
        }

        // Garage needs its stub files whether it's the default storage pick or a named instance.
        $garageSelected = ($selected['storage'] ?? null) === 'garage'
            || in_array('garage', array_column($additionalServices, 'service'), strict: true);

        if ($garageSelected) {
            $filesystem->mirror(
                $packageRoot . '/stubs/docker/garage',
                $target . '/garage',
                options: ['override' => true],
            );
        }

        // Read back by UpCommand to warn when `ship` was upgraded without re-running `init`.
        // Omitted when the version can't be determined, so it can't cause a false mismatch.
        $version = ShipVersion::current();
        if ($version !== null) {
            file_put_contents($target . '/.ship-version', $version . "\n");
        }

        DockerignoreGuard::ensure($this->projectRoot);
        $this->ensureGitignoreExcludesSecrets();
    }

    private function backupLegacyDockerDirectory(): bool
    {
        $legacy = $this->projectRoot . '/' . ProjectLayout::LEGACY_DIRECTORY;
        $backup = $this->projectRoot . '/' . ProjectLayout::LEGACY_BACKUP;
        if (!ProjectLayout::isPublishedDirectory($legacy) || file_exists($backup) || is_link($backup)) {
            return false;
        }

        (new Filesystem())->rename($legacy, $backup);

        return true;
    }

    private function hasProjectLauncher(): bool
    {
        $path = $this->projectRoot . '/ship';

        return is_file($path) && str_contains((string) file_get_contents($path, length: 256), '// Project launcher generated by PHP Ship.');
    }

    private function publishLauncher(): bool
    {
        $path = $this->projectRoot . '/ship';
        if (file_exists($path) || is_link($path)) {
            return false;
        }

        $autoload = $GLOBALS['_composer_autoload_path'] ?? null;
        $filesystem = new Filesystem();
        $autoloadExpression = "__DIR__ . '/vendor/autoload.php'";
        if (is_string($autoload) && $filesystem->isAbsolutePath($autoload)) {
            $directory = $filesystem->makePathRelative(dirname($autoload), $this->projectRoot);
            $autoloadExpression = $filesystem->isAbsolutePath($directory)
                ? var_export($directory . basename($autoload), true)
                : '__DIR__ . ' . var_export('/' . $directory . basename($autoload), true);
        }
        $template = file_get_contents(dirname(__DIR__, 3) . '/stubs/ship-launcher.php');
        if ($template === false) {
            return false;
        }
        $contents = str_replace('SHIP_PROJECT_AUTOLOADER', $autoloadExpression, $template);

        // Exclusive creation also protects a project file created while init was running.
        $file = @fopen($path, 'xb');
        if ($file === false) {
            return false;
        }
        $written = fwrite($file, $contents);
        fclose($file);
        if ($written !== strlen($contents)) {
            unlink($path);

            return false;
        }
        if (DIRECTORY_SEPARATOR === '/') {
            chmod($path, 0o755);
        }

        return true;
    }

    /**
     * Keep the production credential source and release output out of the project's history.
     * Merge these rules into any existing .gitignore without overwriting project-owned entries.
     */
    private function ensureGitignoreExcludesSecrets(): void
    {
        $path = $this->projectRoot . '/.gitignore';
        $required = ['/.env.production', '/dist/ship/'];

        $fileLines = is_file($path) ? file($path, FILE_IGNORE_NEW_LINES) : [];
        $existing = $fileLines === false ? [] : $fileLines;

        $missing = array_values(array_diff($required, $existing));

        if ($missing === []) {
            return;
        }

        $header = $existing === [] ? "# Added by `ship init` -- production secrets and release output.\n" : "\n# Added by `ship init`:\n";

        file_put_contents($path, $header . implode("\n", $missing) . "\n", FILE_APPEND);
    }

    /**
     * Each group's label and the hint shown under its question.
     *
     * @return array<string, array{string, string}>
     */
    private function groups(): array
    {
        return [
            'runtime' => ['Application runtime', 'An HTTP server, or None for PHP-FPM behind nginx'],
            'database' => ['Database', 'The app\'s primary database; add more below'],
            'cache' => ['Cache', 'Sessions, cache and queues'],
            'storage' => ['Object storage', 'An S3-compatible bucket for uploads'],
            'search' => ['Search engine', ''],
            'mail' => ['Mail capture', 'Catches every email sent in development'],
            'testing' => ['Browser testing', ''],
            'frontend' => ['Frontend tooling', ''],
            'broadcasting' => ['Broadcasting', 'WebSockets or server-sent events'],
            'broker' => ['Message broker', ''],
        ];
    }
}
