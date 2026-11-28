<?php

declare(strict_types=1);

namespace Ship\Docker;

use Ship\Contracts\ShipEnvironment;

/**
 * @phpstan-type Port array{service: string, target: string, targetVariable: ?string, protocol: string, host: string, variable: string, mapping: string|array<string, mixed>, legacy: bool}
 */
final class PortPublishing
{
    /**
     * @param array<string, array<string, mixed>> $services
     * @return array<string, Port> selection ID to port definition
     */
    public static function available(array $services, ShipEnvironment $environment): array
    {
        $available = [];
        foreach ($services as $name => $service) {
            foreach ($service['ports'] ?? [] as $mapping) {
                $port = self::fromMapping($name, $mapping, $environment);
                if ($port !== null) {
                    $available[self::id($name, $port['target'], $port['protocol'])] ??= $port;
                }
            }

            foreach ($service['expose'] ?? [] as $target) {
                if ((!is_int($target) && !is_string($target)) || preg_match('/^([1-9][0-9]{0,4})(?:\/(tcp|udp|sctp))?$/D', (string) $target, $parts) !== 1) {
                    continue;
                }
                $port = self::fromMapping($name, $parts[1] . ':' . $target, $environment, legacy: false);
                if ($port !== null) {
                    $available[self::id($name, $port['target'], $port['protocol'])] ??= $port;
                }
            }
        }

        return $available;
    }

    public static function number(string $value): ?int
    {
        if (!ctype_digit($value) || (int) $value < 1 || (int) $value > 65535) {
            return null;
        }

        return (int) $value;
    }

    /** @return array{string, string} A bind address (including its delimiter) and host port. */
    public static function splitHost(string $value): array
    {
        if (preg_match('/^((?:\[[0-9a-fA-F:.]+\]|[0-9.]+):)([0-9]+)$/D', $value, $match) === 1) {
            return [$match[1], $match[2]];
        }

        return ['', $value];
    }

    /**
     * Reserve each free preferred port before shifting collisions, so a fallback never takes an
     * unasked service's preferred port. Existing settings get first choice over new defaults.
     * @param array<string, array{port: int, protocol: string, configured: bool}> $preferences
     * @param array<string, array<int, string>> $claimed
     * @return array<string, int>
     */
    public static function suggest(array $preferences, array $claimed): array
    {
        $configured = array_filter($preferences, static fn (array $preference): bool => $preference['configured']);
        $suggestions = [];
        foreach ($configured + $preferences as $id => ['port' => $port, 'protocol' => $protocol]) {
            if (!isset($claimed[$protocol][$port])) {
                $suggestions[$id] = $port;
                $claimed[$protocol][$port] = $id;
            }
        }

        foreach (array_diff_key($preferences, $suggestions) as $id => ['port' => $port, 'protocol' => $protocol]) {
            $candidate = $port;
            do {
                $candidate = $candidate === 65535 ? 1 : $candidate + 1;
                if ($candidate === $port) {
                    throw new \RuntimeException('No host ports are available for another ' . strtoupper($protocol) . ' mapping.');
                }
            } while (isset($claimed[$protocol][$candidate]));
            $suggestions[$id] = $candidate;
            $claimed[$protocol][$candidate] = $id;
        }

        return $suggestions;
    }

    /** @return ?Port */
    private static function fromMapping(string $service, mixed $mapping, ShipEnvironment $environment, bool $legacy = true): ?array
    {
        if (is_array($mapping)) {
            $target = (string) ($mapping['target'] ?? '');
            $host = (string) ($mapping['published'] ?? '');
            $protocol = $mapping['protocol'] ?? 'tcp';
            if ($environment->isDevelopment()) {
                $mapping['host_ip'] = '127.0.0.1';
            }
        } elseif (is_string($mapping) || is_int($mapping)) {
            // Colons inside Compose expressions and bracketed IPv6 addresses aren't separators.
            $segments = preg_split('/\$\{[^}]*\}(*SKIP)(*F)|\[[^\]]*\](*SKIP)(*F)|:/', (string) $mapping);
            if ($segments === false) {
                return null;
            }
            [$target, $protocol] = array_pad(explode('/', (string) array_pop($segments), 2), 2, 'tcp');
            $host = (string) array_pop($segments);
            $address = $environment->isDevelopment() ? '127.0.0.1:' : (isset($segments[0]) ? $segments[0] . ':' : '');
        } else {
            return null;
        }

        [$defaultTarget, $targetVariable] = self::portSetting($target);
        [$defaultHost, $variable] = self::portSetting($host);
        if (self::number($defaultTarget) === null || !in_array($protocol, ['tcp', 'udp', 'sctp'], true)) {
            return null;
        }

        if ($variable === null) {
            $defaultHost = $host === '' ? $defaultTarget : $host;
            $variable = self::hostVariable($service, $defaultTarget, $protocol);
            $host = '${' . $variable . ':-' . $defaultHost . '}';
        }
        if (is_array($mapping)) {
            $mapping['published'] = $host;
        } else {
            $mapping = $address . $host . ':' . $target . ($protocol === 'tcp' ? '' : '/' . $protocol);
        }

        return [
            'service' => $service,
            'target' => $defaultTarget,
            'targetVariable' => $targetVariable,
            'protocol' => $protocol,
            'host' => $defaultHost,
            'variable' => $variable,
            'mapping' => $mapping,
            'legacy' => $legacy,
        ];
    }

    private static function hostVariable(string $service, string $target, string $protocol): string
    {
        $name = (string) preg_replace('/[^A-Z0-9_]/', '_', strtoupper($service));

        return $name . '_HOST_PORT_' . $target . ($protocol === 'tcp' ? '' : '_' . strtoupper($protocol));
    }

    /** @return array{string, ?string} */
    private static function portSetting(string $value): array
    {
        if (preg_match('/^\$\{([A-Za-z_][A-Za-z0-9_]*):-([^}]*)\}$/D', $value, $match) === 1) {
            return [$match[2], $match[1]];
        }

        return [$value, null];
    }

    private static function id(string $service, string $target, string $protocol): string
    {
        return "{$service}:{$target}" . ($protocol === 'tcp' ? '' : '/' . $protocol);
    }
}
