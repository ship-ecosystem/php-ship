<?php

declare(strict_types=1);

namespace Ship\Docker;

use Ship\Contracts\ShipEnvironment;

/**
 * @phpstan-type Port array{service: string, target: string, targetVariable: ?string, protocol: string, host: string, variable: ?string, mapping: string|array<string, mixed>, legacy: bool}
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
                $variable = (string) preg_replace('/[^A-Z0-9_]/', '_', strtoupper($name)) . '_HOST_PORT_' . $parts[1];
                $mapping = '${' . $variable . ':-' . $parts[1] . '}:' . $target;
                $port = self::fromMapping($name, $mapping, $environment, legacy: false);
                if ($port !== null) {
                    $available[self::id($name, $port['target'], $port['protocol'])] ??= $port;
                }
            }
        }

        return $available;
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
            $mapping = $address . $host . ':' . $target . ($protocol === 'tcp' ? '' : '/' . $protocol);
        } else {
            return null;
        }

        [$defaultTarget, $targetVariable] = self::portSetting($target);
        [$defaultHost, $variable] = self::portSetting($host);
        if (!ctype_digit($defaultTarget) || (int) $defaultTarget < 1 || (int) $defaultTarget > 65535
            || !in_array($protocol, ['tcp', 'udp', 'sctp'], true)) {
            return null;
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
