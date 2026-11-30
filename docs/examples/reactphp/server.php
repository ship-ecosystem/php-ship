<?php

declare(strict_types=1);

use Psr\Http\Message\ServerRequestInterface;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Socket\SocketServer;

require __DIR__ . '/vendor/autoload.php';

$host = getenv('APP_LISTEN_HOST') ?: '0.0.0.0';
$port = (int) (getenv('APP_LISTEN_PORT') ?: 8000);

$server = new HttpServer(static function (ServerRequestInterface $request): Response {
    return Response::plaintext("Hello from ReactPHP!\n");
});
$server->listen(new SocketServer("{$host}:{$port}"));
