<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Analytics\ValueObject;

final readonly class ExportedReport
{
    public function __construct(
        public string $content,
        public string $contentType,
        public string $filename,
    ) {}
}
