<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\ValueObject;

use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use Stringable;

final readonly class Barcode implements Stringable
{
    public string $value;

    public bool $isGenericOrInternal;

    public function __construct(string $value, bool $allowLegacyStored = false)
    {
        $normalized = preg_replace('/\s+/', '', trim($value));

        if ($normalized === null || $normalized === '') {
            throw new InvalidValueException('El codigo de barras no puede estar vacio.');
        }

        $upper = strtoupper($normalized);

        if (preg_match('/^INT-[A-Z0-9]{4,24}$/', $upper) === 1) {
            $this->value = $upper;
            $this->isGenericOrInternal = true;

            return;
        }

        $isNumericFormat = preg_match('/^\d{8}$|^\d{12,14}$/', $normalized) === 1;
        $isPlaceholder = $isNumericFormat && self::isGenericPlaceholderDigits($normalized);
        $isValidGs1 = $isNumericFormat && !$isPlaceholder && self::hasValidGs1Checksum($normalized);

        if ($isValidGs1) {
            $this->value = $normalized;
            $this->isGenericOrInternal = false;

            return;
        }

        if ($allowLegacyStored) {
            $this->value = $normalized;
            $this->isGenericOrInternal = true;

            return;
        }

        if ($isPlaceholder) {
            throw new InvalidValueException(
                sprintf(
                    'Codigo EAN generico no permitido ("%s"). Ingrese un EAN/UPC real o marque el producto como "Sin EAN / Interno".',
                    $normalized,
                ),
            );
        }

        if (!$isNumericFormat) {
            throw new InvalidValueException(
                sprintf('Codigo de barras EAN/UPC invalido (se requieren 8, 12, 13 o 14 digitos): "%s".', $value),
            );
        }

        throw new InvalidValueException(
            sprintf('Digito verificador GS1 invalido para el codigo de barras "%s".', $normalized),
        );
    }

    public static function fromString(string $value): self
    {
        return new self($value, false);
    }

    public static function fromStored(string $value): self
    {
        return new self($value, true);
    }

    public static function internalFromUuid(Uuid $uuid): self
    {
        $clean = strtoupper(str_replace('-', '', $uuid->value));

        return new self('INT-' . substr($clean, 0, 10), false);
    }

    public function isGenericOrInternal(): bool
    {
        return $this->isGenericOrInternal;
    }

    public function classification(): string
    {
        return $this->isGenericOrInternal ? 'GENERIC_INTERNAL' : 'VALID_EAN';
    }

    public function classificationLabel(): string
    {
        return $this->isGenericOrInternal ? 'Sin EAN / Interno' : 'EAN válido';
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }

    private static function isGenericPlaceholderDigits(string $digits): bool
    {
        // Todos los digitos iguales (ej. 0000000000000, 11111111, 9999999999999)
        if (preg_match('/^(\d)\1+$/', $digits) === 1) {
            return true;
        }

        // Secuencias triviales obvias (ej. 12345678, 1234567890128)
        if (str_starts_with('12345678901234', substr($digits, 0, -1))) {
            return true;
        }

        return false;
    }

    private static function hasValidGs1Checksum(string $digits): bool
    {
        $length = strlen($digits);
        $checkDigit = (int) $digits[$length - 1];
        $sum = 0;

        for ($i = $length - 2, $pos = 1; $i >= 0; --$i, ++$pos) {
            $digit = (int) $digits[$i];
            $sum += ($pos % 2 === 1) ? $digit * 3 : $digit;
        }

        $expected = (10 - ($sum % 10)) % 10;

        return $checkDigit === $expected;
    }
}
