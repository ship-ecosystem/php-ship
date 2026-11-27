<?php

declare(strict_types=1);

namespace Ship\Docker;

use Ship\Config\ShipConfig;
use Ship\Contracts\ConfigAwareService;
use Ship\Contracts\DescribesRelease;
use Ship\Contracts\FrameworkAdapter;
use Ship\Contracts\NeedsAppUrl;
use Ship\Contracts\ProvidesEnvDefaults;
use Ship\Contracts\ServiceDefinition;
use Ship\Contracts\ShipEnvironment;
use Ship\Frameworks\Frameworks;
use Ship\Services\ServiceRegistry;

/**
 * The settings the project's services use, kept visible in its env files (`ship init` adds what's
 * missing; `ship config:test` reports it):
 *
 * - .env: the selected services' development defaults, including any references they need.
 * - .env.example: the development keys, with safe defaults supplied by Ship.
 * - .env.production: populated development keys plus release requirements, with known production
 *   defaults where available.
 *
 * Existing values are kept. A key that's only commented out counts as missing.
 */
final class ProjectEnv
{
    private const GENERATED_CENTRIFUGO_PORT = 'CENTRIFUGO_PORT=8001';
    private const GENERATED_CENTRIFUGO_URL = 'VITE_CENTRIFUGO_URL="ws://localhost:${CENTRIFUGO_PORT}/connection/websocket"';
    private const GENERATED_MARKER = ' # Added by ship init';

    /** These application settings can still be configured independently of Dusk and Mailpit. */
    private const SHARED_DEVELOPMENT_KEYS = ['APP_URL', 'MAIL_HOST', 'MAIL_PORT', 'MAIL_ENCRYPTION'];

    /**
     * The development settings: key => the value to write.
     *
     * @return array<string, string>
     */
    public static function development(ShipConfig $config, ServiceRegistry $registry): array
    {
        $values = [];
        $variables = self::environmentVariables($config, $registry, ShipEnvironment::Development);

        foreach ($variables as $key => $expression) {
            // A compound value can refer to a Compose setting that otherwise lives only in
            // the model, such as CENTRIFUGO_PORT. Declare its default before the dotenv reference.
            preg_match_all('/\$\{([A-Za-z_][A-Za-z0-9_]*):-([^}]*)\}/', $expression, $references, PREG_SET_ORDER);
            foreach ($references as [, $reference, $default]) {
                if (!isset($variables[$reference])) {
                    $values[$reference] ??= $default;
                }
            }
            $values[$key] = self::render($key, $expression);
        }

        return $values;
    }

    /** @return array<string, string> Published application ports from the selected runtime. */
    public static function applicationPorts(ShipConfig $config, ServiceRegistry $registry, string $projectRoot): array
    {
        $compose = (new ComposeFileBuilder($registry))->build($config, ShipEnvironment::Development, projectRoot: $projectRoot);
        preg_match_all('/\$\{(APP_(?:HTTPS_)?PORT):-([0-9]+)\}/', $compose, $matches, PREG_SET_ORDER);

        return array_column($matches, 2, 1);
    }

    /**
     * @param list<FrameworkAdapter> $frameworks
     * @param array<string, string> $ports
     * @param array<string, string> $current
     * @return array{values: array<string, string>, descriptions: array<string, string>}
     */
    public static function applicationSettings(string $projectRoot, array $frameworks, ShipEnvironment $environment, array $ports, array $current): array
    {
        $port = filter_var($current['APP_PORT'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $port = $port === false ? (int) ($ports['APP_PORT'] ?? '80') : $port;
        $url = $port === 80 ? 'http://localhost' : "http://localhost:{$port}";
        $values = $ports;
        $descriptions = array_fill_keys(array_keys($ports), 'Ship');

        foreach ($frameworks as $framework) {
            if (!$framework instanceof ProvidesEnvDefaults) {
                continue;
            }
            $settings = $framework->envDefaults($projectRoot, $environment, $url, $current);
            $label = $framework instanceof DescribesRelease ? ucfirst($framework->frameworkName()) : 'Framework';
            $values += $settings;
            $descriptions += array_fill_keys(array_keys($settings), $label);
        }

        return ['values' => $values, 'descriptions' => $descriptions];
    }

    /** Repair or retire only Ship's generated port and browser URL. */
    public static function syncCentrifugoDefaults(string $path, bool $selected): void
    {
        if (!is_file($path)) {
            return;
        }

        $contents = (string) file_get_contents($path);
        $lines = explode("\n", $contents);
        $urls = [];
        $ports = [];
        $generatedBlock = false;
        foreach ($lines as $index => $line) {
            $line = rtrim($line, "\r");
            if (preg_match('/^[A-Z][A-Z0-9_]*=/', $line) !== 1) {
                $generatedBlock = str_starts_with($line, '# Added by ship init for ');
                continue;
            }
            $marked = str_ends_with($line, self::GENERATED_MARKER);
            if (!$generatedBlock && !$marked) {
                continue;
            }
            $assignment = $marked ? substr($line, 0, -strlen(self::GENERATED_MARKER)) : $line;
            if ($assignment === self::GENERATED_CENTRIFUGO_URL) {
                $urls[] = $index;
            } elseif ($assignment === self::GENERATED_CENTRIFUGO_PORT) {
                $ports[] = $index;
            } else {
                continue;
            }
            if ($selected) {
                $lines[$index] = $assignment . self::GENERATED_MARKER . (str_ends_with($lines[$index], "\r") ? "\r" : '');
            }
        }

        if ($selected && $urls !== [] && self::missingFrom($path, ['CENTRIFUGO_PORT']) !== []) {
            $ending = str_ends_with($lines[$urls[0]], "\r") ? "\r" : '';
            array_splice($lines, $urls[0], 0, [self::GENERATED_CENTRIFUGO_PORT . self::GENERATED_MARKER . $ending]);
        }
        if (!$selected) {
            foreach ($urls as $index) {
                unset($lines[$index]);
            }
            // A project's custom URL may still use the old default port.
            if (preg_match('/^\h*[^#\s][^\r\n]*\$\{?CENTRIFUGO_PORT\b/m', implode("\n", $lines)) !== 1) {
                foreach ($ports as $index) {
                    unset($lines[$index]);
                }
            }
        }

        $updated = implode("\n", $lines);
        if ($updated !== $contents) {
            file_put_contents($path, $updated);
        }
    }

    /**
     * @param array<string, string> $current
     * @param array<string, string> $defaults
     * @return array<string, string>
     */
    public static function example(array $current, array $defaults): array
    {
        // Keep project-specific values in .env. Use only Ship's safe defaults in the template.
        $settings = array_fill_keys(array_keys($current), '');
        foreach ($defaults as $key => $value) {
            $settings[$key] = self::containsCredentials($key, $value) ? '' : $value;
        }

        return $settings;
    }

    /**
     * @param array<string, string> $current
     * @param array<string, string> $fixed
     * @param list<string> $required
     * @param array<string, string> $application
     * @return array<string, string>
     */
    public static function production(array $current, array $fixed, array $required, array $application = []): array
    {
        $populated = array_filter($current, static fn (string $value): bool => $value !== '');
        // Vite reads this file during the build. The browser needs the deployment's public URL.
        $defaults = array_filter(
            array_intersect_key($fixed, $populated),
            static fn (string $key): bool => !str_starts_with($key, 'VITE_'),
            ARRAY_FILTER_USE_KEY,
        );

        $requiredValues = array_fill_keys($required, '');

        return array_replace(
            self::example($populated, []),
            $requiredValues,
            self::example([], array_diff_key($defaults, $requiredValues) + $application),
        );
    }

    /**
     * System-specific keys for Ship's development-only tools, including tools since deselected.
     * @return array<string, true>
     */
    public static function developmentToolKeys(): array
    {
        $keys = [];
        foreach (ServiceRegistry::defaults() as $service) {
            if ($service->composeFragment(ShipEnvironment::Production) !== []) {
                continue;
            }
            $keys += self::serviceKeys($service, null, $service->composeFragment(ShipEnvironment::Development));
        }

        return array_diff_key($keys, array_fill_keys(self::SHARED_DEVELOPMENT_KEYS, true));
    }

    /**
     * @param array<string, string> $services
     * @return \Closure(string): string
     */
    public static function sections(array $services): \Closure
    {
        $servicePrefixes = [];
        $serviceSections = [];
        foreach ($services as $key => $label) {
            if (str_contains($key, '_') && !str_starts_with($key, 'VITE_')) {
                $prefix = explode('_', $key, 2)[0];
                $servicePrefixes[$prefix][$label] = true;
                if (($section = self::prioritySection($key)) !== null && $prefix !== 'APP') {
                    $serviceSections[$label] ??= $section;
                }
            }
        }
        $unambiguous = array_filter($servicePrefixes, static fn (array $labels): bool => count($labels) === 1);
        $prefixLabels = array_map(static fn (array $labels): string => array_key_first($labels), $unambiguous);

        return static function (string $key) use ($services, $prefixLabels, $serviceSections): string {
            [$prefix] = explode('_', $key, 2);
            $label = $services[$key] ?? $prefixLabels[$prefix] ?? null;

            return self::prioritySection($key) ?? ($label === null ? '5 ' . $prefix : ($serviceSections[$label] ?? '4 ' . $label));
        };
    }

    private static function prioritySection(string $key): ?string
    {
        [$prefix] = explode('_', $key, 2);

        return match (true) {
            $prefix === 'APP' || in_array($key, ['ENVIRONMENT', 'BASE_URI', 'SIGNING_KEY'], true) => '0 Application',
            in_array($prefix, ['OCTANE', 'PHP', 'SHIP'], true) => '1 Runtime',
            in_array($prefix, ['DB', 'DATABASE', 'MONGODB', 'MSSQL'], true) => '2 Database',
            in_array($prefix, ['CACHE', 'REDIS', 'VALKEY', 'MEMCACHED'], true) => '3 Cache',
            default => null,
        };
    }

    /** @return array<string, string> Environment key => names of the selected services that use it. */
    public static function serviceDescriptions(ShipConfig $config, ServiceRegistry $registry, ShipEnvironment $environment): array
    {
        $descriptions = [];
        foreach (self::selectedServices($config, $registry) as [$service, $instanceName]) {
            $fragment = $service->composeFragment($environment, $instanceName);
            if ($fragment === []) {
                continue;
            }

            $label = $service->label();
            if ($instanceName !== null) {
                $label .= " ({$instanceName})";
            }
            foreach (array_keys(self::serviceKeys($service, $instanceName, $fragment)) as $key) {
                $descriptions[$key][$label] = true;
            }
        }

        return array_map(static fn (array $labels): string => implode(', ', array_keys($labels)), $descriptions);
    }

    /**
     * @param array<string, array<string, mixed>> $fragment
     * @return array<string, true>
     */
    private static function serviceKeys(ServiceDefinition $service, ?string $instanceName, array $fragment): array
    {
        $variables = $service->environmentVariables($instanceName);
        $keys = array_fill_keys(array_keys($variables), true);
        if ($service instanceof NeedsAppUrl) {
            $keys += array_fill_keys($service->appUrlVariables(), true);
        }
        // Include Compose references such as host ports and server-only credentials.
        $addReferences = static function (mixed $value) use (&$keys): void {
            if (is_string($value)) {
                preg_match_all('/(?<!\$)\$\{([A-Za-z_][A-Za-z0-9_]*)/', $value, $matches);
                $keys += array_fill_keys($matches[1], true);
            }
        };
        array_walk($variables, $addReferences);
        array_walk_recursive($fragment, $addReferences);

        return $keys;
    }

    public static function containsCredentials(string $key, string $value): bool
    {
        return preg_match('/(?:^|_)(?:KEY|PASSWORD|PASSWD|PWD|PASS|SECRET|TOKEN|CREDENTIALS?|AUTH|DSN)(?:_|$)/i', $key) === 1
            || preg_match('~://[^/?#]+@|[?&](?:token|secret|password|api[_-]?key)=~i', $value) === 1;
    }

    /**
     * The settings ship fixes for the containers whatever the env files say (DB_HOST=postgres):
     * key => value.
     *
     * @return array<string, string>
     */
    public static function fixed(ShipConfig $config, ServiceRegistry $registry, ShipEnvironment $environment = ShipEnvironment::Development): array
    {
        return array_filter(
            self::environmentVariables($config, $registry, $environment),
            static fn (string $expression): bool => !str_contains($expression, '${'),
        );
    }

    /**
     * The settings a release refuses to run without: what the production compose file requires
     * (see RequiredEnv) and what the framework does (see DescribesRelease).
     *
     * @param list<FrameworkAdapter> $extensionAdapters
     * @return list<string>
     */
    public static function productionRequired(ShipConfig $config, ServiceRegistry $registry, string $projectRoot, array $extensionAdapters = []): array
    {
        $required = RequiredEnv::requiredIn((new ComposeFileBuilder($registry))->build($config, ShipEnvironment::Production, projectRoot: $projectRoot));

        foreach (Frameworks::detected($projectRoot, $extensionAdapters) as $adapter) {
            if ($adapter instanceof DescribesRelease) {
                $required = [...$required, ...$adapter->requiredEnv($projectRoot)];
                break;
            }
        }

        return array_values(array_unique($required));
    }

    /**
     * The keys of $keys that $path doesn't set (a commented-out key doesn't count).
     *
     * @param list<string> $keys
     * @return list<string>
     */
    public static function missingFrom(string $path, array $keys): array
    {
        $present = EnvFile::parse($path);

        return array_values(array_filter($keys, static fn (string $key): bool => !array_key_exists($key, $present)));
    }

    /**
     * Where $path gives a fixed setting another value: key => [the file's, ship's].
     *
     * @param array<string, string> $fixed
     * @return array<string, array{string, string}>
     */
    public static function conflicts(string $path, array $fixed): array
    {
        $present = EnvFile::parse($path);
        $conflicts = [];

        foreach ($fixed as $key => $value) {
            if (array_key_exists($key, $present) && $present[$key] !== $value) {
                $conflicts[$key] = [$present[$key], $value];
            }
        }

        return $conflicts;
    }

    /**
     * Appends $entries to $path (created when missing) under a "# $comment" line, keeping a blank
     * line before it.
     *
     * @param array<string, string> $entries
     */
    public static function append(string $path, string $comment, array $entries): void
    {
        if ($entries === []) {
            return;
        }

        $existing = is_file($path) ? (string) file_get_contents($path) : '';
        $newline = str_contains($existing, "\r\n") ? "\r\n" : "\n";
        $block = '# ' . $comment . $newline;
        foreach ($entries as $key => $value) {
            $assignment = $key . '=' . self::quote($value);
            $marked = in_array($assignment, [self::GENERATED_CENTRIFUGO_PORT, self::GENERATED_CENTRIFUGO_URL], true);
            $block .= $assignment . ($marked ? self::GENERATED_MARKER : '') . $newline;
        }

        $separator = match (true) {
            $existing === '' => '',
            str_ends_with($existing, $newline . $newline) => '',
            str_ends_with($existing, $newline) => $newline,
            default => $newline . $newline,
        };

        file_put_contents($path, $existing . $separator . $block);
    }

    /**
     * Every setting the selected services and named instances pass to the app, as ship writes
     * them into the compose file.
     *
     * @return array<string, string>
     */
    private static function environmentVariables(ShipConfig $config, ServiceRegistry $registry, ShipEnvironment $environment): array
    {
        $variables = [];
        foreach (self::selectedServices($config, $registry) as [$service, $instanceName]) {
            $fragment = (!$environment->isDevelopment() || $config->serviceNames !== [])
                ? $service->composeFragment($environment, $instanceName)
                : [];
            if (!$environment->isDevelopment() && $fragment === []) {
                continue;
            }
            $settings = $service->environmentVariables($instanceName);
            foreach (array_keys($fragment) as $name) {
                $renamed = $config->serviceNames[$name] ?? $name;
                if ($renamed !== $name) {
                    $settings = self::renameHostnameReferences($settings, $name, $renamed);
                }
            }
            $variables += $settings;
        }

        return $variables;
    }

    /** @return iterable<array{ServiceDefinition, ?string}> */
    private static function selectedServices(ShipConfig $config, ServiceRegistry $registry): iterable
    {
        $instances = [
            ...array_map(static fn (string $key): array => [$key, null], array_values($config->services)),
            ...array_map(static fn (array $instance): array => [$instance['service'], $instance['name']], $config->additionalServices),
        ];

        foreach ($instances as [$key, $instanceName]) {
            if (!$registry->has($key)) {
                continue;
            }

            $service = $registry->get($key);
            if ($service instanceof ConfigAwareService) {
                $service = $service->withConfig($config);
            }

            yield [$service, $instanceName];
        }
    }

    /**
     * Renames a service's hostname inside its own env vars. Only keys ending in "_HOST",
     * "_ENDPOINT", "_URI" or "_URL" are touched: driver identifiers such as DB_CONNECTION=mysql or
     * CACHE_STORE=redis merely share the compose name and must not change. Within a matching key,
     * only the bare name, or the name before the port in a URL ("://name:", or "@name:" after
     * credentials, as in MONGODB_URI and SQL Server's DB_URL), is replaced.
     *
     * @param array<string, string> $env
     * @return array<string, string>
     */
    public static function renameHostnameReferences(array $env, string $oldName, string $newName): array
    {
        $replacements = [
            "://{$oldName}:" => "://{$newName}:",
            "@{$oldName}:" => "@{$newName}:",
        ];

        foreach ($env as $key => $value) {
            $isAddress = str_ends_with($key, '_HOST') || str_ends_with($key, '_ENDPOINT')
                || str_ends_with($key, '_URI') || str_ends_with($key, '_URL');

            if (!$isAddress) {
                continue;
            }

            $env[$key] = $value === $oldName ? $newName : strtr($value, $replacements);
        }

        return $env;
    }

    /**
     * A compose expression as an env file value: its own default for a key that follows the file
     * (`${KEY:-default}`), references without defaults for one built from others.
     */
    private static function render(string $key, string $expression): string
    {
        if (preg_match('/^\$\{' . preg_quote($key, '/') . ':-([^}]*)\}$/', $expression, $match) === 1) {
            return $match[1];
        }

        return (string) preg_replace('/\$\{([A-Za-z_][A-Za-z0-9_]*)(?::[-?][^}]*)?\}/', '${$1}', $expression);
    }

    /**
     * Double-quoted when it holds a reference, a space or a "#", which a bare value would lose.
     */
    private static function quote(string $value): string
    {
        return preg_match('/[\s#"\'$\\\\]/', $value) === 1
            ? '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"'
            : $value;
    }
}
