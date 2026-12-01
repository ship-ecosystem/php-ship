<?php

declare(strict_types=1);

namespace Ship\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ship\Config\ShipConfig;
use Ship\Console\Application;
use Ship\Console\Commands\InitCommand;
use Ship\Support\ShipVersion;
use Ship\Tests\Fixtures\DatabaseServiceWithoutShell;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class ApplicationTest extends TestCase
{
    /**
     * `ship --version` reflects the installed version (ShipVersion::current() returns "dev-main"
     * in this checkout), not a hardcoded literal.
     */
    public function test_the_cli_version_comes_from_shipversion_not_a_hardcoded_literal(): void
    {
        $application = new Application(sys_get_temp_dir());

        self::assertSame(ShipVersion::current(), $application->getVersion());
        self::assertNotSame('0.1.0-dev', $application->getVersion());
    }

    private string $projectRoot;

    protected function setUp(): void
    {
        $this->projectRoot = sys_get_temp_dir() . '/ship-application-test-' . bin2hex(random_bytes(8));
        mkdir($this->projectRoot, recursive: true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectRoot);
    }

    /**
     * ship.json doesn't exist before the first `ship init`; the CLI must still boot.
     */
    public function test_every_base_command_is_registered_even_without_a_ship_json(): void
    {
        $application = new Application($this->projectRoot);

        foreach (['init', 'up', 'down', 'ps', 'exec', 'shell', 'logs', 'db', 'composer', 'npm', 'check'] as $name) {
            self::assertTrue($application->has($name), "Expected \"{$name}\" to be registered.");
        }
        self::assertFalse($application->has('config:test'));
    }

    public function test_bare_help_lists_available_commands_without_a_list_command(): void
    {
        $application = new Application($this->projectRoot);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);

        self::assertSame(0, $tester->run(['--help' => true]));
        $overview = $tester->getDisplay();
        self::assertStringContainsString('php ship command [options] [arguments]', $overview);
        self::assertStringContainsString('Available commands:', $overview);
        self::assertMatchesRegularExpression('/^  check {2,}/m', $overview);
        self::assertStringNotContainsString('config:test', $overview);
        self::assertStringNotContainsString('list command', $overview);
        self::assertFalse($application->has('list'));
        self::assertFalse($application->has('reverb:setup'));

        self::assertSame(0, $tester->run([]));
        self::assertSame($overview, $tester->getDisplay());
    }

    public function test_help_keeps_the_list_output_formats_and_namespace_filter(): void
    {
        $application = new Application($this->projectRoot);
        $application->setAutoExit(false);
        $application->addCommand(new Command('maintenance:report'));
        $output = new BufferedOutput();

        self::assertSame(0, $application->run(new ArgvInput(['ship', '-h', '--format', 'json', '--namespace=maintenance', '--short']), $output));
        $overview = json_decode($output->fetch(), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['maintenance:report'], array_column($overview['commands'], 'name'));
    }

    public function test_help_groups_commands_by_usage_and_lists_extension_commands(): void
    {
        $application = new Application($this->projectRoot);
        $application->setAutoExit(false);
        $application->addCommand((new Command('maintenance:report'))->setDescription('Show a maintenance report'));
        $tester = new ApplicationTester($application);

        self::assertSame(0, $tester->run(['--help' => true]));
        $overview = $tester->getDisplay();
        preg_match_all('/^  ([a-z][a-z:-]*) {2,}/m', $overview, $matches);
        self::assertSame(['init', 'package-manager', 'up', 'down', 'ps', 'run'], array_slice($matches[1], 0, 6));
        self::assertMatchesRegularExpression('/Production\R  build[^\n]+\R  release /', $overview);
        self::assertMatchesRegularExpression('/Other commands\R  maintenance:report +Show a maintenance report/', $overview);
    }

    public function test_command_specific_help_remains_available(): void
    {
        $application = new Application($this->projectRoot);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);

        self::assertSame(0, $tester->run(['command' => 'init', '--help' => true]));
        self::assertStringContainsString('Select services and publish the launcher and Docker files', $tester->getDisplay());
        self::assertStringNotContainsString('Available commands:', $tester->getDisplay());

        self::assertSame(0, $tester->run(['command' => 'help', 'command_name' => 'run']));
        self::assertStringContainsString('Run a command in a temporary development app container', $tester->getDisplay());
        self::assertStringContainsString('php ship run composer install', $tester->getDisplay());
    }

    public function test_it_does_not_crash_when_ship_json_is_malformed(): void
    {
        file_put_contents($this->projectRoot . '/ship.json', '{not valid json');

        $application = new Application($this->projectRoot);

        self::assertTrue($application->has('up'));
    }

    public function test_it_does_not_crash_when_ship_json_lists_a_nonexistent_extension_class(): void
    {
        (new ShipConfig(
            phpVersion: '8.4',
            services: [],
            extensions: ['Nonexistent\\Ship\\Extension'],
        ))->toFile($this->projectRoot . '/ship.json');

        $application = new Application($this->projectRoot);

        self::assertTrue($application->has('up'));
    }

    /**
     * An extension must register into the same registry InitCommand uses.
     */
    public function test_a_valid_service_definition_extension_is_registered_into_init_commands_registry(): void
    {
        (new ShipConfig(
            phpVersion: '8.4',
            services: [],
            extensions: [DatabaseServiceWithoutShell::class],
        ))->toFile($this->projectRoot . '/ship.json');

        $application = new Application($this->projectRoot);

        /** @var InitCommand $init */
        $init = $application->find('init');
        $registry = (new \ReflectionProperty($init, 'registry'))->getValue($init);

        self::assertSame(DatabaseServiceWithoutShell::class, $registry->get('no-shell-db')::class);
    }

    /**
     * Every command receives Application's own registry (asserted as the same object), so
     * extension classes aren't instantiated a second time.
     */
    public function test_up_build_release_and_db_commands_share_applications_own_registry(): void
    {
        $application = new Application($this->projectRoot);

        /** @var InitCommand $init */
        $init = $application->find('init');
        $initRegistry = (new \ReflectionProperty($init, 'registry'))->getValue($init);

        foreach (['up', 'build', 'release', 'db'] as $commandName) {
            $command = $application->find($commandName);
            $registry = (new \ReflectionProperty($command, 'registry'))->getValue($command);

            self::assertSame($initRegistry, $registry, "\"{$commandName}\" does not share Application's registry.");
        }
    }

    /**
     * `ship composer`/`ship npm` and framework proxies must target the app service's configured
     * name (ShipConfig::$serviceNames), not a literal "app".
     */
    public function test_proxy_commands_target_ship_jsons_configured_app_name(): void
    {
        touch($this->projectRoot . '/artisan');
        touch($this->projectRoot . '/composer.json');
        (new ShipConfig(phpVersion: '8.4', services: [], serviceNames: ['app' => 'client-app']))
            ->toFile($this->projectRoot . '/ship.json');

        $application = new Application($this->projectRoot);

        self::assertStringContainsString('"client-app"', $application->find('composer')->getDescription());
        self::assertStringContainsString('"client-app"', $application->find('npm')->getDescription());
        self::assertStringContainsString('"client-app"', $application->find('artisan')->getDescription());
    }

    public function test_no_framework_specific_commands_are_registered_for_a_plain_non_framework_project(): void
    {
        $application = new Application($this->projectRoot);

        self::assertFalse($application->has('artisan'));
        self::assertFalse($application->has('console'));
    }

    public function test_framework_detection_controls_which_new_services_init_offers(): void
    {
        $registry = new \ReflectionProperty(InitCommand::class, 'registry');
        $plain = $registry->getValue((new Application($this->projectRoot))->get('init'));
        $laravelServices = ['dusk', 'reverb', 'octane-swoole', 'octane-roadrunner', 'octane-frankenphp'];

        foreach ([...$laravelServices, 'symfony-frankenphp', 'tempest-frankenphp'] as $service) {
            self::assertFalse($plain->has($service), $service);
        }
        foreach (['selenium', 'centrifugo', 'mercure', 'swoole', 'reactphp', 'roadrunner', 'frankenphp'] as $service) {
            self::assertTrue($plain->has($service), $service);
        }

        touch($this->projectRoot . '/artisan');
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $laravel = $registry->getValue((new Application($this->projectRoot))->get('init'));
        foreach ($laravelServices as $service) {
            self::assertTrue($laravel->has($service), $service);
        }
        self::assertFalse($laravel->has('symfony-frankenphp'));
        self::assertFalse($laravel->has('tempest-frankenphp'));

        unlink($this->projectRoot . '/artisan');
        mkdir($this->projectRoot . '/bin');
        touch($this->projectRoot . '/bin/console');
        $symfony = $registry->getValue((new Application($this->projectRoot))->get('init'));
        self::assertTrue($symfony->has('symfony-frankenphp'));
        self::assertFalse($symfony->has('tempest-frankenphp'));

        unlink($this->projectRoot . '/bin/console');
        touch($this->projectRoot . '/tempest');
        file_put_contents($this->projectRoot . '/composer.json', '{"require":{"tempest/framework":"^3.14"}}');
        $tempest = $registry->getValue((new Application($this->projectRoot))->get('init'));
        self::assertTrue($tempest->has('tempest-frankenphp'));
        self::assertFalse($tempest->has('symfony-frankenphp'));
    }

    public function test_init_preserves_explicit_framework_services_if_detection_fails(): void
    {
        $path = $this->projectRoot . '/ship.json';
        $services = ['runtime' => 'octane-roadrunner', 'testing' => 'dusk'];
        (new ShipConfig(phpVersion: '8.5', services: $services))->toFile($path);

        $init = (new Application($this->projectRoot))->get('init');
        $registry = (new \ReflectionProperty(InitCommand::class, 'registry'))->getValue($init);
        self::assertTrue($registry->has('dusk'));
        self::assertFalse($registry->has('reverb'));
        self::assertFalse($registry->has('octane-swoole'));

        $tester = new CommandTester($init);
        self::assertSame(0, $tester->execute([], ['interactive' => false]));
        self::assertSame($services, ShipConfig::fromFile($path)->services);
        self::assertStringNotContainsString('php artisan dusk:install', $tester->getDisplay());
    }

    public function test_artisan_is_registered_for_a_project_that_looks_like_laravel(): void
    {
        touch($this->projectRoot . '/artisan');
        touch($this->projectRoot . '/composer.json');

        $application = new Application($this->projectRoot);

        self::assertTrue($application->has('artisan'));
        self::assertFalse($application->has('console'));
    }

    public function test_console_is_registered_for_a_project_that_looks_like_symfony(): void
    {
        mkdir($this->projectRoot . '/bin');
        touch($this->projectRoot . '/bin/console');
        touch($this->projectRoot . '/composer.json');

        $application = new Application($this->projectRoot);

        self::assertTrue($application->has('console'));
        self::assertFalse($application->has('artisan'));
    }
}
