<?php

declare(strict_types=1);

namespace MultiPOS\Application\Sales\DTO;

final readonly class PaginatedSalesHistoryDTO
{
    /**
     * @param list<SaleHistoryItemDTO> $items
     */
    public function __construct(
        public array $items,
        public SaleHistorySummaryDTO $summary,
        public int $page,
        public int $perPage,
        public int $total,
        public int $totalPages,
    ) {}
}
