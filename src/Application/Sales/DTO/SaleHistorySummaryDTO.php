<?php

declare(strict_types=1);

namespace MultiPOS\Application\Sales\DTO;

use MultiPOS\Domain\Shared\ValueObject\Money;

final readonly class SaleHistorySummaryDTO
{
    public function __construct(
        public int $totalCount,
        public int $completedCount,
        public int $voidedCount,
        public int $creditCount,
        public int $cashCount,
        public Money $completedTotalUsd,
        public Money $completedTotalVes,
        public Money $voidedTotalUsd,
        public Money $voidedTotalVes,
        public Money $creditTotalUsd,
    ) {}
}
