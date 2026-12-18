<?php

declare(strict_types=1);

namespace MultiPOS\Application\Sales\DTO;

use MultiPOS\Domain\Receivables\Entity\CreditAccount;
use MultiPOS\Domain\Sales\Entity\Sale;

final readonly class RecordSaleResultDTO
{
    public function __construct(
        public Sale $sale,
        public ?CreditAccount $creditAccount,
    ) {}
}
