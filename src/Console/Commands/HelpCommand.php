<?php

declare(strict_types=1);

namespace Ship\Console\Commands;

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\HelpCommand as SymfonyHelpCommand;
use Symfony\Component\Console\Helper\DescriptorHelper;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class HelpCommand extends SymfonyHelpCommand
{
    private const COMMAND_GROUPS = [
        'Project setup' => ['init', 'package-manager'],
        'Development' => ['up', 'down', 'ps', 'run', 'exec', 'shell', 'db', 'logs', 'composer', 'npm', 'yarn', 'pnpm', 'artisan', 'console', 'tempest'],
        'Troubleshooting' => ['doctor', 'check'],
        'Production' => ['build', 'release'],
        'Command-line tools' => ['help', 'completion'],
    ];

    private bool $showingCommand = false;

    protected function configure(): void
    {
        parent::configure();

        $this->getDefinition()->getArgument('command_name')->setDefault(null);
        $this->addOption('namespace', null, InputOption::VALUE_REQUIRED, 'Show only commands in this namespace');
        $this->addOption('short', null, InputOption::VALUE_NONE, 'Skip argument descriptions');
        $this->setDescription('List available commands or show help for one command');
        $this->setHelp(<<<'HELP'
            See all available commands with <info>php ship --help</info>.

            See a command's options and examples with <info>php ship help init</info> or <info>php ship init --help</info>.

            Use <info>php ship --help --format=json</info> for machine-readable output.
            HELP);
    }

    public function setCommand(Command $command): void
    {
        parent::setCommand($command);
        $this->showingCommand = true;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->showingCommand || $input->getArgument('command_name') !== null) {
            $this->showingCommand = false;

            return parent::execute($input, $output);
        }

        return $this->showOverview($input, $output);
    }

    public function showOverview(InputInterface $input, OutputInterface $output): int
    {
        $application = $this->getApplication() ?? throw new \LogicException('Help requires a console application.');
        if ($input->getOption('format') === 'txt' && $input->getOption('namespace') === null && $input->getOption('raw') !== true) {
            $this->showGroupedCommands($application, $output);

            return Command::SUCCESS;
        }

        (new DescriptorHelper())->describe($output, $application, [
            'format' => $input->getOption('format'),
            'namespace' => $input->getOption('namespace'),
            'raw_text' => $input->getOption('raw'),
            'short' => $input->getOption('short'),
        ]);

        return Command::SUCCESS;
    }

    private function showGroupedCommands(Application $application, OutputInterface $output): void
    {
        $commands = array_filter(
            $application->all(),
            static fn (Command $command, string $name): bool => !$command->isHidden() && $command->getName() === $name,
            ARRAY_FILTER_USE_BOTH,
        );
        $width = max([0, ...array_map(Helper::width(...), array_keys($commands))]);
        $groups = [];
        foreach (self::COMMAND_GROUPS as $title => $names) {
            foreach ($names as $name) {
                if (isset($commands[$name])) {
                    $groups[$title][$name] = $commands[$name];
                    unset($commands[$name]);
                }
            }
        }
        if ($commands !== []) {
            ksort($commands, SORT_STRING);
            $groups['Other commands'] = $commands;
        }

        $output->writeln([$application->getHelp(), '', '<fg=bright-cyan;options=bold>Usage:</>', '  <fg=bright-magenta>php ship</> command [options] [arguments]', '']);
        (new DescriptorHelper())->describe($output, new InputDefinition($application->getDefinition()->getOptions()));
        $output->writeln(['', '', '<fg=bright-cyan;options=bold>Available commands:</>']);
        foreach ($groups as $title => $group) {
            $output->writeln("\n <fg=bright-cyan;options=bold>{$title}</>");
            foreach ($group as $command) {
                $name = $command->getName() ?? '';
                $spacing = str_repeat(' ', $width - Helper::width($name) + 2);
                $aliases = $command->getAliases();
                $description = ($aliases === [] ? '' : '[' . implode('|', $aliases) . '] ') . $command->getDescription();
                $output->writeln("  <fg=bright-magenta;options=bold>{$name}</>{$spacing}{$description}");
            }
        }
    }
}
