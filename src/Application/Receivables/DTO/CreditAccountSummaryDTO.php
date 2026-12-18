<?php

declare(strict_types=1);

namespace MultiPOS\Application\Receivables\DTO;

use MultiPOS\Domain\Shared\ValueObject\BimonetaryAmount;

final readonly class CreditAccountSummaryDTO
{
    public function __construct(
        public int $totalCount,
        public int $pendingCount,
        public int $paidCount,
        public int $overdueCount,
        public BimonetaryAmount $pendingTotal,
    ) {}
}
