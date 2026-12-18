<?php

declare(strict_types=1);

namespace MultiPOS\Application\Inventory\DTO;

use MultiPOS\Domain\Catalog\ValueObject\UnitOfMeasure;
use MultiPOS\Domain\Shared\ValueObject\Barcode;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\Percentage;
use MultiPOS\Domain\Shared\ValueObject\Sku;

final readonly class CreateCustomProductInput
{
    public function __construct(
        public Sku $localSku,
        public string $customName,
        public ?Barcode $customBarcode,
        public ?string $customBrand,
        public UnitOfMeasure $unitOfMeasure,
        public ?string $customCategory,
        public Money $costUsd,
        public Percentage $profitMargin,
        public ?Money $explicitSalePriceUsd,
        public int $initialStock,
        public int $minStock,
        public ?string $customDescription = null,
        public ?string $customImageUrl = null,
        public ?string $storageLocation = null,
    ) {}
}
