#!/usr/bin/env php
<?php

declare(strict_types=1);

use Ship\Console\Application;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

$autoload = SHIP_PROJECT_AUTOLOADER;
if (is_file($autoload)) {
    require $autoload;
}

if (!class_exists(Application::class)) {
    fwrite(STDERR, "ship: install the project's Composer dependencies before running Ship.\n");
    exit(1);
}

exit((new Application(projectRoot: __DIR__))->run());
