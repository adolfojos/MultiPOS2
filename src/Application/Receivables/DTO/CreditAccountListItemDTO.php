<?php

declare(strict_types=1);

namespace MultiPOS\Application\Receivables\DTO;

use MultiPOS\Domain\Receivables\Entity\CreditAccount;
use MultiPOS\Domain\Receivables\Entity\Customer;
use MultiPOS\Domain\Receivables\ValueObject\CreditStatus;
use MultiPOS\Domain\Shared\ValueObject\BimonetaryAmount;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;

final readonly class CreditAccountListItemDTO
{
    public function __construct(
        public CreditAccount $account,
        public ?Customer $customer,
        public ?string $invoiceNumber,
        public ?ExchangeRate $saleAppliedRate,
        public CreditStatus $effectiveStatus,
        public int $overdueDays,
        public BimonetaryAmount $balance,
    ) {}
}
