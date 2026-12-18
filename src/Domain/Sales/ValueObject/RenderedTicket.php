<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Sales\ValueObject;

final readonly class RenderedTicket
{
    public function __construct(
        public string $content,
        public string $contentType,
        public string $filename,
    ) {}
}
