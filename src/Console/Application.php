<?php

declare(strict_types=1);

namespace Ship\Console;

use Ship\Config\ShipConfig;
use Ship\Console\Commands\BuildCommand;
use Ship\Console\Commands\ConfigTestCommand;
use Ship\Console\Commands\DbCommand;
use Ship\Console\Commands\DoctorCommand;
use Ship\Console\Commands\DownCommand;
use Ship\Console\Commands\ExecCommand;
use Ship\Console\Commands\HelpCommand;
use Ship\Console\Commands\InitCommand;
use Ship\Console\Commands\LogsCommand;
use Ship\Console\Commands\PackageManagerCommand;
use Ship\Console\Commands\ProxyCommand;
use Ship\Console\Commands\PsCommand;
use Ship\Console\Commands\ReleaseCommand;
use Ship\Console\Commands\RunCommand;
use Ship\Console\Commands\ShellCommand;
use Ship\Console\Commands\UpCommand;
use Ship\Contracts\FrameworkAdapter;
use Ship\Docker\DevelopmentRun;
use Ship\Extensions\ExtensionLoader;
use Ship\Frameworks\Frameworks;
use Ship\Node\PackageManager;
use Ship\Runtime\ProcessRunner;
use Ship\Services\ServiceRegistry;
use Ship\Support\ShipVersion;
use Symfony\Component\Console\Application as SymfonyApplication;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\HelpCommand as SymfonyHelpCommand;
use Symfony\Component\Console\Command\ListCommand;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Formatter\OutputFormatterStyle;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class Application extends SymfonyApplication
{
    /** @var list<FrameworkAdapter> */
    private array $extensionFrameworkAdapters = [];

    /** @var list<string> commands that forward everything after their name (see ForwardingArgvInput) */
    private array $forwardingCommands = [];

    public function __construct(private readonly string $projectRoot)
    {
        // Falls back to "0.1.0-dev" when Composer's InstalledVersions can't answer (a plain git
        // checkout).
        parent::__construct('ship', ShipVersion::current() ?? '0.1.0-dev');
        $this->setDefaultCommand('help');

        $runner = new ProcessRunner();
        $registry = new ServiceRegistry(ServiceRegistry::defaults());

        // ship.json won't exist yet on a first-ever `ship init` run, so
        // this has to degrade gracefully rather than require the file.
        $config = $this->readConfigIfPresent();
        $extensionClasses = $config === null ? [] : $config->extensions;
        $appServiceName = $config === null ? 'app' : ($config->serviceNames['app'] ?? 'app');
        $loaded = (new ExtensionLoader())->load($extensionClasses, $registry);
        $warnings = $loaded['warnings'];
        $this->extensionFrameworkAdapters = $loaded['frameworkAdapters'];

        // One registry, shared by every command, so extension classes are only loaded once.
        $this->registerCommand(new InitCommand($this->projectRoot, $registry, extensionFrameworkAdapters: $this->extensionFrameworkAdapters));
        $this->registerCommand(new UpCommand($this->projectRoot, $runner, $registry));
        $this->registerCommand(new BuildCommand($this->projectRoot, $runner, $registry, $this->extensionFrameworkAdapters));
        $this->registerCommand(new ReleaseCommand($this->projectRoot, $runner, $registry, $this->extensionFrameworkAdapters));
        $this->registerCommand(new DownCommand($this->projectRoot, $runner));
        $this->registerCommand(new PsCommand($this->projectRoot, $runner));
        $developmentRun = new DevelopmentRun($this->projectRoot, $runner, $registry);
        $this->registerCommand(new RunCommand($this->projectRoot, $developmentRun));
        $this->registerCommand(new ExecCommand($this->projectRoot, $runner));
        $this->registerCommand(new ShellCommand($this->projectRoot, $runner));
        $this->registerCommand(new LogsCommand($this->projectRoot, $runner));
        $this->registerCommand(new DbCommand($this->projectRoot, $runner, $registry));
        $this->registerCommand(new ConfigTestCommand($this->projectRoot, $registry, $this->extensionFrameworkAdapters));
        $this->registerCommand(new DoctorCommand($this->projectRoot, $runner));

        // Package-manager commands are always available. Node is installed in the app image, with
        // Yarn and pnpm through Corepack, so `ship npm`/`yarn`/`pnpm` target the app service too.
        // Each refuses to run in a project that uses another of them (see PackageManager).
        $this->registerCommand(new ProxyCommand('composer', $appServiceName, 'composer', $this->projectRoot, $runner));
        foreach (PackageManager::TOOLS as $tool) {
            $this->registerCommand(new ProxyCommand($tool, $appServiceName, $tool, $this->projectRoot, $runner, packageManager: $tool));
        }
        $this->registerCommand(new PackageManagerCommand($this->projectRoot, $runner, $developmentRun, $appServiceName));

        foreach ($this->detectFrameworkAdapters() as $adapter) {
            foreach ($adapter->consoleCommands() as $commandName => $binary) {
                $this->registerCommand(new ProxyCommand($commandName, $appServiceName, $binary, $this->projectRoot, $runner));
            }
        }

        // A broken extension only warns; it shouldn't stop `ship` from running.
        foreach ($warnings as $warning) {
            fwrite(STDERR, "ship: warning: {$warning}\n");
        }
    }

    /**
     * `add()` was removed in symfony/console 8.0 in favor of `addCommand()` (added in 7.4), hence
     * the `^7.4 || ^8.0` constraint in composer.json.
     */
    private function registerCommand(Command $command): void
    {
        $this->addCommand($command);

        if ($command instanceof ProxyCommand || $command instanceof ExecCommand || $command instanceof RunCommand || $command instanceof PsCommand) {
            $this->forwardingCommands[] = (string) $command->getName();
        }
    }

    /**
     * Reads the command line with ForwardingArgvInput, so a forwarded `--version`, `--help`, `-q`
     * or `-n` reaches the command it's for instead of ship.
     */
    public function run(?InputInterface $input = null, ?OutputInterface $output = null): int
    {
        if ($input === null) {
            /** @var list<string> $argv */
            $argv = $_SERVER['argv'] ?? [];
            $input = new ForwardingArgvInput($argv, $this->forwardingCommands);
        }

        return parent::run($input, $output);
    }

    public function doRun(InputInterface $input, OutputInterface $output): int
    {
        if ($input->hasParameterOption(['--help', '-h'], true) && !$input->hasParameterOption(['--version', '-V'], true)) {
            $overview = clone $input;
            $help = $this->get('help');
            if ($help instanceof HelpCommand) {
                // Symfony otherwise replaces bare --help with help for the default command,
                // discarding any format or filtering options on the original input.
                $definition = new InputDefinition([
                    new InputArgument('command', InputArgument::OPTIONAL),
                    ...array_values($this->getDefinition()->getOptions()),
                    ...array_values($help->getNativeDefinition()->getOptions()),
                ]);
                try {
                    $overview->bind($definition);
                } catch (ExceptionInterface $exception) {
                    if ($overview->getFirstArgument() === null) {
                        throw $exception;
                    }

                    return parent::doRun($input, $output);
                }
                if ($overview->getArgument('command') === null) {
                    return $help->showOverview($overview, $output);
                }
            }
        }

        return parent::doRun($input, $output);
    }

    protected function configureIO(InputInterface $input, OutputInterface $output): void
    {
        parent::configureIO($input, $output);

        $error = new OutputFormatterStyle('red');
        $output->getFormatter()->setStyle('error', $error);
        if ($output instanceof ConsoleOutputInterface) {
            $output->getErrorOutput()->getFormatter()->setStyle('error', $error);
        }
    }

    protected function getDefaultInputDefinition(): InputDefinition
    {
        $definition = parent::getDefaultInputDefinition();
        $options = $definition->getOptions();
        $options['help'] = new InputOption('help', 'h', InputOption::VALUE_NONE, 'List available commands or display help for a command');
        $definition->setOptions($options);

        return $definition;
    }

    /** @return list<Command> */
    protected function getDefaultCommands(): array
    {
        return [new HelpCommand(), ...array_values(array_filter(
            parent::getDefaultCommands(),
            static fn (Command $command): bool => !$command instanceof SymfonyHelpCommand && !$command instanceof ListCommand,
        ))];
    }

    /**
     * @return list<FrameworkAdapter>
     */
    private function detectFrameworkAdapters(): array
    {
        return Frameworks::detected($this->projectRoot, $this->extensionFrameworkAdapters);
    }

    private function readConfigIfPresent(): ?ShipConfig
    {
        $path = $this->projectRoot . '/ship.json';

        if (!is_file($path)) {
            return null;
        }

        try {
            return ShipConfig::fromFile($path);
        } catch (\Throwable) {
            // A malformed ship.json mustn't block `ship init`; commands that need the config
            // report the parse error themselves.
            return null;
        }
    }
}
