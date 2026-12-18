<?php

declare(strict_types=1);

namespace MultiPOS\Application\Sales\DTO;

use MultiPOS\Domain\Sales\ValueObject\PaymentMethod;
use MultiPOS\Domain\Shared\ValueObject\Money;

final readonly class SalePaymentInput
{
    public function __construct(
        public PaymentMethod $method,
        public Money $amount,
        public ?string $reference = null,
    ) {}
}
