<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Inventory\Contract;

use MultiPOS\Domain\Inventory\Entity\TenantProduct;
use MultiPOS\Domain\Shared\ValueObject\Barcode;
use MultiPOS\Domain\Shared\ValueObject\Sku;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

interface TenantProductRepositoryInterface
{
    public function findById(TenantId $tenantId, Uuid $id): ?TenantProduct;

    public function findBySku(TenantId $tenantId, Sku $sku): ?TenantProduct;

    public function findByMasterProductId(TenantId $tenantId, Uuid $masterProductId): ?TenantProduct;

    public function findByBarcode(TenantId $tenantId, Barcode $barcode): ?TenantProduct;

    /**
     * @return list<TenantProduct>
     */
    public function findAllByTenant(TenantId $tenantId, bool $onlyActive = false, ?string $search = null, int $limit = 100, int $offset = 0): array;

    /**
     * @return list<TenantProduct>
     */
    public function findLowStockByTenant(TenantId $tenantId): array;

    public function save(TenantProduct $product): void;
}
