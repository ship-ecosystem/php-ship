<?php

declare(strict_types=1);

namespace Ship\Console\Commands;

use Ship\Docker\DevelopmentRun;
use Ship\Node\PackageManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'run', description: 'Run a command in a temporary development app container')]
final class RunCommand extends Command
{
    public function __construct(private readonly string $projectRoot, private readonly DevelopmentRun $run)
    {
        parent::__construct();
        $this->ignoreValidationErrors();
    }

    protected function configure(): void
    {
        $this->addOption('env', 'e', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Set NAME=value in the temporary container');
        $this->addArgument('args', InputArgument::IS_ARRAY, 'Command and arguments forwarded as-is');
        $this->setHelp(<<<'HELP'
            Run a setup command before the stack starts. In a terminal you can answer prompts normally.
            The temporary container is removed when the command exits.

              <info>php ship.php run composer install</info>
              <info>php ship.php run php artisan install:broadcasting --reverb</info>
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input instanceof ArgvInput) {
            // Read our leading options before forwarding the command, including everything after
            // its name or an optional --, without letting Symfony interpret its flags.
            $command = $input->getRawTokens(strip: true);
            $environment = [];
            while (in_array($command[0] ?? null, ['--env', '-e'], true) || str_starts_with($command[0] ?? '', '--env=')) {
                $option = array_shift($command);
                $environment[] = str_starts_with($option, '--env=') ? substr($option, 6) : (array_shift($command) ?? '');
            }
            if (($command[0] ?? null) === '--') {
                array_shift($command);
            }
        } else {
            /** @var list<string> $command */
            $command = $input->getArgument('args');
            /** @var list<string> $environment */
            $environment = $input->getOption('env');
        }

        foreach ($environment as $setting) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*=/', $setting) !== 1) {
                $output->writeln('<error>ship: --env expects NAME=value before the command.</error>');

                return Command::INVALID;
            }
        }
        if ($command === [] || str_starts_with($command[0], '-')) {
            $output->writeln('<error>Usage: php ship.php run [--env NAME=value] [--] <command>...</error>');
            $output->writeln('Run `php ship.php help run` for examples.');

            return Command::INVALID;
        }

        if (in_array($command[0], PackageManager::TOOLS, true)) {
            $problem = PackageManager::inspect($this->projectRoot)->refusal($command[0]);
            if ($problem !== null) {
                $output->writeln('<comment>ship: warning: ' . OutputFormatter::escape($problem) . '</comment>');

                return Command::FAILURE;
            }
        }

        return $this->run->execute($command, $environment, $output);
    }
}
