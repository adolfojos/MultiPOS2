<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Inventory\ValueObject;

use MultiPOS\Domain\Catalog\ValueObject\UnitOfMeasure;
use MultiPOS\Domain\Shared\ValueObject\Barcode;
use MultiPOS\Domain\Shared\ValueObject\BimonetaryAmount;
use MultiPOS\Domain\Shared\ValueObject\Percentage;
use MultiPOS\Domain\Shared\ValueObject\Sku;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class ResolvedProductSnapshot
{
    public function __construct(
        public Uuid $tenantProductId,
        public TenantId $tenantId,
        public ?Uuid $masterProductId,
        public Sku $localSku,
        public ?Barcode $barcode,
        public string $name,
        public ?string $brand,
        public UnitOfMeasure $unitOfMeasure,
        public ?string $category,
        public ?string $imageUrl,
        public BimonetaryAmount $cost,
        public Percentage $profitMargin,
        public BimonetaryAmount $salePrice,
        public int $stockQuantity,
        public int $minStockQuantity,
        public bool $lowStock,
        public bool $active,
        public bool $isCustomProduct,
        public ?string $description = null,
        public ?string $storageLocation = null,
    ) {}
}
