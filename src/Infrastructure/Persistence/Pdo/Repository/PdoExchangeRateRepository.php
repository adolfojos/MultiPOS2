<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Persistence\Pdo\Repository;

use DateTimeInterface;
use MultiPOS\Domain\ExchangeRate\Contract\ExchangeRateRepositoryInterface;
use MultiPOS\Domain\ExchangeRate\Entity\ExchangeRateRecord;
use MultiPOS\Domain\ExchangeRate\ValueObject\RateSource;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Infrastructure\Persistence\Pdo\RowHydrator;
use PDO;

final readonly class PdoExchangeRateRepository implements ExchangeRateRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {}

    public function findLatestGlobalBcv(): ?ExchangeRateRecord
    {
        $stmt = RowHydrator::prepare(
            $this->pdo,
            'SELECT * FROM exchange_rates WHERE source = :source AND tenant_id IS NULL ORDER BY effective_at DESC LIMIT 1',
        );
        $stmt->execute(['source' => RateSource::BCV_AUTO->value]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function findLatestManualForTenant(TenantId $tenantId): ?ExchangeRateRecord
    {
        $stmt = RowHydrator::prepare(
            $this->pdo,
            'SELECT * FROM exchange_rates WHERE source = :source AND tenant_id = :tenant_id ORDER BY effective_at DESC LIMIT 1',
        );
        $stmt->execute([
            'source' => RateSource::MANUAL_OVERRIDE->value,
            'tenant_id' => $tenantId->value(),
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function findHistory(?TenantId $tenantId, int $limit = 30): array
    {
        if ($tenantId === null) {
            $stmt = RowHydrator::prepare(
                $this->pdo,
                'SELECT * FROM exchange_rates WHERE tenant_id IS NULL ORDER BY effective_at DESC LIMIT :limit',
            );
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();
        } else {
            $stmt = RowHydrator::prepare(
                $this->pdo,
                'SELECT * FROM exchange_rates WHERE tenant_id = :tenant_id OR tenant_id IS NULL ORDER BY effective_at DESC LIMIT :limit',
            );
            $stmt->bindValue(':tenant_id', $tenantId->value());
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();
        }

        $records = [];

        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $records[] = $this->hydrate($row);
        }

        return $records;
    }

    public function save(ExchangeRateRecord $record): void
    {
        $sql = <<<'SQL'
            INSERT INTO exchange_rates (id, tenant_id, rate_scaled, source, effective_at, created_by_user_id, notes)
            VALUES (:id, :tenant_id, :rate_scaled, :source, :effective_at, :created_by_user_id, :notes)
        SQL;

        RowHydrator::prepare($this->pdo, $sql)->execute([
            'id' => $record->id->value,
            'tenant_id' => $record->tenantId?->value(),
            'rate_scaled' => $record->rate->rateScaled,
            'source' => $record->source->value,
            'effective_at' => $record->effectiveAt->format(DateTimeInterface::ATOM),
            'created_by_user_id' => $record->createdByUserId?->value,
            'notes' => $record->notes,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): ExchangeRateRecord
    {
        $tenantIdRaw = RowHydrator::nullableString($row, 'tenant_id');
        $createdByRaw = RowHydrator::nullableString($row, 'created_by_user_id');

        return new ExchangeRateRecord(
            id: Uuid::fromString(RowHydrator::string($row, 'id')),
            tenantId: $tenantIdRaw !== null ? TenantId::fromString($tenantIdRaw) : null,
            rate: new ExchangeRate(RowHydrator::int($row, 'rate_scaled')),
            source: RateSource::from(RowHydrator::string($row, 'source')),
            effectiveAt: RowHydrator::dateTime($row, 'effective_at'),
            createdByUserId: $createdByRaw !== null ? Uuid::fromString($createdByRaw) : null,
            notes: RowHydrator::nullableString($row, 'notes'),
        );
    }
}
