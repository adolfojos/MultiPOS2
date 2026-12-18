<?php

declare(strict_types=1);

namespace MultiPOS\Domain\ExchangeRate\Contract;

use MultiPOS\Domain\ExchangeRate\Entity\ExchangeRateRecord;
use MultiPOS\Domain\Shared\ValueObject\TenantId;

interface ExchangeRateRepositoryInterface
{
    public function findLatestGlobalBcv(): ?ExchangeRateRecord;

    public function findLatestManualForTenant(TenantId $tenantId): ?ExchangeRateRecord;

    /**
     * @return list<ExchangeRateRecord>
     */
    public function findHistory(?TenantId $tenantId, int $limit = 30): array;

    public function save(ExchangeRateRecord $record): void;
}
