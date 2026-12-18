<?php

declare(strict_types=1);

namespace MultiPOS\Application\Import\DTO;

final readonly class ImportCommitRowIssueDTO
{
    public function __construct(
        public int $rowNumber,
        public string $identifier,
        public string $name,
        public string $status,
        public string $reason,
    ) {}
}
