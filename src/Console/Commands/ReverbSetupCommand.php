<?php

declare(strict_types=1);

namespace Ship\Console\Commands;

use Ship\Docker\DevelopmentRun;
use Ship\Docker\EnvFile;
use Ship\Frameworks\LaravelAdapter;
use Ship\Node\PackageManager;
use Ship\Support\ComposerPackages;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'reverb:setup', description: 'Install and configure Laravel Reverb in development')]
final class ReverbSetupCommand extends Command
{
    private const BOOTSTRAP_ENV = ['BROADCAST_CONNECTION=log', 'BROADCAST_DRIVER=log'];

    private const CREDENTIALS = ['REVERB_APP_ID', 'REVERB_APP_KEY', 'REVERB_APP_SECRET'];

    public function __construct(private readonly string $projectRoot, private readonly DevelopmentRun $run)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('without-node', null, InputOption::VALUE_NONE, 'Skip installing and building frontend dependencies');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!(new LaravelAdapter())->detect($this->projectRoot)) {
            $output->writeln('<error>ship: `ship reverb:setup` needs a Laravel project.</error>');

            return Command::FAILURE;
        }

        $envPath = $this->projectRoot . '/.env';
        if (!is_file($envPath) || !is_file($this->projectRoot . '/ship.json') || !is_dir($this->projectRoot . '/ship')) {
            $output->writeln('<error>ship: run `ship init` before setting up Reverb.</error>');

            return Command::FAILURE;
        }

        $packageManager = PackageManager::inspect($this->projectRoot);
        $frontend = $packageManager->hasPackageJson && $input->getOption('without-node') !== true;
        $tool = $frontend ? $packageManager->buildTool() : null;
        if ($frontend && $tool === null) {
            $output->writeln('<error>ship: ' . $packageManager->problem() . '</error>');

            return Command::FAILURE;
        }

        if (!is_file($this->projectRoot . '/vendor/autoload.php') || !is_dir($this->projectRoot . '/vendor/laravel/reverb')) {
            $composer = ComposerPackages::has($this->projectRoot, 'laravel/reverb') ? ['install'] : ['require', 'laravel/reverb'];
            $result = $this->run->execute(['composer', ...$composer, '--no-interaction'], self::BOOTSTRAP_ENV, $output);
            if ($result !== Command::SUCCESS) {
                return $result;
            }
        }

        // Select the driver explicitly. The log driver lets Laravel boot an app whose channel
        // routes are already registered before its Reverb credentials have been generated.
        $result = $this->run->execute(['php', 'artisan', 'install:broadcasting', '--reverb', '--without-node', '--no-interaction'], self::BOOTSTRAP_ENV, $output);
        if ($result !== Command::SUCCESS) {
            return $result;
        }

        $frontendKey = 'VITE_REVERB_APP_KEY';
        $needsFrontendKey = $tool !== null && (EnvFile::parse($envPath)[$frontendKey] ?? '') === '';
        if (!self::isConfigured($this->projectRoot) || $needsFrontendKey) {
            // Laravel's installer generates values for absent assignments only.
            $installerKeys = $needsFrontendKey ? [...self::CREDENTIALS, $frontendKey] : self::CREDENTIALS;
            EnvFile::removeWhere($envPath, static fn (string $key, string $value): bool => $value === '' && in_array($key, $installerKeys, true));
            $result = $this->run->execute(['php', 'artisan', 'reverb:install', '--no-interaction'], self::BOOTSTRAP_ENV, $output);
            if ($result !== Command::SUCCESS) {
                return $result;
            }
            if (!self::isConfigured($this->projectRoot) || ($needsFrontendKey && (EnvFile::parse($envPath)[$frontendKey] ?? '') === '')) {
                $output->writeln('<error>ship: Reverb setup did not populate config/reverb.php and the required Reverb settings in .env.</error>');

                return Command::FAILURE;
            }
        }

        if ($tool !== null) {
            return $this->installFrontend($tool, $output);
        }

        $output->writeln('Reverb is configured. Run `ship up` to start the development stack.');

        return Command::SUCCESS;
    }

    /** @phpstan-impure Reads files that Artisan may have just updated in a container. */
    public static function isConfigured(string $projectRoot): bool
    {
        if (!is_file($projectRoot . '/config/reverb.php')) {
            return false;
        }
        $settings = EnvFile::parse($projectRoot . '/.env');
        foreach (self::CREDENTIALS as $key) {
            if (($settings[$key] ?? '') === '') {
                return false;
            }
        }

        return true;
    }

    private function installFrontend(string $tool, OutputInterface $output): int
    {
        $manifest = json_decode((string) file_get_contents($this->projectRoot . '/package.json'), associative: true);
        $dependencies = (is_array($manifest['dependencies'] ?? null) ? $manifest['dependencies'] : [])
            + (is_array($manifest['devDependencies'] ?? null) ? $manifest['devDependencies'] : []);
        $packages = ['laravel-echo', 'pusher-js'];
        if (isset($dependencies['vue'])) {
            $packages[] = '@laravel/echo-vue';
        } elseif (isset($dependencies['react'])) {
            $packages[] = '@laravel/echo-react';
        }

        $missing = array_values(array_diff($packages, array_keys($dependencies)));
        $install = match (true) {
            $missing === [] => [$tool, 'install'],
            $tool === 'npm' => [$tool, 'install', '--save-dev', ...$missing],
            default => [$tool, 'add', '-D', ...$missing],
        };
        $result = $this->run->execute($install, [], $output);
        if ($result !== Command::SUCCESS) {
            return $result;
        }

        if (is_string($manifest['scripts']['build'] ?? null)) {
            $result = $this->run->execute([$tool, 'run', 'build'], [], $output);
            if ($result !== Command::SUCCESS) {
                return $result;
            }
        }

        $output->writeln('Reverb is configured. Run `ship up` to start the development stack.');

        return Command::SUCCESS;
    }
}
