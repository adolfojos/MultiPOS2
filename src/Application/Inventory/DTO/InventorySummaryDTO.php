<?php

declare(strict_types=1);

namespace MultiPOS\Application\Inventory\DTO;

final readonly class InventorySummaryDTO
{
    public function __construct(
        public int $totalCount,
        public int $optimalCount,
        public int $lowStockCount,
        public int $outOfStockCount,
    ) {}
}
