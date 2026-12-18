<?php

declare(strict_types=1);

namespace MultiPOS\Application\Inventory\DTO;

use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\Percentage;
use MultiPOS\Domain\Shared\ValueObject\Sku;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class AdoptMasterProductInput
{
    public function __construct(
        public Uuid $masterProductId,
        public Sku $localSku,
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
