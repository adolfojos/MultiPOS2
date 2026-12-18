<?php

declare(strict_types=1);

namespace MultiPOS\Application\ExchangeRate\UseCase;

use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\ExchangeRate\Contract\ExchangeRateRepositoryInterface;
use MultiPOS\Domain\ExchangeRate\Entity\ExchangeRateRecord;
use MultiPOS\Domain\ExchangeRate\ValueObject\RateSource;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\TransactionManagerInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;

final readonly class SetManualExchangeRateUseCase
{
    public function __construct(
        private TenantRepositoryInterface $tenantRepository,
        private ExchangeRateRepositoryInterface $rateRepository,
        private AuditLogRepositoryInterface $auditLogRepository,
        private TransactionManagerInterface $tx,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    public function execute(
        TenantId $tenantId,
        Uuid $actorUserId,
        bool $enableManualMode,
        ?ExchangeRate $manualRate,
        ?string $notes = null,
    ): ?ExchangeRateRecord {
        return $this->tx->transactional(function () use ($tenantId, $actorUserId, $enableManualMode, $manualRate, $notes): ?ExchangeRateRecord {
            $tenant = $this->tenantRepository->findById($tenantId);

            if ($tenant === null) {
                throw new EntityNotFoundException('Tenant', $tenantId->value());
            }

            $now = $this->clock->now();
            $tenant->setUseManualExchangeRate($enableManualMode);
            $this->tenantRepository->save($tenant);

            $record = null;

            if ($enableManualMode && $manualRate !== null) {
                $record = new ExchangeRateRecord(
                    id: $this->uuidGenerator->generate(),
                    tenantId: $tenantId,
                    rate: $manualRate,
                    source: RateSource::MANUAL_OVERRIDE,
                    effectiveAt: $now,
                    createdByUserId: $actorUserId,
                    notes: $notes ?? 'Ajuste manual por administrador de tienda',
                );
                $this->rateRepository->save($record);
            }

            $this->auditLogRepository->append(new AuditLog(
                id: $this->uuidGenerator->generate(),
                tenantId: $tenantId,
                actorUserId: $actorUserId,
                action: $enableManualMode ? 'MANUAL_RATE_ENABLED' : 'MANUAL_RATE_DISABLED',
                entityType: 'ExchangeRateRecord',
                entityId: $record?->id->value,
                metadata: [
                    'manual_mode' => $enableManualMode,
                    'rate' => $manualRate?->toDecimalString(),
                ],
                occurredAt: $now,
            ));

            return $record;
        });
    }
}
