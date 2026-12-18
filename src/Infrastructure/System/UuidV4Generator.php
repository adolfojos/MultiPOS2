<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\System;

use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class UuidV4Generator implements UuidGeneratorInterface
{
    public function generate(): Uuid
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        $hex = bin2hex($bytes);
        $formatted = sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );

        return Uuid::fromString($formatted);
    }
}
