<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Inventory\Contract;

use MultiPOS\Domain\Inventory\Entity\StockMovement;
use MultiPOS\Domain\Inventory\ValueObject\StockMovementType;
use MultiPOS\Domain\Shared\ValueObject\DateRange;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

interface StockMovementRepositoryInterface
{
    public function save(StockMovement $movement): void;

    /**
     * @return list<StockMovement>
     */
    public function findByProduct(
        TenantId $tenantId,
        Uuid $tenantProductId,
        int $limit = 100,
        ?StockMovementType $type = null,
        ?DateRange $range = null,
    ): array;

    /**
     * Mapa tenant_product_id => ultimo movimiento registrado.
     *
     * @return array<string, StockMovement>
     */
    public function findLatestByTenant(TenantId $tenantId): array;

    /**
     * Movimientos recientes del comercio dentro de un rango de fechas.
     *
     * @return list<StockMovement>
     */
    public function findRecentByTenant(TenantId $tenantId, DateRange $range, int $limit = 60): array;
}
