<?php

declare(strict_types=1);

namespace Ship\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ship\Console\Commands\InitCommand;
use Ship\Docker\EnvFile;
use Ship\Services\ReverbService;
use Ship\Services\ServiceRegistry;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Covers InitCommand::warnAboutReverbSetupIfNeeded(). The registry only contains
 * ReverbService, so the picker asks one service question before the version prompts.
 */
final class InitCommandReverbWarningTest extends TestCase
{
    private string $projectRoot;

    protected function setUp(): void
    {
        $this->projectRoot = sys_get_temp_dir() . '/ship-init-test-' . bin2hex(random_bytes(8));
        mkdir($this->projectRoot, recursive: true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectRoot);
    }

    private function runInit(string $broadcastingAnswer): string
    {
        $command = new InitCommand($this->projectRoot, new ServiceRegistry([new ReverbService()]));
        $tester = new CommandTester($command);
        $tester->setInputs($broadcastingAnswer === 'None' ? ['', 'None', 'Use only the app'] : ['', 'Broadcasting', $broadcastingAnswer]);
        $tester->execute([]);

        return $tester->getDisplay();
    }

    public function test_it_warns_when_reverb_is_selected_without_the_package_installed(): void
    {
        touch($this->projectRoot . '/artisan');
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        file_put_contents($this->projectRoot . '/.env', "BROADCAST_CONNECTION=log\n");

        $output = $this->runInit('Laravel Reverb (WebSockets)');

        self::assertStringContainsString('laravel/reverb', $output);
        self::assertStringContainsString('php ship.php run php artisan install:broadcasting --reverb', $output);
        self::assertStringNotContainsString('--env BROADCAST', $output);
        self::assertSame('log', EnvFile::parse($this->projectRoot . '/.env')['BROADCAST_CONNECTION']);
    }

    public function test_it_warns_when_the_package_is_installed_but_credentials_are_missing(): void
    {
        mkdir($this->projectRoot . '/vendor/laravel/reverb', recursive: true);
        file_put_contents($this->projectRoot . '/.env', "BROADCAST_CONNECTION=reverb\n");

        $output = $this->runInit('Laravel Reverb (WebSockets)');

        self::assertStringContainsString('php artisan install:broadcasting', $output);
        self::assertStringContainsString('php artisan reverb:install', $output);
        self::assertStringContainsString('set BROADCAST_CONNECTION=log in .env', $output);
    }

    public function test_it_stays_quiet_when_reverb_is_already_configured(): void
    {
        mkdir($this->projectRoot . '/vendor/laravel/reverb', recursive: true);
        mkdir($this->projectRoot . '/config');
        touch($this->projectRoot . '/config/reverb.php');
        file_put_contents($this->projectRoot . '/.env', "REVERB_APP_ID=123\nREVERB_APP_KEY=sample-key\nREVERB_APP_SECRET=sample-secret\n");

        self::assertStringNotContainsString('php artisan install:broadcasting', $this->runInit('Laravel Reverb (WebSockets)'));
    }

    public function test_it_stays_quiet_when_reverb_was_not_selected(): void
    {
        $output = $this->runInit('None');

        self::assertStringNotContainsString('php artisan install:broadcasting', $output);
    }
}
