<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use MultiPOS\Infrastructure\Config\DotEnvLoader;
use MultiPOS\Infrastructure\ExchangeRate\HttpBcvRateProvider;
use MultiPOS\Infrastructure\Persistence\Pdo\PdoConnectionFactory;
use MultiPOS\Infrastructure\System\SystemClock;
use MultiPOS\Interfaces\Http\ApplicationKernel;
use MultiPOS\Interfaces\Http\Request;

DotEnvLoader::load(dirname(__DIR__) . '/.env');

$request = Request::fromGlobals();

if ($request->path === '/' || $request->path === '') {
    $appHtml = __DIR__ . '/app/index.html';

    if (is_file($appHtml)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($appHtml);
        exit;
    }
}

$envString = static function (string $key, string $default): string {
    $val = $_ENV[$key] ?? getenv($key);

    return is_string($val) && $val !== '' ? $val : $default;
};

$pdo = PdoConnectionFactory::fromEnvironment();
$jwtSecret = $envString('JWT_SECRET', 'multipos2-dev-secret-change-in-production');
$timezone = $envString('APP_TIMEZONE', 'America/Caracas');
$bcvUrl = $envString('BCV_URL', 'https://www.bcv.org.ve/');
$bcvTimeout = (int) $envString('BCV_TIMEOUT_SECONDS', '8');

$kernel = new ApplicationKernel(
    pdo: $pdo,
    jwtSecret: $jwtSecret,
    clock: new SystemClock($timezone),
    bcvRateProvider: new HttpBcvRateProvider($bcvUrl, $bcvTimeout),
);

$response = $kernel->handle($request);
$response->send();
