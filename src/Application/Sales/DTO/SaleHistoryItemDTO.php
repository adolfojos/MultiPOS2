<?php

declare(strict_types=1);

namespace MultiPOS\Application\Sales\DTO;

use MultiPOS\Domain\Receivables\Entity\CreditAccount;
use MultiPOS\Domain\Receivables\Entity\Customer;
use MultiPOS\Domain\Receivables\ValueObject\CreditStatus;
use MultiPOS\Domain\Sales\Entity\Sale;
use MultiPOS\Domain\Shared\ValueObject\Money;

final readonly class SaleHistoryItemDTO
{
    public function __construct(
        public Sale $sale,
        public ?Customer $customer,
        public string $saleCondition,
        public string $paymentSummary,
        public ?CreditAccount $creditAccount,
        public ?CreditStatus $creditStatus,
        public ?Money $creditBalanceUsd,
    ) {}
}
