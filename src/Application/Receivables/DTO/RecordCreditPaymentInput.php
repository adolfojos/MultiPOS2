<?php

declare(strict_types=1);

namespace MultiPOS\Application\Receivables\DTO;

use MultiPOS\Domain\Sales\ValueObject\PaymentMethod;
use MultiPOS\Domain\Shared\ValueObject\Money;

final readonly class RecordCreditPaymentInput
{
    public function __construct(
        public PaymentMethod $method,
        public Money $amountPaid,
        public ?string $reference = null,
    ) {}
}
