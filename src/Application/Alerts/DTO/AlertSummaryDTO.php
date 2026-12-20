<?php

declare(strict_types=1);

namespace MultiPOS\Application\Alerts\DTO;

final readonly class AlertSummaryDTO
{
    /**
     * @param array<string, int> $byCategory
     * @param list<AlertItemDTO> $items
     */
    public function __construct(
        public string $scope,
        public int $total,
        public int $critical,
        public int $warning,
        public array $byCategory,
        public array $items,
        public string $generatedAt,
    ) {}
}
