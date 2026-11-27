<?php

declare(strict_types=1);

namespace Ship\Console\Commands;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\HelpCommand as SymfonyHelpCommand;
use Symfony\Component\Console\Helper\DescriptorHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class HelpCommand extends SymfonyHelpCommand
{
    private bool $showingCommand = false;

    protected function configure(): void
    {
        parent::configure();

        $this->getDefinition()->getArgument('command_name')->setDefault(null);
        $this->addOption('namespace', null, InputOption::VALUE_REQUIRED, 'Show only commands in this namespace');
        $this->addOption('short', null, InputOption::VALUE_NONE, 'Skip argument descriptions');
        $this->setDescription('List available commands or show help for one command');
        $this->setHelp(<<<'HELP'
            See all available commands with <info>ship --help</info>.

            See a command's options and examples with <info>ship help init</info> or <info>ship init --help</info>.

            Use <info>ship --help --format=json</info> for machine-readable output.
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
        (new DescriptorHelper())->describe($output, $this->getApplication(), [
            'format' => $input->getOption('format'),
            'namespace' => $input->getOption('namespace'),
            'raw_text' => $input->getOption('raw'),
            'short' => $input->getOption('short'),
        ]);

        return Command::SUCCESS;
    }
}
