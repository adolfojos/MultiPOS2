<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Analytics\ValueObject;

use MultiPOS\Domain\Shared\ValueObject\BimonetaryAmount;

final readonly class InventoryValuation
{
    public function __construct(
        public int $activeProductsCount,
        public int $totalUnitsInStock,
        public int $lowStockProductsCount,
        public BimonetaryAmount $investedCapitalCost,
        public BimonetaryAmount $projectedRetailValue,
        public BimonetaryAmount $projectedNetProfit,
    ) {}
}
