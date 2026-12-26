<?php

/**
 * SSPanel-Uim Public Entrance File
 *
 * @license MIT(https://github.com/Anankke/SSPanel-Uim/blob/master/LICENSE)
 *          Addition: You shouldn't remove staff page or entrance of that page.
 */

declare(strict_types=1);

// While update.sh replaces the files below. It gets through itself, to see whether the new version works.
$maintenance = __DIR__ . '/../storage/maintenance';

if (is_file($maintenance)) {
    if (trim((string) fgets(fopen($maintenance, 'r'))) !== ($_SERVER['HTTP_X_MAINTENANCE'] ?? '')) {
        http_response_code(503);
        header('Content-Type: text/html; charset=utf-8');
        header('Retry-After: 60');
        exit('网站正在升级，请几分钟后再来。');
    }

    // With opcache.validate_timestamps=0 PHP-FPM would go on with the files from before the upgrade.
    if (function_exists('opcache_reset')) {
        opcache_reset();
    }
}

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/.config.php';
require_once __DIR__ . '/../app/predefine.php';

use App\Middleware\ErrorHandler;
use App\Services\Boot;
use App\Services\Extension;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use Slim\Factory\AppFactory;
use Slim\Http\Factory\DecoratedResponseFactory;

Boot::setTime();
Boot::bootSentry();
Boot::bootDb();

$guzzle_factory = new HttpFactory();
$response_factory = new DecoratedResponseFactory($guzzle_factory, $guzzle_factory);
$app = AppFactory::create($response_factory);

$routes = require __DIR__ . '/../app/routes.php';
$routes($app);

Extension::get()->http($app);
$app->add(new ErrorHandler());

$request = ServerRequest::fromGlobals();
$request = new Slim\Http\ServerRequest($request);

$app->run($request);
