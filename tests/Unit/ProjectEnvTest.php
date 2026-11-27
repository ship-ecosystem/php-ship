<?php

declare(strict_types=1);

namespace Ship\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ship\Config\ShipConfig;
use Ship\Console\Commands\ConfigTestCommand;
use Ship\Console\Commands\InitCommand;
use Ship\Contracts\ShipEnvironment;
use Ship\Docker\EnvFile;
use Ship\Docker\ProjectEnv;
use Ship\Frameworks\SymfonyAdapter;
use Ship\Frameworks\TempestAdapter;
use Ship\Node\PackageManagerVersions;
use Ship\Services\ServiceRegistry;
use Ship\Support\StubRevision;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The settings the project's services use, added to its env files by `ship init` where missing,
 * and reported by `ship config:test`.
 */
final class ProjectEnvTest extends TestCase
{
    private string $projectRoot;

    protected function setUp(): void
    {
        $this->projectRoot = sys_get_temp_dir() . '/ship-project-env-' . bin2hex(random_bytes(8));
        mkdir($this->projectRoot, recursive: true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectRoot);
    }

    private function registry(): ServiceRegistry
    {
        return new ServiceRegistry(ServiceRegistry::defaults());
    }

    private function read(string $file): string
    {
        return (string) @file_get_contents($this->projectRoot . '/' . $file);
    }

    /**
     * Fixed values as they are, a value that follows the file as its default, one built from
     * others as references the dotenv readers expand.
     */
    public function test_values_are_written_the_way_the_containers_use_them(): void
    {
        $values = ProjectEnv::development(new ShipConfig(phpVersion: '8.4', services: ['database' => 'sqlserver', 'broadcasting' => 'reverb']), $this->registry());

        self::assertSame('sqlserver', $values['DB_HOST']);
        self::assertSame('ShipSecret123', $values['DB_PASSWORD']);
        self::assertSame('sqlsrv://${DB_USERNAME}:${DB_PASSWORD}@sqlserver:1433/${DB_DATABASE}?trust_server_certificate=true', $values['DB_URL']);
        self::assertSame('${REVERB_PORT}', $values['VITE_REVERB_PORT']);

        ProjectEnv::append($this->projectRoot . '/.env', 'test', ['DB_URL' => $values['DB_URL'], 'A' => 'plain']);
        self::assertStringContainsString("DB_URL=\"sqlsrv://\${DB_USERNAME}:\${DB_PASSWORD}@sqlserver:1433/\${DB_DATABASE}?trust_server_certificate=true\"\nA=plain\n", $this->read('.env'));
    }

    /**
     * A key that's only commented out (Laravel's skeleton has `# DB_HOST=127.0.0.1`) is missing.
     */
    public function test_a_commented_out_key_is_missing(): void
    {
        file_put_contents($this->projectRoot . '/.env', "DB_CONNECTION=sqlite\n# DB_HOST=127.0.0.1\n");

        self::assertSame(['DB_HOST'], ProjectEnv::missingFrom($this->projectRoot . '/.env', ['DB_CONNECTION', 'DB_HOST']));
    }

    public function test_centrifugo_port_is_declared_before_the_generated_browser_url(): void
    {
        $config = new ShipConfig(phpVersion: '8.4', services: ['broadcasting' => 'centrifugo']);
        $path = $this->projectRoot . '/.env';
        ProjectEnv::append($path, 'Added by ship init for Centrifugo', ProjectEnv::development($config, $this->registry()));

        $env = EnvFile::parse($path);
        self::assertSame('8001', $env['CENTRIFUGO_PORT']);
        self::assertSame('ws://localhost:${CENTRIFUGO_PORT}/connection/websocket', $env['VITE_CENTRIFUGO_URL']);
        self::assertLessThan(strpos($this->read('.env'), 'VITE_CENTRIFUGO_URL='), strpos($this->read('.env'), 'CENTRIFUGO_PORT='));
    }

    private function init(bool $decorated = false, bool $interactive = true): CommandTester
    {
        $tester = new CommandTester(new InitCommand($this->projectRoot, $this->registry(), new PackageManagerVersions(static fn (string $url): ?string => null)));
        // PostgreSQL and Redis, no instances or processes, default service names and other settings.
        $tester->setInputs(['', 'Database,Cache', 'PostgreSQL', 'Redis', 'no', 'no']);
        $tester->execute([], ['decorated' => $decorated, 'interactive' => $interactive]);

        return $tester;
    }

    /**
     * Only missing keys are added, at the end, under a comment; existing values stay, and a
     * conflicting fixed value is pointed out, not changed.
     */
    public function test_init_adds_what_is_missing_and_changes_nothing(): void
    {
        file_put_contents($this->projectRoot . '/.env', "APP_KEY=base64:abc\nDB_CONNECTION=sqlite\n# DB_HOST=127.0.0.1\nDB_PASSWORD=mine\n");

        $tester = $this->init(decorated: true);

        $env = EnvFile::parse($this->projectRoot . '/.env');
        self::assertSame('sqlite', $env['DB_CONNECTION']);
        self::assertSame('mine', $env['DB_PASSWORD']);
        self::assertSame('postgres', $env['DB_HOST']);
        self::assertSame('redis', $env['REDIS_HOST']);
        self::assertStringStartsWith("APP_KEY=base64:abc\nDB_CONNECTION=sqlite\n# DB_HOST=127.0.0.1\nDB_PASSWORD=mine\n\n# Added by ship init for PostgreSQL, Redis\n", $this->read('.env'));
        $display = $tester->getDisplay();
        self::assertStringContainsString("\n.env\n", $display);
        self::assertStringContainsString("\n.env.example\n", $display);
        self::assertStringContainsString("\n.env.production\n", $display);
        self::assertSame(3, substr_count($display, 'Current value'));
        self::assertSame(3, substr_count($display, 'Description'));
        self::assertStringContainsString("\e[36mPostgreSQL", $display);
        self::assertStringNotContainsString("\e[32mDB_HOST", $display);
        self::assertMatchesRegularExpression('/DB_HOST\s+postgres\s+\x1b\[36mPostgreSQL[^\n]+Added/', $display);
        self::assertStringContainsString('DB_CONNECTION *', $display);
        self::assertStringContainsString('sqlite', $display);
        self::assertStringContainsString('Inside Ship containers, the generated Compose values take priority for settings marked *.', $display);
        self::assertStringNotContainsString('mine', $display);
        self::assertStringNotContainsString('base64:abc', $display);
        self::assertStringNotContainsString('(empty)', $display);
        self::assertMatchesRegularExpression('/APP_KEY\s+\*{6}\s*$/m', $display);

        // .env.example didn't exist: created with every key.
        $example = EnvFile::parse($this->projectRoot . '/.env.example');
        self::assertSame('pgsql', $example['DB_CONNECTION']);
        self::assertSame('', $example['DB_PASSWORD']);
        self::assertSame('', $example['APP_KEY']);

        $production = EnvFile::parse($this->projectRoot . '/.env.production');
        self::assertEqualsCanonicalizing(array_keys($env), array_keys($production));
        self::assertSame('postgres', $production['DB_HOST']);
        self::assertSame('pgsql', $production['DB_CONNECTION']);
        self::assertSame('', $production['DB_PASSWORD']);
        self::assertSame('', $production['APP_KEY']);
    }

    public function test_init_retires_the_old_generated_port_and_url_when_centrifugo_is_deselected(): void
    {
        $url = 'VITE_CENTRIFUGO_URL="ws://localhost:${CENTRIFUGO_PORT}/connection/websocket"';
        file_put_contents($this->projectRoot . '/.env', "# Added by ship init for Centrifugo\nCENTRIFUGO_URL=http://centrifugo:8000\n{$url}\n");
        file_put_contents($this->projectRoot . '/.env.example', "# Added by ship init for Centrifugo\nCENTRIFUGO_PORT=8001\n{$url}\n");

        $tester = $this->init();

        foreach (['.env', '.env.example'] as $file) {
            self::assertStringNotContainsString('CENTRIFUGO_PORT', $this->read($file));
            self::assertStringNotContainsString('VITE_CENTRIFUGO_URL', $this->read($file));
        }
        self::assertStringNotContainsString('CENTRIFUGO_PORT', $tester->getDisplay());
    }

    public function test_the_legacy_port_is_repaired_when_selected_and_custom_settings_are_preserved(): void
    {
        $path = $this->projectRoot . '/.env.example';
        $url = 'VITE_CENTRIFUGO_URL="ws://localhost:${CENTRIFUGO_PORT}/connection/websocket"';
        file_put_contents($path, "# Added by ship init for Centrifugo\n{$url}\n");

        ProjectEnv::syncCentrifugoDefaults($path, selected: true);
        self::assertSame(['CENTRIFUGO_PORT', 'VITE_CENTRIFUGO_URL'], array_keys(EnvFile::parse($path)));

        file_put_contents($path, str_replace($url, 'VITE_CENTRIFUGO_URL=wss://example.test/socket', $this->read('.env.example')));
        ProjectEnv::syncCentrifugoDefaults($path, selected: false);
        self::assertSame(['VITE_CENTRIFUGO_URL' => 'wss://example.test/socket'], EnvFile::parse($path));

        $custom = "CENTRIFUGO_PORT=9001\n{$url}\n";
        file_put_contents($path, $custom);
        ProjectEnv::syncCentrifugoDefaults($path, selected: false);
        self::assertSame($custom, $this->read('.env.example'));
    }

    public function test_templates_keep_existing_values_and_group_settings_by_key(): void
    {
        file_put_contents($this->projectRoot . '/.env', "FEATURE_FLAG=0\nAPP_SECRET=only-local\nOPTIONAL_EMPTY=\n");
        file_put_contents($this->projectRoot . '/.env.example', "Z_LOCAL=keep\r\nDB_HOST=custom-db\r\n");
        file_put_contents($this->projectRoot . '/.env.production', "Z_LOCAL=keep\nDB_PASSWORD=production-value\nAPP_ENV=production\n");

        $tester = $this->init();

        $example = EnvFile::parse($this->projectRoot . '/.env.example');
        self::assertSame([
            'APP_PORT', 'APP_SECRET',
            'DB_CONNECTION', 'DB_DATABASE', 'DB_HOST', 'DB_PASSWORD', 'DB_PORT', 'DB_USERNAME',
            'CACHE_STORE', 'REDIS_HOST', 'REDIS_PORT', 'REDIS_URL', 'SESSION_DRIVER',
            'FEATURE_FLAG', 'OPTIONAL_EMPTY', 'Z_LOCAL',
        ], array_keys($example));
        self::assertSame('custom-db', $example['DB_HOST']);
        self::assertSame('redis', $example['REDIS_HOST']);
        self::assertSame('', $example['APP_SECRET']);
        self::assertSame('', $example['FEATURE_FLAG']);
        self::assertStringNotContainsString("\n", str_replace("\r\n", '', $this->read('.env.example')));
        self::assertStringContainsString("DB_USERNAME=app\r\n\r\nCACHE_STORE=redis", $this->read('.env.example'));
        $production = EnvFile::parse($this->projectRoot . '/.env.production');
        self::assertSame(['APP_ENV', 'APP_PORT', 'APP_SECRET'], array_slice(array_keys($production), 0, 3));
        self::assertSame('production', $production['APP_ENV']);
        self::assertSame('production-value', $production['DB_PASSWORD']);
        self::assertSame('keep', $production['Z_LOCAL']);
        self::assertSame('', $production['FEATURE_FLAG']);
        self::assertSame('', $production['APP_SECRET']);
        self::assertArrayNotHasKey('OPTIONAL_EMPTY', $production);
        self::assertStringNotContainsString('production-value', $tester->getDisplay());
    }

    public function test_laravel_defaults_follow_project_config_and_the_effective_dev_port(): void
    {
        touch($this->projectRoot . '/artisan');
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        (new ShipConfig(phpVersion: '8.4', services: []))->toFile($this->projectRoot . '/ship.json');
        file_put_contents($this->projectRoot . '/.env', "APP_NAME=Custom\nAPP_PORT=8081\n");
        mkdir($this->projectRoot . '/config');
        file_put_contents($this->projectRoot . '/config/queue.php', "<?php\nreturn [env('QUEUE_CONNECTION', 'redis'), env('REDIS_QUEUE', 'default'), env('QUEUE_CHANNEL', 'jobs')];\n");
        file_put_contents($this->projectRoot . '/config/broadcasting.php', "<?php\nreturn [env('BROADCAST_CONNECTION', 'log'), env('BROADCAST_CHANNEL', 'events')];\n");

        $tester = $this->init(interactive: false);
        $development = EnvFile::parse($this->projectRoot . '/.env');
        $example = EnvFile::parse($this->projectRoot . '/.env.example');
        $production = EnvFile::parse($this->projectRoot . '/.env.production');

        self::assertSame('Custom', $development['APP_NAME']);
        self::assertSame('http://localhost:8081', $development['APP_URL']);
        self::assertSame('local', $development['APP_ENV']);
        self::assertSame('redis', $development['QUEUE_CONNECTION']);
        self::assertSame('default', $development['REDIS_QUEUE']);
        self::assertSame('jobs', $development['QUEUE_CHANNEL']);
        self::assertSame('events', $development['BROADCAST_CHANNEL']);
        self::assertSame('log', $development['BROADCAST_CONNECTION']);
        self::assertSame('', $development['APP_KEY']);
        self::assertStringContainsString('php artisan key:generate', $tester->getDisplay());
        self::assertSame('80', $example['APP_PORT']);
        self::assertSame('http://localhost', $example['APP_URL']);
        self::assertSame('production', $production['APP_ENV']);
        self::assertSame('false', $production['APP_DEBUG']);
        self::assertSame('', $production['APP_URL']);
        self::assertSame('', $production['APP_KEY']);
    }

    public function test_symfony_and_tempest_get_their_own_environment_defaults(): void
    {
        $symfony = $this->projectRoot . '/symfony';
        mkdir($symfony . '/config/packages', recursive: true);
        file_put_contents($symfony . '/config/packages/messenger.yaml', 'dsn: "%env(MESSENGER_TRANSPORT_DSN)%"');
        $symfonyAdapter = new SymfonyAdapter();
        self::assertSame([
            'APP_ENV' => 'prod', 'APP_DEBUG' => '0', 'APP_SECRET' => '', 'MESSENGER_TRANSPORT_DSN' => '',
        ], $symfonyAdapter->envDefaults($symfony, ShipEnvironment::Production, 'http://localhost', []));

        $tempest = new TempestAdapter();
        self::assertSame([
            'ENVIRONMENT' => 'local', 'BASE_URI' => 'http://localhost:8000', 'SIGNING_KEY' => '',
        ], $tempest->envDefaults($this->projectRoot, ShipEnvironment::Development, 'http://localhost:8000', []));
        self::assertSame('production', $tempest->envDefaults($this->projectRoot, ShipEnvironment::Production, 'http://localhost:8000', [])['ENVIRONMENT']);
    }

    public function test_application_ports_follow_the_selected_runtime(): void
    {
        $nginx = new ShipConfig(phpVersion: '8.4', services: []);
        $octane = new ShipConfig(phpVersion: '8.4', services: ['runtime' => 'octane-frankenphp']);

        self::assertSame(['APP_PORT' => '80'], ProjectEnv::applicationPorts($nginx, $this->registry(), $this->projectRoot));
        self::assertSame(['APP_PORT' => '8000', 'APP_HTTPS_PORT' => '8443'], ProjectEnv::applicationPorts($octane, $this->registry(), $this->projectRoot));
    }

    public function test_descriptions_use_selected_services_and_named_instances_in_each_environment(): void
    {
        $config = new ShipConfig(
            phpVersion: '8.4',
            services: ['database' => 'sqlserver', 'mail' => 'mailpit', 'broadcasting' => 'reverb'],
            additionalServices: [['group' => 'database', 'service' => 'postgres', 'name' => 'analytics']],
        );
        $dev = ProjectEnv::serviceDescriptions($config, $this->registry(), ShipEnvironment::Development);
        $prod = ProjectEnv::serviceDescriptions($config, $this->registry(), ShipEnvironment::Production);

        self::assertSame('SQL Server', $prod['DB_ROOT_PASSWORD']);
        self::assertSame('PostgreSQL (analytics)', $dev['ANALYTICS_DB_HOST']);
        self::assertSame('Mailpit (local mail capture)', $dev['MAILPIT_WEB_PORT']);
        self::assertArrayNotHasKey('MAIL_HOST', $prod);
        self::assertArrayNotHasKey('CENTRIFUGO_PORT', $dev);

        $values = ProjectEnv::production(
            ['VITE_REVERB_HOST' => 'localhost', 'DB_HOST' => 'sqlserver'],
            ProjectEnv::fixed($config, $this->registry(), ShipEnvironment::Production),
            ['DB_ROOT_PASSWORD'],
        );
        self::assertSame(['VITE_REVERB_HOST' => '', 'DB_HOST' => 'sqlserver', 'DB_ROOT_PASSWORD' => ''], $values);
    }

    public function test_init_excludes_development_tool_settings_from_production(): void
    {
        touch($this->projectRoot . '/artisan');
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        (new ShipConfig(phpVersion: '8.4', services: ['testing' => 'dusk', 'mail' => 'mailpit', 'cache' => 'redis']))->toFile($this->projectRoot . '/ship.json');
        file_put_contents($this->projectRoot . '/.env', "PLAYWRIGHT_BASE_URL=http://localhost\nCYPRESS_INSTALL_BINARY=0\nMAILPIT_WEB_PORT=8025\nAPP_FLAG=1\n");
        file_put_contents($this->projectRoot . '/.env.production', "# Production SMTP\nMAIL_HOST=smtp.example.test\nMAIL_PORT=587\nMAIL_ENCRYPTION=\n\nAPP_URL=https://example.test\nDUSK_DRIVER_URL=http://selenium:4444/wd/hub\nSELENIUM_REMOTE_URL=\nCYPRESS_BASE_URL=\n");

        $this->init(interactive: false);

        $dev = EnvFile::parse($this->projectRoot . '/.env');
        $example = EnvFile::parse($this->projectRoot . '/.env.example');
        $prod = EnvFile::parse($this->projectRoot . '/.env.production');
        foreach (['DUSK_DRIVER_URL', 'SELENIUM_REMOTE_URL', 'PLAYWRIGHT_BASE_URL', 'CYPRESS_INSTALL_BINARY', 'CYPRESS_BASE_URL', 'MAILPIT_WEB_PORT', 'MAIL_ENCRYPTION'] as $key) {
            self::assertArrayNotHasKey($key, $prod);
        }
        self::assertSame('http://selenium:4444/wd/hub', $dev['DUSK_DRIVER_URL']);
        self::assertSame('http://selenium:4444/wd/hub', $example['SELENIUM_REMOTE_URL']);
        self::assertSame('https://example.test', $prod['APP_URL']);
        self::assertSame('smtp.example.test', $prod['MAIL_HOST']);
        self::assertSame('587', $prod['MAIL_PORT']);
        self::assertSame('redis', $prod['REDIS_HOST']);
        self::assertSame('', $prod['APP_FLAG']);

        $before = $this->read('.env.production');
        $this->init(interactive: false);
        self::assertSame($before, $this->read('.env.production'));
    }

    public function test_host_defaults_follow_renamed_services(): void
    {
        $config = new ShipConfig(phpVersion: '8.4', services: ['database' => 'postgres', 'cache' => 'redis'], serviceNames: ['postgres' => 'demo-db', 'redis' => 'demo-cache']);
        $defaultSettings = ProjectEnv::development($config, $this->registry());

        self::assertSame('demo-db', $defaultSettings['DB_HOST']);
        self::assertSame('redis://demo-cache:6379/0', $defaultSettings['REDIS_URL']);
        self::assertSame('redis', $defaultSettings['CACHE_STORE']);
    }

    public function test_re_running_init_adds_nothing_twice(): void
    {
        $this->init();
        $before = [$this->read('.env'), $this->read('.env.example'), $this->read('.env.production')];

        $tester = $this->init();

        self::assertSame($before, [$this->read('.env'), $this->read('.env.example'), $this->read('.env.production')]);
        self::assertSame(1, substr_count($this->read('.env'), '# Added by ship init'));
        self::assertStringNotContainsString('Status', $tester->getDisplay());
        self::assertSame(3, substr_count($tester->getDisplay(), 'Description'));
    }

    /**
     * Without a .env, it's .env.example's copy, as a framework's own setup would make it.
     */
    public function test_a_missing_env_is_created_from_the_example(): void
    {
        file_put_contents($this->projectRoot . '/.env.example', "APP_NAME=Demo\n");

        $this->init();

        self::assertSame('Demo', EnvFile::parse($this->projectRoot . '/.env.example')['APP_NAME']);
        self::assertSame('', EnvFile::parse($this->projectRoot . '/.env.example')['DB_PASSWORD']);
        self::assertSame('secret', EnvFile::parse($this->projectRoot . '/.env')['DB_PASSWORD']);
        self::assertStringStartsWith("APP_NAME=Demo\n\n# Added by ship init", $this->read('.env'));
    }

    /**
     * Warnings, not problems: a CI run without the env files still passes on them.
     */
    public function test_config_test_warns_about_missing_and_conflicting_settings(): void
    {
        (new ShipConfig(phpVersion: '8.4', services: ['database' => 'postgres']))->toFile($this->projectRoot . '/ship.json');
        file_put_contents($this->projectRoot . '/.env', "DB_CONNECTION=sqlite\n");
        file_put_contents($this->projectRoot . '/.env.production', "DB_PASSWORD=real\n");
        // Published files of the current revision, so only the env files are in question.
        mkdir($this->projectRoot . '/ship');
        file_put_contents($this->projectRoot . '/ship/.stub-revision', StubRevision::REQUIRED . "\n");

        $tester = new CommandTester(new ConfigTestCommand($this->projectRoot, $this->registry()));
        $exitCode = $tester->execute([]);
        $display = $tester->getDisplay();

        self::assertStringContainsString(".env doesn't set DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD", $display);
        self::assertStringContainsString('.env.example doesn\'t set DB_CONNECTION', $display);
        self::assertStringContainsString('.env sets DB_CONNECTION=sqlite, but ship\'s containers use DB_CONNECTION=pgsql', $display);
        self::assertStringNotContainsString('problem found', $display);
        self::assertSame(0, $exitCode);
    }
}
