<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../app/predefine.php';

ini_set('display_errors', '0');
$_ENV['baseUrl'] = 'https://test.example.com';

if (isset($_SERVER['HTTP_X_TEST_TIME'])) {
    Symfony\Component\Clock\Clock::set(new Symfony\Component\Clock\MockClock('@' . $_SERVER['HTTP_X_TEST_TIME']));
}

App\Services\Boot::setTime();
App\Services\Boot::bootDb();

$factory = new GuzzleHttp\Psr7\HttpFactory();
$app = Slim\Factory\AppFactory::create(new Slim\Http\Factory\DecoratedResponseFactory($factory, $factory));
$app->add(new App\Middleware\ErrorHandler());
(require __DIR__ . '/../../app/routes.php')($app);

$app->run(new Slim\Http\ServerRequest(GuzzleHttp\Psr7\ServerRequest::fromGlobals()));
