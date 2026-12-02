<?php

declare(strict_types=1);

namespace Ship\Services;

use Ship\Contracts\ProvidesDatabaseShell;
use Ship\Contracts\ServiceDefinition;
use Ship\Contracts\ShipEnvironment;
use Ship\Docker\RequiredEnv;

final class ClickHouseService implements ServiceDefinition, ProvidesDatabaseShell
{
    use SupportsNamedInstances;

    private const CLIENT = 'exec clickhouse-client --host 127.0.0.1 --database "$CLICKHOUSE_DB" --user "$CLICKHOUSE_USER" --password "$CLICKHOUSE_PASSWORD"';

    public function key(): string
    {
        return 'clickhouse';
    }

    public function label(): string
    {
        return 'ClickHouse';
    }

    public function group(): string
    {
        return 'database';
    }

    public function composeFragment(ShipEnvironment $environment, ?string $instanceName = null): array
    {
        $name = $this->composeServiceName($instanceName);
        $prefix = $this->envPrefix($instanceName);
        $connection = $this->environmentVariables($instanceName);

        return [
            $name => [
                'image' => 'clickhouse/clickhouse-server:26.8',
                'expose' => [8123, 9000],
                'environment' => [
                    'CLICKHOUSE_DB' => $connection["{$prefix}CLICKHOUSE_DB"],
                    'CLICKHOUSE_USER' => $connection["{$prefix}CLICKHOUSE_USER"],
                    'CLICKHOUSE_PASSWORD' => RequiredEnv::expr("{$prefix}CLICKHOUSE_PASSWORD", 'ship', $environment),
                ],
                'volumes' => ["ship-{$name}-data:/var/lib/clickhouse"],
                'ulimits' => ['nofile' => ['soft' => 262144, 'hard' => 262144]],
                'healthcheck' => [
                    'test' => ['CMD-SHELL', str_replace('$', '$$', self::CLIENT) . " --query 'SELECT 1'"],
                    'interval' => '5s',
                    'timeout' => '5s',
                    'retries' => 20,
                    'start_period' => '20s',
                ],
            ],
        ];
    }

    public function environmentVariables(?string $instanceName = null): array
    {
        $name = $this->composeServiceName($instanceName);
        $prefix = $this->envPrefix($instanceName);

        return [
            "{$prefix}CLICKHOUSE_DB" => "\${{$prefix}CLICKHOUSE_DB:-analytics}",
            "{$prefix}CLICKHOUSE_HOST" => $name,
            "{$prefix}CLICKHOUSE_HTTP_URL" => "http://{$name}:8123",
            "{$prefix}CLICKHOUSE_PASSWORD" => "\${{$prefix}CLICKHOUSE_PASSWORD:-ship}",
            "{$prefix}CLICKHOUSE_PORT" => '9000',
            "{$prefix}CLICKHOUSE_USER" => "\${{$prefix}CLICKHOUSE_USER:-ship}",
        ];
    }

    public function removes(): array
    {
        return [];
    }

    public function databaseShellCommand(?string $instanceName = null): array
    {
        return [
            'service' => $this->composeServiceName($instanceName),
            'command' => ['sh', '-c', self::CLIENT],
        ];
    }
}
