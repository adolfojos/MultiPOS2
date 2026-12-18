<?php

declare(strict_types=1);

namespace MultiPOS\Application\Receivables\DTO;

final readonly class PaginatedCustomersDTO
{
    /**
     * @param list<CustomerPortfolioItemDTO> $items
     */
    public function __construct(
        public array $items,
        public int $page,
        public int $perPage,
        public int $total,
        public int $totalPages,
    ) {}
}
