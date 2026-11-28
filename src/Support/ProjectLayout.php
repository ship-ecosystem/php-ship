<?php

declare(strict_types=1);

namespace Ship\Support;

final class ProjectLayout
{
    public const DOCKER_DIRECTORY = 'docker/ship';

    public const LEGACY_DIRECTORY = 'ship';

    public const LEGACY_BACKUP = 'docker/ship-legacy';

    public static function isPublishedDirectory(string $path): bool
    {
        return is_dir($path) && !is_link($path) && (
            is_file($path . '/.stub-revision') || is_file($path . '/.ship-version')
        );
    }
}
