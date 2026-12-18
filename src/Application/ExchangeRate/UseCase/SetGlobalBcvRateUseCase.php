<?php

declare(strict_types=1);

namespace MultiPOS\Application\ExchangeRate\UseCase;

use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\ExchangeRate\Contract\ExchangeRateRepositoryInterface;
use MultiPOS\Domain\ExchangeRate\Entity\ExchangeRateRecord;
use MultiPOS\Domain\ExchangeRate\ValueObject\RateSource;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class SetGlobalBcvRateUseCase
{
    public function __construct(
        private ExchangeRateRepositoryInterface $rateRepository,
        private AuditLogRepositoryInterface $auditLogRepository,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    public function execute(Uuid $actorSuperAdminId, ExchangeRate $rate, ?string $notes = null): ExchangeRateRecord
    {
        $now = $this->clock->now();

        $record = new ExchangeRateRecord(
            id: $this->uuidGenerator->generate(),
            tenantId: null,
            rate: $rate,
            source: RateSource::BCV_AUTO,
            effectiveAt: $now,
            createdByUserId: $actorSuperAdminId,
            notes: $notes !== null && trim($notes) !== '' ? trim($notes) : 'Registro manual global de tasa BCV por SuperAdmin',
        );

        $this->rateRepository->save($record);

        $this->auditLogRepository->append(new AuditLog(
            id: $this->uuidGenerator->generate(),
            tenantId: null,
            actorUserId: $actorSuperAdminId,
            action: 'GLOBAL_BCV_RATE_SET_MANUAL',
            entityType: 'ExchangeRateRecord',
            entityId: $record->id->value,
            metadata: [
                'rate' => $rate->toDecimalString(),
                'notes' => $record->notes,
            ],
            occurredAt: $now,
        ));

        return $record;
    }
}
