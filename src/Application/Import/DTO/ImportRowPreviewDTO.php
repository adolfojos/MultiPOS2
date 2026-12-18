<?php

declare(strict_types=1);

namespace MultiPOS\Application\Import\DTO;

final readonly class ImportRowPreviewDTO
{
    /**
     * @param list<string> $errors
     * @param array<string, mixed> $normalized
     * @param array<string, mixed>|null $existing
     */
    public function __construct(
        public int $rowNumber,
        public string $status,
        public string $identifier,
        public string $name,
        public array $errors,
        public array $normalized,
        public ?array $existing,
        public string $defaultAction,
    ) {}
}
