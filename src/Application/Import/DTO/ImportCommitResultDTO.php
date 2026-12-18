<?php

declare(strict_types=1);

namespace MultiPOS\Application\Import\DTO;

final readonly class ImportCommitResultDTO
{
    /**
     * @param list<ImportCommitRowIssueDTO> $issues
     */
    public function __construct(
        public int $createdCount,
        public int $updatedCount,
        public int $stockAddedCount,
        public int $skippedCount,
        public int $errorCount,
        public array $issues,
    ) {}
}
