<?php

declare(strict_types=1);

namespace MultiPOS\Application\Receivables\DTO;

use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;

final readonly class CreditAccountListResultDTO
{
    /**
     * @param list<CreditAccountListItemDTO> $items
     */
    public function __construct(
        public array $items,
        public CreditAccountSummaryDTO $summary,
        public ExchangeRate $currentRate,
    ) {}
}
