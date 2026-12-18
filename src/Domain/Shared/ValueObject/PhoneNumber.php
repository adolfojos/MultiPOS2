<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\ValueObject;

use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use Stringable;

final readonly class PhoneNumber implements Stringable
{
    public string $e164;

    public function __construct(string $rawPhone)
    {
        $digits = preg_replace('/\D+/', '', trim($rawPhone));

        if ($digits === null || $digits === '') {
            throw new InvalidValueException(sprintf('Numero de telefono invalido: "%s".', $rawPhone));
        }

        // Normaliza numeros moviles/fijos locales venezolanos (ej. 04141234567 -> 584141234567)
        if (str_starts_with($digits, '0') && strlen($digits) === 11) {
            $digits = '58' . substr($digits, 1);
        }

        if (strlen($digits) < 10 || strlen($digits) > 15) {
            throw new InvalidValueException(
                sprintf('Numero de telefono fuera de rango E.164: "%s".', $rawPhone),
            );
        }

        $this->e164 = '+' . $digits;
    }

    public static function fromString(string $rawPhone): self
    {
        return new self($rawPhone);
    }

    public function toWhatsAppDigits(): string
    {
        return ltrim($this->e164, '+');
    }

    public function equals(self $other): bool
    {
        return $this->e164 === $other->e164;
    }

    public function __toString(): string
    {
        return $this->e164;
    }
}
