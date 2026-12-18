<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Analytics\ValueObject;

use DateTimeImmutable;
use MultiPOS\Domain\Shared\ValueObject\BimonetaryAmount;

final readonly class DailyMetrics
{
    public function __construct(
        public DateTimeImmutable $date,
        public int $completedSalesCount,
        public int $voidedSalesCount,
        public BimonetaryAmount $grossSales,
        public BimonetaryAmount $costOfGoodsSold,
        public BimonetaryAmount $netProfit,
        public BimonetaryAmount $creditIssued,
        public BimonetaryAmount $creditCollected,
    ) {}
}
