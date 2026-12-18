<?php

declare(strict_types=1);

namespace MultiPOS\Application\Receivables\DTO;

use DateTimeImmutable;
use MultiPOS\Domain\Receivables\Entity\Customer;
use MultiPOS\Domain\Shared\ValueObject\BimonetaryAmount;
use MultiPOS\Domain\Shared\ValueObject\Money;

final readonly class CustomerPortfolioItemDTO
{
    public function __construct(
        public Customer $customer,
        public string $portfolioStatus,
        public BimonetaryAmount $balance,
        public ?Money $creditLimitUsd,
        public ?Money $availableCreditUsd,
        public int $activeCreditsCount,
        public int $overdueDays,
        public ?DateTimeImmutable $nextDueDate,
        public ?string $primaryCreditAccountId,
    ) {}
}
