<?php

declare(strict_types=1);

namespace Ship\Support;

/**
 * The revision of the files `ship init` publishes into docker/ship/ (the Dockerfiles, nginx and php-fpm
 * config), recorded in docker/ship/.stub-revision. It goes up whenever the compose files ship generates
 * start depending on something new in those files: revision 2 adds the php-fpm ping the production
 * healthchecks ask for and the assets stage's VITE_ENV; revision 3 adds Corepack (Yarn, pnpm) and
 * the assets stage's PACKAGE_MANAGER (docker/ship/build-assets.sh), and turns off the production JIT,
 * which crashes PHP 8.5's php-fpm workers. Revision 4 moves the build context paths to docker/ship/.
 * Revision 5 adds the standalone RoadRunner binary and the FrankenPHP worker configuration.
 * Revision 6 bundles RoadRunner in the Octane image targets.
 *
 * Building against older published files would produce images the generated compose file doesn't
 * match (a healthcheck that can never pass, a bundle without its VITE_* settings), so `ship build`
 * and `ship release` refuse until `ship init` republishes them.
 */
final class StubRevision
{
    public const REQUIRED = 4;

    public const CURRENT = 6;

    private const HTTP_RUNTIME_REVISION = 5;

    /** Development runtimes that consume a newly published Dockerfile feature. */
    public static function developmentProblem(string $projectRoot, ?string $runtime): ?string
    {
        $required = self::requiredFor($runtime);

        return $required > self::REQUIRED && self::published($projectRoot) < $required
            ? 'run `php ship init` to publish the Docker files for the selected runtime.'
            : null;
    }

    /**
     * Files published before revisions were recorded count as revision 1.
     */
    public static function published(string $projectRoot): int
    {
        $file = $projectRoot . '/' . ProjectLayout::DOCKER_DIRECTORY . '/.stub-revision';

        return is_file($file) ? (int) trim((string) file_get_contents($file)) : 1;
    }

    public static function problem(string $projectRoot, ?string $runtime = null): ?string
    {
        if (!is_dir($projectRoot . '/' . ProjectLayout::DOCKER_DIRECTORY)
            && ProjectLayout::isPublishedDirectory($projectRoot . '/' . ProjectLayout::LEGACY_DIRECTORY)) {
            return 'this project uses the old Ship layout. Run `composer exec ship -- init` to publish docker/ship/ and create the launcher.';
        }

        $published = self::published($projectRoot);
        $required = self::requiredFor($runtime);

        if ($published >= $required) {
            return null;
        }

        return sprintf(
            'the files in docker/ship/ were published by an older ship (revision %d; this one needs %d), so the '
                . 'images built from them wouldn\'t match the compose file it generates. Run `composer exec ship -- init` '
                . 'again: every prompt defaults to your current selection, so you can press Enter through '
                . 'them. It overwrites the files in docker/ship/, so commit or back up any you edited by hand first.',
            $published,
            $required,
        );
    }

    private static function requiredFor(?string $runtime): int
    {
        return match ($runtime) {
            'octane-roadrunner' => 6,
            'roadrunner', 'symfony-frankenphp', 'tempest-frankenphp' => self::HTTP_RUNTIME_REVISION,
            default => self::REQUIRED,
        };
    }
}
