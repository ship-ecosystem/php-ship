<?php

declare(strict_types=1);

namespace Ship\Services;

use Ship\Contracts\ServiceDefinition;
use Ship\Contracts\ShipEnvironment;
use Ship\Docker\DevPortBinding;
use Ship\Docker\Healthchecks;

final class OctaneRoadRunnerService implements ServiceDefinition
{
    public function key(): string
    {
        return 'octane-roadrunner';
    }

    public function label(): string
    {
        return 'Octane (RoadRunner)';
    }

    public function group(): string
    {
        return 'runtime';
    }

    // Only one application runtime makes sense per project, so $instanceName is unused.

    public function composeFragment(ShipEnvironment $environment, ?string $instanceName = null): array
    {
        return [
            'app' => [
                'command' => ['sh', '-c', $this->command($environment)],
                // Octane serves HTTP itself: it answers at all (see Healthchecks::httpServer()).
                ...(!$environment->isDevelopment() ? ['healthcheck' => Healthchecks::httpServer(8000)] : []),
                'ports' => [DevPortBinding::bind('${APP_PORT:-80}:8000', $environment)],
                // An Octane server would otherwise run as root in production. See
                // EntrypointScriptBuilder.
                'environment' => $environment->isDevelopment() ? [] : ['SHIP_RUN_AS' => 'www-data'],
            ],
        ];
    }

    /**
     * --watch in dev, decided at container boot -- see OctaneSwooleService::command().
     */
    private function command(ShipEnvironment $environment): string
    {
        // Passing a config explicitly prevents Octane from touching a project file at startup.
        $config = 'rr_config=/usr/local/share/ship/octane-roadrunner.yaml; '
            . 'if [ -f .rr.yaml ]; then rr_config=.rr.yaml; fi; ';
        $start = 'exec php artisan octane:start --server=roadrunner --host=0.0.0.0 --port=8000 --rr-config="$$rr_config"';

        if (!$environment->isDevelopment()) {
            return $config . $start;
        }

        return $config . "if [ -d node_modules/chokidar ]; then {$start} --watch; else {$start}; fi";
    }

    public function environmentVariables(?string $instanceName = null): array
    {
        return ['OCTANE_SERVER' => 'roadrunner'];
    }

    public function removes(): array
    {
        return ['webserver'];
    }
}
