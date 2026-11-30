<?php

declare(strict_types=1);

$host = getenv('APP_LISTEN_HOST') ?: '0.0.0.0';
$port = (int) (getenv('APP_LISTEN_PORT') ?: 8000);

$server = new Swoole\Http\Server($host, $port);
$server->on('request', static function (Swoole\Http\Request $request, Swoole\Http\Response $response): void {
    $response->header('Content-Type', 'text/plain; charset=utf-8');
    $response->end("Hello from Swoole!\n");
});
$server->start();
