<?php

declare(strict_types=1);

namespace Ship\Frameworks;

use Ship\Contracts\DescribesRelease;
use Ship\Contracts\FrameworkAdapter;
use Ship\Contracts\HidesServiceOptions;
use Ship\Contracts\ProvidesEnvDefaults;
use Ship\Contracts\ProvidesServices;
use Ship\Contracts\ShipEnvironment;
use Ship\Contracts\SuggestsProcesses;
use Ship\Contracts\SuggestsServiceSetup;
use Ship\Services\DuskService;
use Ship\Services\OctaneFrankenPhpService;
use Ship\Services\OctaneRoadRunnerService;
use Ship\Services\OctaneSwooleService;
use Ship\Services\ReverbService;
use Ship\Support\ComposerPackages;

/**
 * Reference FrameworkAdapter implementation.
 */
final class LaravelAdapter implements FrameworkAdapter, DescribesRelease, HidesServiceOptions, ProvidesEnvDefaults, ProvidesServices, SuggestsProcesses, SuggestsServiceSetup
{
    public function detect(string $projectRoot): bool
    {
        return is_file($projectRoot . '/artisan')
            && is_file($projectRoot . '/composer.json');
    }

    public function consoleCommands(): array
    {
        return [
            'artisan' => 'php artisan',
        ];
    }

    public function services(): array
    {
        return [
            new OctaneSwooleService(),
            new OctaneRoadRunnerService(),
            new OctaneFrankenPhpService(),
            new ReverbService(),
            new DuskService(),
        ];
    }

    public function hiddenServiceOptions(string $projectRoot): array
    {
        return ['swoole', 'reactphp', 'roadrunner'];
    }

    public function serviceSetup(string $projectRoot, array $services): array
    {
        $setup = [];
        $octane = self::octaneSetupCommands($projectRoot, $services['runtime'] ?? null);
        if ($octane !== []) {
            $setup[] = [
                'warning' => 'Set up Laravel Octane before running `php ship up`.',
                'beforeUp' => true,
                'steps' => [$octane],
            ];
        }

        if (($services['broadcasting'] ?? null) === 'reverb' && !ReverbService::isConfigured($projectRoot)) {
            $steps = [];
            if (ReverbService::usesReverbDriver($projectRoot)) {
                $steps[] = ReverbService::RESTORE_BOOTSTRAP_DRIVER;
            }
            $steps[] = [ReverbService::INSTALL];
            if (is_dir($projectRoot . '/vendor/laravel/reverb')) {
                $steps[] = 'If credentials are still missing afterward, set the broadcast driver back to log in .env, then run the Reverb installer.';
                $steps[] = [ReverbService::INSTALL_CREDENTIALS];
            }
            $setup[] = [
                'warning' => 'Set up laravel/reverb and its app credentials before running `php ship up`.',
                'beforeUp' => true,
                'steps' => $steps,
            ];
        }

        if (($services['testing'] ?? null) === 'dusk') {
            $setup[] = self::duskSetup($projectRoot);
        }

        return $setup;
    }

    /** @return array{warning?: string, beforeUp: bool, steps: list<string|list<string>>} */
    private static function duskSetup(string $projectRoot): array
    {
        $commands = [];
        if (!is_dir($projectRoot . '/vendor/laravel/dusk')) {
            $commands[] = ComposerPackages::has($projectRoot, 'laravel/dusk')
                ? 'php ship run composer install'
                : 'php ship run composer require --dev laravel/dusk';
        }
        if (!is_file($projectRoot . '/tests/DuskTestCase.php')) {
            $commands[] = 'php ship run php artisan dusk:install';
        }

        return [
            ...($commands !== [] ? ['warning' => 'Set up Laravel Dusk before running browser tests.'] : []),
            'beforeUp' => false,
            'steps' => [
                ...($commands !== [] ? [$commands] : []),
                'In tests/DuskTestCase.php, use DUSK_DRIVER_URL in driver() and skip starting ChromeDriver in prepare() when that variable is set.',
                'After starting the stack with `php ship up`, run `php ship artisan dusk`.',
            ],
        ];
    }

    /** @return list<string> Commands needed before starting the selected Octane runtime. */
    public static function octaneSetupCommands(string $projectRoot, ?string $runtime): array
    {
        $server = match ($runtime) {
            'octane-swoole' => 'swoole',
            'octane-roadrunner' => 'roadrunner',
            'octane-frankenphp' => 'frankenphp',
            default => null,
        };
        if ($server === null || !is_file($projectRoot . '/artisan')) {
            return [];
        }

        $install = "php ship run php artisan octane:install --server={$server}";
        if (!is_dir($projectRoot . '/vendor/laravel/octane')) {
            $composer = ComposerPackages::has($projectRoot, 'laravel/octane')
                ? 'php ship run composer install'
                : 'php ship run composer require laravel/octane';

            return [$composer, $install];
        }

        return is_file($projectRoot . '/config/octane.php') ? [] : [$install];
    }

    /**
     * `optimize` caches config/routes/views using the real env vars, which is why it runs at
     * container boot rather than build time.
     *
     * @return list<string>
     */
    public function releaseCommands(): array
    {
        return ['php artisan optimize'];
    }

    public function frameworkName(): string
    {
        return 'laravel';
    }

    /**
     * Laravel 11+ registers its health route in bootstrap/app.php (`->withRouting(health: '/up')`).
     * The path is read from there: it can be changed, or removed.
     */
    public function healthPath(string $projectRoot): ?string
    {
        $bootstrap = @file_get_contents($projectRoot . '/bootstrap/app.php');

        if ($bootstrap === false || preg_match('/\bhealth\s*:\s*([\'"])(\/[^\'"]*)\1/', $bootstrap, $match) !== 1) {
            return null;
        }

        return $match[2];
    }

    public function siteUrlSetting(): string
    {
        return 'APP_URL';
    }

    /**
     * Without APP_KEY, encryption fails, and with it every request that touches the session or a
     * cookie.
     */
    public function requiredEnv(string $projectRoot): array
    {
        return ['APP_KEY'];
    }

    public function envDefaults(string $projectRoot, ShipEnvironment $environment, string $localUrl, array $current): array
    {
        $development = $environment->isDevelopment();
        $queue = self::configSource($projectRoot, 'queue');
        $broadcasting = self::configSource($projectRoot, 'broadcasting');
        $broadcastKey = str_contains($broadcasting, 'BROADCAST_DRIVER') && !str_contains($broadcasting, 'BROADCAST_CONNECTION')
            ? 'BROADCAST_DRIVER' : 'BROADCAST_CONNECTION';
        $queueDefault = self::envDefault($queue, 'QUEUE_CONNECTION') ?? 'sync';
        $defaults = [
            'APP_NAME' => 'Laravel',
            'APP_ENV' => $development ? 'local' : 'production',
            'APP_KEY' => '',
            'APP_DEBUG' => $development ? 'true' : 'false',
            'APP_URL' => $development ? $localUrl : '',
            'QUEUE_CONNECTION' => $queueDefault,
            $broadcastKey => self::envDefault($broadcasting, $broadcastKey) ?? 'null',
        ];

        $queueKey = match ($current['QUEUE_CONNECTION'] ?? $queueDefault) {
            'database' => 'DB_QUEUE',
            'redis' => 'REDIS_QUEUE',
            default => null,
        };
        if ($queueKey !== null && ($name = self::envDefault($queue, $queueKey)) !== null) {
            $defaults[$queueKey] = $name;
        }
        foreach (['QUEUE_CHANNEL' => $queue, 'BROADCAST_CHANNEL' => $broadcasting] as $key => $source) {
            // These are application-defined. Include a key when the project config reads it.
            if (preg_match('/\benv\s*\(\s*[\'\"]' . $key . '[\'\"]/', $source) === 1) {
                $defaults[$key] = self::envDefault($source, $key) ?? '';
            }
        }

        return $defaults;
    }

    private static function configSource(string $projectRoot, string $file): string
    {
        foreach (['/config/', '/vendor/laravel/framework/config/'] as $directory) {
            $path = $projectRoot . $directory . $file . '.php';
            if (is_file($path)) {
                return @php_strip_whitespace($path);
            }
        }

        return '';
    }

    private static function envDefault(string $source, string $key): ?string
    {
        return preg_match('/\benv\s*\(\s*[\'\"]' . $key . '[\'\"]\s*,\s*([\'\"])([a-zA-Z0-9._-]*)\1\s*\)/', $source, $match) === 1
            ? $match[2] : null;
    }

    /**
     * Horizon when laravel/horizon is installed (checked with `horizon:status`, which exits 0 only
     * while it runs), a plain queue worker otherwise; the scheduler; and Reverb when laravel/reverb
     * is installed but ship's own Reverb service isn't selected (a project that reads Reverb's
     * address at runtime runs it this way). Reverb binds 0.0.0.0:8080 like its own defaults, and
     * answers /up in the versions that define that route.
     */
    public function suggestedProcesses(string $projectRoot, array $services): array
    {
        $processes = ComposerPackages::has($projectRoot, 'laravel/horizon')
            ? ['horizon' => [
                'label' => 'Horizon: runs queued jobs and its dashboard',
                'command' => 'php artisan horizon',
                'healthcheck' => 'php artisan horizon:status',
            ]]
            : ['queue' => [
                'label' => 'Queue worker: runs queued jobs (queue:work)',
                'command' => 'php artisan queue:work',
            ]];

        $processes['scheduler'] = [
            'label' => 'Scheduler: runs scheduled tasks every minute (schedule:work)',
            'command' => 'php artisan schedule:work',
        ];

        if (ComposerPackages::has($projectRoot, 'laravel/reverb') && ($services['broadcasting'] ?? null) !== 'reverb') {
            $factory = (string) @file_get_contents($projectRoot . '/vendor/laravel/reverb/src/Servers/Reverb/Factory.php');
            $processes['reverb'] = [
                'label' => 'Reverb: the WebSocket server, reached through VITE_REVERB_HOST',
                'command' => 'php artisan reverb:start --host=0.0.0.0 --port=8080',
                'http' => [
                    'port' => 8080,
                    'role' => 'websocket',
                    'health' => str_contains($factory, "'/up'") ? '/up' : null,
                    'urlSetting' => 'VITE_REVERB_HOST',
                ],
            ];
        }

        return $processes;
    }
}
