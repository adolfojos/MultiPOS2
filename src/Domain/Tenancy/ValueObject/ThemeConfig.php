<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Tenancy\ValueObject;

use MultiPOS\Domain\Shared\Exception\InvalidValueException;

final readonly class ThemeConfig
{
    public function __construct(
        public string $primaryColor = '#0f766e',
        public ?string $logoUrl = null,
        public bool $darkModeEnabled = false,
    ) {
        if (preg_match('/^#[0-9a-fA-F]{6}$/', $this->primaryColor) !== 1) {
            throw new InvalidValueException(
                sprintf('Color primario hexadecimal invalido: "%s".', $this->primaryColor),
            );
        }
    }
}
