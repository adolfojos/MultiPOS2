<?php

declare(strict_types=1);

namespace MultiPOS\Application\ExchangeRate\UseCase;

use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\ExchangeRate\Contract\BcvRateProviderInterface;
use MultiPOS\Domain\ExchangeRate\Contract\ExchangeRateRepositoryInterface;
use MultiPOS\Domain\ExchangeRate\Entity\ExchangeRateRecord;
use MultiPOS\Domain\ExchangeRate\ValueObject\RateSource;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class SyncBcvRateUseCase
{
    public function __construct(
        private BcvRateProviderInterface $bcvProvider,
        private ExchangeRateRepositoryInterface $rateRepository,
        private AuditLogRepositoryInterface $auditLogRepository,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    public function execute(Uuid $actorUserId): ExchangeRateRecord
    {
        $rate = $this->bcvProvider->fetchOfficialUsdRate();
        $now = $this->clock->now();

        $record = new ExchangeRateRecord(
            id: $this->uuidGenerator->generate(),
            tenantId: null,
            rate: $rate,
            source: RateSource::BCV_AUTO,
            effectiveAt: $now,
            createdByUserId: $actorUserId,
            notes: 'Sincronizacion automatica tasa oficial BCV',
        );

        $this->rateRepository->save($record);

        $this->auditLogRepository->append(new AuditLog(
            id: $this->uuidGenerator->generate(),
            tenantId: null,
            actorUserId: $actorUserId,
            action: 'BCV_RATE_SYNCED',
            entityType: 'ExchangeRateRecord',
            entityId: $record->id->value,
            metadata: ['rate' => $rate->toDecimalString()],
            occurredAt: $now,
        ));

        return $record;
    }
}
