<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Sales\Contract;

use MultiPOS\Domain\Sales\Entity\Sale;
use MultiPOS\Domain\Shared\ValueObject\DateRange;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

interface SaleRepositoryInterface
{
    public function findById(TenantId $tenantId, Uuid $saleId): ?Sale;

    /**
     * @return list<Sale>
     */
    public function findByTenant(TenantId $tenantId, ?DateRange $range = null, int $limit = 50, int $offset = 0): array;

    /**
     * Retorna los IDs de TenantProduct ordenados por mayor volumen de unidades vendidas.
     *
     * @return list<Uuid>
     */
    public function findTopSellingProductIds(TenantId $tenantId, int $daysWindow = 30, int $limit = 30): array;

    public function nextInvoiceNumber(TenantId $tenantId): string;

    public function save(Sale $sale): void;
}
