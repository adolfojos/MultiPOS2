<?php

declare(strict_types=1);

namespace MultiPOS\Application\Catalog\DTO;

final readonly class PaginatedMasterCatalogDTO
{
    /**
     * @param list<MasterProductListItemDTO> $items
     */
    public function __construct(
        public array $items,
        public int $page,
        public int $perPage,
        public int $total,
        public int $totalPages,
        public MasterCatalogCountsDTO $counts,
    ) {}
}
