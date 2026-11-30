# Standalone HTTP runtimes for plain PHP

Run `composer exec ship -- init`, select **Application runtime**, and choose the
standalone runtime you want. Ship supplies the image, start command, and port
mapping. Your application supplies the HTTP server script for Swoole and
ReactPHP, or the worker script and server configuration for RoadRunner.
FrankenPHP classic mode serves a normal PHP front controller.

The examples below are complete entry points. Copy the linked files into your
project at the indicated paths. Then run `php ship up` and open
`http://localhost/` if you kept the default published app port of 80.
Each example responds with a greeting so you can check that the server is
reaching your PHP code.

## Swoole

Copy [`server.php`](examples/swoole/server.php) to the project root. Ship
installs the Swoole extension and runs `php server.php`. The sample opens
the HTTP listener and sends a response from Swoole’s request callback.
[Swoole HTTP server documentation](https://github.com/swoole/swoole-src#start-an-http-server)

## RoadRunner

Copy [`.rr.yaml`](examples/roadrunner/.rr.yaml) and
[`worker.php`](examples/roadrunner/worker.php) to the project root. Install the
PHP libraries after `init`:

```sh
php ship run composer require spiral/roadrunner-http nyholm/psr7
```

Ship runs `rr serve -c .rr.yaml`. The RoadRunner binary listens for HTTP
requests on `0.0.0.0:8000` and forwards them to the PHP worker over pipes.
The worker reads PSR-7 requests and returns responses to RoadRunner.
Set `ROADRUNNER_CONFIG` to use a different configuration file relative to the
project root. [RoadRunner PHP worker documentation](https://docs.roadrunner.dev/docs/php-worker/worker)

## FrankenPHP

Copy [`public/index.php`](examples/frankenphp/public/index.php) to your
project. Ship starts FrankenPHP in classic mode, which runs PHP entry points
and serves static assets from `public/`. Set `FRANKENPHP_DOCUMENT_ROOT` if
your public directory has another name.
[FrankenPHP classic mode documentation](https://frankenphp.dev/docs/classic/)

## ReactPHP

Copy [`server.php`](examples/reactphp/server.php) to the project root. Install
ReactPHP’s HTTP library after `init`:

```sh
php ship run composer require react/http
```

Ship runs `php server.php`. The script attaches ReactPHP’s HTTP server to a
listening socket and returns a response from the request handler.
[ReactPHP HTTP server documentation](https://reactphp.org/http/#server-usage)

Both the Swoole and ReactPHP examples read `APP_LISTEN_HOST` and
`APP_LISTEN_PORT`, which default to `0.0.0.0` and `8000` inside the
container. Keep the listener on that container port when changing `APP_PORT`,
the port published on your machine. Set `APP_SERVER_SCRIPT` in `.env` to
launch a different PHP script relative to the project root.
