<?php

declare(strict_types=1);

namespace Ship\Docker;

use Ship\Config\ShipConfig;
use Ship\Contracts\ShipEnvironment;
use Ship\Runtime\ProcessRunner;
use Ship\Services\ServiceRegistry;
use Ship\Support\ProjectLayout;
use Ship\Support\StubRevision;
use Ship\Sync\MutagenSync;
use Symfony\Component\Console\Output\OutputInterface;

/** Run a setup command with the app's development image and the host's project files. */
final class DevelopmentRun
{
    public function __construct(
        private readonly string $projectRoot,
        private readonly ProcessRunner $runner,
        private readonly ServiceRegistry $registry,
    ) {
    }

    /**
     * @param list<string> $command
     * @param list<string> $environment NAME=value overrides
     */
    public function execute(array $command, array $environment, OutputInterface $output): int
    {
        $directory = $this->projectRoot . '/' . ProjectLayout::DOCKER_DIRECTORY;
        if (!is_file($this->projectRoot . '/ship.json') || !is_dir($directory)) {
            $output->writeln('<error>ship: run `composer exec ship -- init` before starting a development command.</error>');

            return 1;
        }

        $config = ShipConfig::fromFile($this->projectRoot . '/ship.json');
        $runtimeProblem = StubRevision::developmentProblem($this->projectRoot, $config->services['runtime'] ?? null);
        if ($runtimeProblem !== null) {
            $output->writeln("<error>ship: {$runtimeProblem}</error>");

            return 1;
        }
        $user = HostUser::detect();
        $buildUser = $config->hostUser && !MutagenSync::isEnabled() ? $user : null;
        $projectName = ProjectName::resolve($config, $this->projectRoot);
        $appService = $config->serviceNames['app'] ?? 'app';
        // The temporary container writes directly to the project, even when the running stack
        // normally reads from a Mutagen volume that may not have been initialized yet.
        $compose = (new ComposeFileBuilder($this->registry))->build(
            $config,
            ShipEnvironment::Development,
            hostUser: $buildUser,
            projectName: $projectName,
            projectRoot: $this->projectRoot,
        );

        $path = tempnam($directory, '.run-');
        if ($path === false) {
            $output->writeln('<error>ship: could not create the temporary development Compose file.</error>');

            return 1;
        }

        try {
            if (file_put_contents($path, $compose) === false) {
                $output->writeln('<error>ship: could not write the temporary development Compose file.</error>');

                return 1;
            }

            $prefix = ComposeCommand::baseArgs($this->projectRoot, composeFile: ProjectLayout::DOCKER_DIRECTORY . '/' . basename($path));
            $builder = new ImageBuilder($this->runner);
            $build = $builder->build($prefix, $this->projectRoot, "Building the development app image for {$projectName}…", $output, [$appService]);
            if ($build !== 0) {
                return $build;
            }
            $pullArgs = $builder->runPullArgs($prefix, $this->projectRoot, $output, $appService);
            if (is_int($pullArgs)) {
                return $pullArgs;
            }

            $name = 'ship-run-' . bin2hex(random_bytes(12));
            $arguments = [...$prefix, 'run', '--interactive', '--rm', '--no-deps', ...$pullArgs, '--name', $name, '--entrypoint', '/bin/sh'];
            if (!stream_isatty(STDIN) || !stream_isatty(STDOUT)) {
                $arguments[] = '-T';
            }
            if ($user !== null) {
                array_push($arguments, '--user', $user['uid'] . ':' . $user['gid'], '-e', 'HOME=' . ($buildUser === null ? '/tmp' : '/home/ship'));
            }
            foreach ($this->composerPathRepositories() as $repository) {
                array_push($arguments, '-v', "{$repository}:{$repository}:ro");
            }
            array_push($arguments, '-e', 'COMPOSER_MIRROR_PATH_REPOS=1');
            foreach ($environment as $setting) {
                array_push($arguments, '-e', $setting);
            }

            $result = null;
            try {
                $result = $this->runner->runInteractive(
                    [...$arguments, $appService, '-c', 'exec "$@"', 'ship-run', ...$command],
                    $this->projectRoot,
                );

                return $result;
            } finally {
                // Compose's --rm handles normal exit. Also clean up our specific container if
                // the client stops early, for example after losing its connection to Docker.
                if ($result !== 0) {
                    $this->runner->runQuiet(['docker', 'rm', '--force', '--volumes', $name], $this->projectRoot);
                }
            }
        } finally {
            unlink($path);
        }
    }

    /** @return list<string> Absolute Unix path repositories must retain their path in the container. */
    private function composerPathRepositories(): array
    {
        $manifest = json_decode((string) @file_get_contents($this->projectRoot . '/composer.json'), associative: true);
        $repositories = is_array($manifest['repositories'] ?? null) ? $manifest['repositories'] : [];
        $paths = [];
        foreach ($repositories as $repository) {
            $path = $repository['url'] ?? null;
            if (($repository['type'] ?? null) === 'path' && is_string($path) && str_starts_with($path, '/') && is_file($path . '/composer.json')) {
                $paths[] = $path;
            }
        }

        return array_values(array_unique($paths));
    }
}
