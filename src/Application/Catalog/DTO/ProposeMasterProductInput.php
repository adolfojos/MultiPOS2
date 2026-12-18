<?php

declare(strict_types=1);

namespace MultiPOS\Application\Catalog\DTO;

use MultiPOS\Domain\Catalog\ValueObject\UnitOfMeasure;
use MultiPOS\Domain\Shared\ValueObject\Barcode;

final readonly class ProposeMasterProductInput
{
    public function __construct(
        public ?Barcode $barcode,
        public string $name,
        public string $brand,
        public UnitOfMeasure $unitOfMeasure,
        public string $baseCategory,
        public ?string $imageUrl = null,
        public ?string $shortDescription = null,
        public bool $internalWithoutEan = false,
    ) {}
}
