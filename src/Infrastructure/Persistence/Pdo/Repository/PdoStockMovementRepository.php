<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Persistence\Pdo\Repository;

use DateTimeInterface;
use MultiPOS\Domain\Inventory\Contract\StockMovementRepositoryInterface;
use MultiPOS\Domain\Inventory\Entity\StockMovement;
use MultiPOS\Domain\Inventory\ValueObject\StockMovementType;
use MultiPOS\Domain\Shared\ValueObject\DateRange;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Infrastructure\Persistence\Pdo\RowHydrator;
use PDO;

final readonly class PdoStockMovementRepository implements StockMovementRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {}

    public function save(StockMovement $movement): void
    {
        $sql = <<<'SQL'
            INSERT INTO stock_movements (
                id, tenant_id, tenant_product_id, movement_type,
                quantity_delta, resulting_stock, reference_id, performed_by_user_id, notes, created_at
            ) VALUES (
                :id, :tenant_id, :tenant_product_id, :movement_type,
                :quantity_delta, :resulting_stock, :reference_id, :performed_by_user_id, :notes, :created_at
            )
        SQL;

        RowHydrator::prepare($this->pdo, $sql)->execute([
            'id' => $movement->id->value,
            'tenant_id' => $movement->tenantId->value(),
            'tenant_product_id' => $movement->tenantProductId->value,
            'movement_type' => $movement->type->value,
            'quantity_delta' => $movement->quantityDelta,
            'resulting_stock' => $movement->resultingStock,
            'reference_id' => $movement->referenceId?->value,
            'performed_by_user_id' => $movement->performedByUserId->value,
            'notes' => $movement->notes,
            'created_at' => $movement->createdAt->format(DateTimeInterface::ATOM),
        ]);
    }

    public function findByProduct(
        TenantId $tenantId,
        Uuid $tenantProductId,
        int $limit = 100,
        ?StockMovementType $type = null,
        ?DateRange $range = null,
    ): array {
        $where = ['tenant_id = :tenant_id', 'tenant_product_id = :product_id'];
        $params = [
            'tenant_id' => $tenantId->value(),
            'product_id' => $tenantProductId->value,
        ];

        if ($type !== null) {
            $where[] = 'movement_type = :movement_type';
            $params['movement_type'] = $type->value;
        }

        if ($range !== null) {
            $where[] = 'created_at >= :from_iso AND created_at <= :to_iso';
            $params['from_iso'] = $range->from->format(DateTimeInterface::ATOM);
            $params['to_iso'] = $range->to->format(DateTimeInterface::ATOM);
        }

        $sql = 'SELECT * FROM stock_movements WHERE ' . implode(' AND ', $where)
            . ' ORDER BY created_at DESC LIMIT :limit';

        $stmt = RowHydrator::prepare($this->pdo, $sql);

        foreach ($params as $key => $val) {
            $stmt->bindValue(':' . $key, $val);
        }

        $stmt->bindValue(':limit', max(1, min(500, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        $movements = [];

        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $movements[] = $this->hydrate($row);
        }

        return $movements;
    }

    public function findLatestByTenant(TenantId $tenantId): array
    {
        $stmt = RowHydrator::prepare(
            $this->pdo,
            'SELECT * FROM stock_movements WHERE tenant_id = :tenant_id ORDER BY created_at DESC',
        );
        $stmt->execute(['tenant_id' => $tenantId->value()]);

        $latest = [];

        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $movement = $this->hydrate($row);
            $productId = $movement->tenantProductId->value;

            if (!isset($latest[$productId])) {
                $latest[$productId] = $movement;
            }
        }

        return $latest;
    }

    public function findRecentByTenant(TenantId $tenantId, DateRange $range, int $limit = 60): array
    {
        $sql = <<<'SQL'
            SELECT * FROM stock_movements
            WHERE tenant_id = :tenant_id
              AND created_at >= :from_iso
              AND created_at <= :to_iso
            ORDER BY created_at DESC
            LIMIT :limit
        SQL;

        $stmt = RowHydrator::prepare($this->pdo, $sql);
        $stmt->bindValue(':tenant_id', $tenantId->value());
        $stmt->bindValue(':from_iso', $range->from->format(DateTimeInterface::ATOM));
        $stmt->bindValue(':to_iso', $range->to->format(DateTimeInterface::ATOM));
        $stmt->bindValue(':limit', max(1, min(300, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        $movements = [];

        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $movements[] = $this->hydrate($row);
        }

        return $movements;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): StockMovement
    {
        $refRaw = RowHydrator::nullableString($row, 'reference_id');

        return new StockMovement(
            id: Uuid::fromString(RowHydrator::string($row, 'id')),
            tenantId: TenantId::fromString(RowHydrator::string($row, 'tenant_id')),
            tenantProductId: Uuid::fromString(RowHydrator::string($row, 'tenant_product_id')),
            type: StockMovementType::from(RowHydrator::string($row, 'movement_type')),
            quantityDelta: RowHydrator::int($row, 'quantity_delta'),
            resultingStock: RowHydrator::int($row, 'resulting_stock'),
            referenceId: $refRaw !== null ? Uuid::fromString($refRaw) : null,
            performedByUserId: Uuid::fromString(RowHydrator::string($row, 'performed_by_user_id')),
            notes: RowHydrator::string($row, 'notes'),
            createdAt: RowHydrator::dateTime($row, 'created_at'),
        );
    }
}
