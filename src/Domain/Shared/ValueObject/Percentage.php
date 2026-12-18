<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\ValueObject;

use MultiPOS\Domain\Shared\Exception\InvalidValueException;

final readonly class Percentage
{
    public const int BASIS_POINTS_SCALE = 100;

    private const string DECIMAL_PATTERN = '/^(-)?(\d+)(?:\.(\d{1,2}))?$/';

    public function __construct(
        public int $basisPoints,
    ) {
        if ($this->basisPoints < 0) {
            throw new InvalidValueException('El porcentaje no puede ser negativo.');
        }
    }

    public static function zero(): self
    {
        return new self(0);
    }

    public static function fromBasisPoints(int $basisPoints): self
    {
        return new self($basisPoints);
    }

    public static function fromDecimalString(string $percentage): self
    {
        $trimmed = trim($percentage);

        if (preg_match(self::DECIMAL_PATTERN, $trimmed, $matches) !== 1 || $matches[1] === '-') {
            throw new InvalidValueException(sprintf('Porcentaje invalido: "%s".', $percentage));
        }

        $whole = (int) $matches[2];
        $fraction = isset($matches[3]) ? (int) str_pad($matches[3], 2, '0', STR_PAD_RIGHT) : 0;

        return new self(($whole * self::BASIS_POINTS_SCALE) + $fraction);
    }

    public function toDecimalString(): string
    {
        $whole = intdiv($this->basisPoints, self::BASIS_POINTS_SCALE);
        $fraction = $this->basisPoints % self::BASIS_POINTS_SCALE;

        return sprintf('%d.%02d', $whole, $fraction);
    }

    public function equals(self $other): bool
    {
        return $this->basisPoints === $other->basisPoints;
    }
}
