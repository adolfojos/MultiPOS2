<?php

declare(strict_types=1);

namespace MultiPOS\Application\Sales\DTO;

use DateTimeImmutable;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class RecordSaleInput
{
    /**
     * @param non-empty-list<SaleItemInput> $items
     * @param non-empty-list<SalePaymentInput> $payments
     */
    public function __construct(
        public array $items,
        public array $payments,
        public ?Uuid $customerId = null,
        public ?DateTimeImmutable $creditDueDate = null,
    ) {}
}
