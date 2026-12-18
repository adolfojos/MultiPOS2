<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use MultiPOS\Application\ExchangeRate\UseCase\SyncBcvRateUseCase;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Infrastructure\Config\DotEnvLoader;
use MultiPOS\Infrastructure\ExchangeRate\HttpBcvRateProvider;
use MultiPOS\Infrastructure\Persistence\Pdo\PdoConnectionFactory;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoAuditLogRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoExchangeRateRepository;
use MultiPOS\Infrastructure\System\SystemClock;
use MultiPOS\Infrastructure\System\UuidV4Generator;

DotEnvLoader::load(dirname(__DIR__) . '/.env');

$pdo = PdoConnectionFactory::fromEnvironment();
$bcvUrl = is_string($_ENV['BCV_URL'] ?? null) && $_ENV['BCV_URL'] !== '' ? $_ENV['BCV_URL'] : 'https://www.bcv.org.ve/';
$timeout = is_string($_ENV['BCV_TIMEOUT_SECONDS'] ?? null) ? (int) $_ENV['BCV_TIMEOUT_SECONDS'] : 12;

$useCase = new SyncBcvRateUseCase(
    bcvProvider: new HttpBcvRateProvider($bcvUrl, $timeout),
    rateRepository: new PdoExchangeRateRepository($pdo),
    auditLogRepository: new PdoAuditLogRepository($pdo),
    uuidGenerator: new UuidV4Generator(),
    clock: new SystemClock(),
);

$record = $useCase->execute(Uuid::fromString('00000000-0000-4000-8000-000000000001'));

echo sprintf(
    "Tasa oficial BCV sincronizada: Bs. %s / USD (%s)\n",
    $record->rate->toDecimalString(),
    $record->effectiveAt->format('Y-m-d H:i:s'),
);
