<?php

declare(strict_types=1);

namespace MultiPOS\Application\Import\DTO;

final readonly class ImportPreviewResultDTO
{
    /**
     * @param list<ImportRowPreviewDTO> $rows
     */
    public function __construct(
        public string $catalogType,
        public string $filename,
        public int $totalRows,
        public int $validCount,
        public int $duplicateCount,
        public int $errorCount,
        public array $rows,
    ) {}
}
