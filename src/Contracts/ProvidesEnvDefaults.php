<?php

declare(strict_types=1);

namespace Ship\Contracts;

/** Optional settings a framework adapter can suggest when Ship initializes a project. */
interface ProvidesEnvDefaults
{
    /**
     * @param array<string, string> $current
     * @return array<string, string>
     */
    public function envDefaults(string $projectRoot, ShipEnvironment $environment, string $localUrl, array $current): array;
}
