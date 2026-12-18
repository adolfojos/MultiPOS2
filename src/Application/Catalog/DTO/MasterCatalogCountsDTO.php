<?php

declare(strict_types=1);

namespace MultiPOS\Application\Catalog\DTO;

final readonly class MasterCatalogCountsDTO
{
    public function __construct(
        public int $all,
        public int $verified,
        public int $pending,
        public int $rejected,
    ) {}
}
