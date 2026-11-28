<?php

declare(strict_types=1);

namespace Ship\Console\Commands;

use Ship\Docker\ComposeCommand;
use Ship\Runtime\ProcessRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'ps', description: 'Show development container status and published ports')]
final class PsCommand extends Command
{
    public function __construct(private readonly string $projectRoot, private readonly ProcessRunner $runner)
    {
        parent::__construct();
        $this->ignoreValidationErrors();
    }

    protected function configure(): void
    {
        $this->addArgument('args', InputArgument::IS_ARRAY, 'Service names and options forwarded to Docker Compose');
        $this->setHelp(<<<'HELP'
            List running and stopped containers in the development stack.
            Service names and options are passed to <info>docker compose ps</info>.

              <info>php ship.php ps</info>
              <info>php ship.php ps app</info>
              <info>php ship.php ps --status running</info>
              <info>php ship.php ps --format json</info>
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!is_file($this->projectRoot . '/' . ComposeCommand::DEVELOPMENT_COMPOSE_FILE)) {
            $output->writeln('<error>ship: The development Compose file is missing.</error>');
            $output->writeln('Run `php ship.php up` to generate it and start the development stack.');

            return Command::FAILURE;
        }

        /** @var list<string> $args */
        $args = $input instanceof ArgvInput ? $input->getRawTokens(strip: true) : $input->getArgument('args');

        return $this->runner->runInteractive(
            [...ComposeCommand::baseArgs($this->projectRoot), 'ps', '--all', ...$args],
            $this->projectRoot,
            allowTty: false,
        );
    }
}
