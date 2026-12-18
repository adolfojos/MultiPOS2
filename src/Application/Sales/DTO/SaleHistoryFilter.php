<?php

declare(strict_types=1);

namespace MultiPOS\Application\Sales\DTO;

use MultiPOS\Domain\Sales\ValueObject\PaymentMethod;
use MultiPOS\Domain\Shared\ValueObject\DateRange;
use MultiPOS\Domain\Shared\ValueObject\Money;

final readonly class SaleHistoryFilter
{
    public function __construct(
        public ?string $search = null,
        public ?DateRange $range = null,
        public string $status = 'all',
        public ?PaymentMethod $paymentMethod = null,
        public ?Money $minUsd = null,
        public ?Money $maxUsd = null,
        public int $page = 1,
        public int $perPage = 15,
    ) {}
}
