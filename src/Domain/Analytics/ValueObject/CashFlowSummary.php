<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Analytics\ValueObject;

use MultiPOS\Domain\Shared\ValueObject\BimonetaryAmount;
use MultiPOS\Domain\Shared\ValueObject\DateRange;

final readonly class CashFlowSummary
{
    /**
     * @param list<PaymentMethodBreakdown> $byPaymentMethod
     */
    public function __construct(
        public DateRange $range,
        public BimonetaryAmount $totalInflow,
        public BimonetaryAmount $totalCreditPending,
        public array $byPaymentMethod,
        public ?BimonetaryAmount $cashSalesInflow = null,
        public int $cashSalesCount = 0,
        public ?BimonetaryAmount $creditCollectionsInflow = null,
        public int $creditCollectionsCount = 0,
    ) {}
}
