<?php

declare(strict_types=1);

namespace MultiPOS\Application\Receivables\DTO;

use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;

final readonly class CustomerDetailDTO
{
    /**
     * @param list<CustomerCreditRecordDTO> $credits
     */
    public function __construct(
        public CustomerPortfolioItemDTO $summary,
        public ExchangeRate $currentRate,
        public array $credits,
    ) {}
}
