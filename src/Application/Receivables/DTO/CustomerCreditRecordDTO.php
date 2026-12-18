<?php

declare(strict_types=1);

namespace MultiPOS\Application\Receivables\DTO;

use MultiPOS\Domain\Receivables\Entity\CreditAccount;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;

final readonly class CustomerCreditRecordDTO
{
    public function __construct(
        public CreditAccount $account,
        public string $invoiceNumber,
        public ?ExchangeRate $saleAppliedRate,
        public int $overdueDays,
    ) {}
}
