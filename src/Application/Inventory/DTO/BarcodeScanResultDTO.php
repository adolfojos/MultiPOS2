<?php

declare(strict_types=1);

namespace MultiPOS\Application\Inventory\DTO;

use MultiPOS\Domain\Catalog\Entity\MasterProduct;
use MultiPOS\Domain\Inventory\ValueObject\ResolvedProductSnapshot;

final readonly class BarcodeScanResultDTO
{
    public function __construct(
        public string $matchType,
        public ?ResolvedProductSnapshot $localProduct,
        public ?MasterProduct $masterCandidate,
    ) {}
}
