<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Analytics\ValueObject;

use MultiPOS\Domain\Sales\ValueObject\PaymentMethod;
use MultiPOS\Domain\Shared\ValueObject\Money;

final readonly class PaymentMethodBreakdown
{
    public function __construct(
        public PaymentMethod $method,
        public Money $totalNativeAmount,
        public Money $totalEquivalentUsd,
        public int $transactionsCount,
    ) {}
}
