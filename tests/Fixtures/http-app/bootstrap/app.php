<?php

// A small application for tests/Testing/TestCaseTest.php.
use Luany\Database\Connection;
use Luany\Database\Model;
use Luany\Framework\Application;
use Luany\Framework\Http\Kernel;

$app = new Application(dirname(__DIR__));
$app->singleton('connection', fn () => Connection::make(['driver' => 'sqlite', 'database' => ':memory:']));
$app->singleton('db', fn (Application $app) => $app->make('connection')->getPdo());
Model::setConnection(fn () => $app->make('connection'));
$app->singleton(Kernel::class, fn (Application $app) => new class ($app) extends Kernel {
    protected array $middleware = [\Luany\Framework\Http\Middleware\CsrfMiddleware::class];
});

return $app;
