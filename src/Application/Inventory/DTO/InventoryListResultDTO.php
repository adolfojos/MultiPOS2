<?php

declare(strict_types=1);

namespace MultiPOS\Application\Inventory\DTO;

final readonly class InventoryListResultDTO
{
    /**
     * @param list<InventoryListItemDTO> $items
     */
    public function __construct(
        public array $items,
        public InventorySummaryDTO $summary,
    ) {}
}
