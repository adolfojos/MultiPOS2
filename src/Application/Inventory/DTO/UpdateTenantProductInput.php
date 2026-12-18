<?php

declare(strict_types=1);

namespace MultiPOS\Application\Inventory\DTO;

use MultiPOS\Domain\Catalog\ValueObject\UnitOfMeasure;
use MultiPOS\Domain\Inventory\ValueObject\StockMovementType;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\Percentage;

final readonly class UpdateTenantProductInput
{
    public function __construct(
        public ?Money $costUsd = null,
        public ?Percentage $profitMargin = null,
        public ?Money $salePriceUsd = null,
        public ?int $stockQuantity = null,
        public ?int $minStockQuantity = null,
        public ?bool $active = null,
        public string $notes = 'Actualizacion administrativa de producto',
        public bool $hasDescription = false,
        public ?string $customDescription = null,
        public bool $hasImageUrl = false,
        public ?string $customImageUrl = null,
        public bool $hasStorageLocation = false,
        public ?string $storageLocation = null,
        public bool $hasCategory = false,
        public ?string $customCategory = null,
        public bool $hasBrand = false,
        public ?string $customBrand = null,
        public ?UnitOfMeasure $customUnitOfMeasure = null,
        public ?StockMovementType $movementType = null,
    ) {}
}
