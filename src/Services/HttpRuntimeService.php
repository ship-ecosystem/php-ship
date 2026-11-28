<?php

declare(strict_types=1);

namespace Ship\Services;

use Ship\Contracts\ServiceDefinition;
use Ship\Contracts\ShipEnvironment;
use Ship\Docker\DevPortBinding;
use Ship\Docker\Healthchecks;
use Ship\Docker\HttpEntryPoints;

/** Application-owned HTTP servers using Ship's common app image and port mapping. */
final class HttpRuntimeService implements ServiceDefinition
{
    /**
     * @param list<string> $command
     * @param array<string, string> $settings
     */
    private function __construct(
        private readonly string $key,
        private readonly string $label,
        private readonly array $command,
        private readonly array $settings,
        private readonly string $setupHint,
        private readonly bool $frankenPhp = false,
    ) {
    }

    /** @return list<self> */
    public static function standalone(): array
    {
        return [
            new self(
                'swoole',
                'Swoole (standalone)',
                ['php', '${APP_SERVER_SCRIPT:-server.php}'],
                ['APP_SERVER_SCRIPT' => '${APP_SERVER_SCRIPT:-server.php}'],
                'Start your Swoole HTTP server in server.php and listen on APP_LISTEN_HOST and APP_LISTEN_PORT. Set APP_SERVER_SCRIPT to use a different file.',
            ),
            new self(
                'reactphp',
                'ReactPHP',
                ['php', '${APP_SERVER_SCRIPT:-server.php}'],
                ['APP_SERVER_SCRIPT' => '${APP_SERVER_SCRIPT:-server.php}'],
                'Install react/http with `php ship run composer require react/http`. Start your HTTP server in server.php and listen on APP_LISTEN_HOST and APP_LISTEN_PORT. Set APP_SERVER_SCRIPT to use a different file.',
            ),
            new self(
                'roadrunner',
                'RoadRunner (standalone)',
                ['rr', 'serve', '-c', '${ROADRUNNER_CONFIG:-.rr.yaml}'],
                ['ROADRUNNER_CONFIG' => '${ROADRUNNER_CONFIG:-.rr.yaml}'],
                'Configure .rr.yaml with your PHP worker command and an HTTP listener on 0.0.0.0:8000. Set ROADRUNNER_CONFIG to use a different file.',
            ),
            new self(
                'frankenphp',
                'FrankenPHP (standalone)',
                ['frankenphp', 'php-server', '--root', '${FRANKENPHP_DOCUMENT_ROOT:-public}', '--listen', '0.0.0.0:' . HttpEntryPoints::SITE_PORT_APP],
                ['FRANKENPHP_DOCUMENT_ROOT' => '${FRANKENPHP_DOCUMENT_ROOT:-public}'],
                'FrankenPHP serves PHP and static files from public/ in classic mode. Place your web entry point there or set FRANKENPHP_DOCUMENT_ROOT to your public directory.',
                frankenPhp: true,
            ),
        ];
    }

    public static function frankenPhp(string $key, string $label, string $worker, string $setupHint): self
    {
        $workerSetting = '${FRANKENPHP_WORKER:-' . $worker . '}';

        return new self(
            $key,
            $label,
            ['frankenphp', 'run', '--config', '/usr/local/share/ship/frankenphp.Caddyfile', '--adapter', 'caddyfile'],
            ['FRANKENPHP_WORKER' => $workerSetting],
            $setupHint,
            frankenPhp: true,
        );
    }

    public function key(): string
    {
        return $this->key;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function group(): string
    {
        return 'runtime';
    }

    public function setupHint(): string
    {
        return $this->setupHint;
    }

    public function composeFragment(ShipEnvironment $environment, ?string $instanceName = null): array
    {
        $port = HttpEntryPoints::SITE_PORT_APP;

        return [
            'app' => [
                ...($this->frankenPhp ? ['build' => ['dockerfile' => 'docker/ship/Dockerfile.frankenphp']] : []),
                'command' => $this->command,
                'ports' => [DevPortBinding::bind('${APP_PORT:-80}:' . $port, $environment)],
                'healthcheck' => Healthchecks::httpServer($port),
                'environment' => $environment->isDevelopment() ? [] : ['SHIP_RUN_AS' => 'www-data'],
            ],
        ];
    }

    public function environmentVariables(?string $instanceName = null): array
    {
        return [
            'APP_LISTEN_HOST' => '0.0.0.0',
            'APP_LISTEN_PORT' => (string) HttpEntryPoints::SITE_PORT_APP,
            ...$this->settings,
        ];
    }

    public function removes(): array
    {
        return ['webserver'];
    }
}
