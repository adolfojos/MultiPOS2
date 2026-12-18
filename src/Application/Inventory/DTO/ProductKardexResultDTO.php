<?php

declare(strict_types=1);

namespace MultiPOS\Application\Inventory\DTO;

use MultiPOS\Domain\Inventory\ValueObject\ResolvedProductSnapshot;

final readonly class ProductKardexResultDTO
{
    /**
     * @param list<StockMovementDetailDTO> $movements
     */
    public function __construct(
        public ResolvedProductSnapshot $snapshot,
        public array $movements,
    ) {}
}
