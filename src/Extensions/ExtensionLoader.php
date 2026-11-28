<?php

declare(strict_types=1);

namespace Ship\Extensions;

use Ship\Config\ShipConfig;
use Ship\Contracts\FrameworkAdapter;
use Ship\Contracts\ProvidesServices;
use Ship\Contracts\ServiceDefinition;
use Ship\Frameworks\Frameworks;
use Ship\Services\ServiceRegistry;
use Throwable;

/**
 * `ship.json`'s "extensions" array holds fully-qualified class names, e.g.:
 *
 *   "extensions": ["Acme\\Ship\\MeilisearchProService"]
 *
 * Each class must be composer-autoloadable already -- ship never downloads anything itself.
 *
 * A class implementing neither contract is reported, not thrown -- one bad extension can't break ship.
 */
final class ExtensionLoader
{
    /**
     * Assemble the registry once. An explicitly configured framework service remains loadable
     * if framework detection fails, for example after checking out an incomplete project.
     * Explicit service extensions retain precedence over all automatically registered services.
     *
     * @return array{registry: ServiceRegistry, warnings: list<string>, frameworkAdapters: list<FrameworkAdapter>}
     */
    public function loadProject(string $projectRoot, ?ShipConfig $config): array
    {
        $registry = new ServiceRegistry(ServiceRegistry::defaults());
        $extensions = new ServiceRegistry();
        $loaded = $this->load($config->extensions ?? [], $extensions);
        $selected = [
            ...array_values($config->services ?? []),
            ...array_column($config->additionalServices ?? [], 'service'),
        ];

        foreach ([...Frameworks::builtIn(), ...$loaded['frameworkAdapters']] as $adapter) {
            if (!$adapter instanceof ProvidesServices) {
                continue;
            }

            $detected = $adapter->detect($projectRoot);
            foreach ($adapter->services() as $service) {
                $key = $service->key();
                if ($detected || (!$registry->has($key) && in_array($key, $selected, true))) {
                    $registry->register($service);
                }
            }
        }

        foreach ($extensions->all() as $service) {
            $registry->register($service);
        }

        return ['registry' => $registry, ...$loaded];
    }

    /**
     * Instantiates each extension class once and returns both the loading warnings and the
     * FrameworkAdapter instances, so no caller needs a second pass.
     *
     * @param list<string> $extensionClasses
     * @return array{warnings: list<string>, frameworkAdapters: list<FrameworkAdapter>}
     */
    public function load(array $extensionClasses, ServiceRegistry $registry): array
    {
        $warnings = [];
        $frameworkAdapters = [];

        foreach ($extensionClasses as $class) {
            if (!class_exists($class)) {
                $warnings[] = "Extension class \"{$class}\" was not found (is it require'd via Composer?).";
                continue;
            }

            try {
                $instance = new $class();
            } catch (Throwable $e) {
                $warnings[] = "Extension class \"{$class}\" could not be instantiated: {$e->getMessage()}";
                continue;
            }

            if ($instance instanceof ServiceDefinition) {
                $registry->register($instance);
                continue;
            }

            if ($instance instanceof FrameworkAdapter) {
                $frameworkAdapters[] = $instance;
                continue;
            }

            $warnings[] = "Extension class \"{$class}\" implements neither ServiceDefinition nor FrameworkAdapter.";
        }

        return ['warnings' => $warnings, 'frameworkAdapters' => $frameworkAdapters];
    }
}
