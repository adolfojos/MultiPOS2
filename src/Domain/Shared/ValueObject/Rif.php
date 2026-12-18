<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\ValueObject;

use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use Stringable;

final readonly class Rif implements Stringable
{
    public string $value;

    public function __construct(string $value)
    {
        $clean = strtoupper(str_replace([' ', '.'], '', trim($value)));

        if (preg_match('/^([VEJGPC])-?(\d{8})-?(\d)$/', $clean, $matches) !== 1) {
            throw new InvalidValueException(
                sprintf('RIF venezolano invalido (formato esperado ej. J-12345678-9): "%s".', $value),
            );
        }

        $this->value = sprintf('%s-%s-%s', $matches[1], $matches[2], $matches[3]);
    }

    public static function fromString(string $value): self
    {
        return new self($value);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
