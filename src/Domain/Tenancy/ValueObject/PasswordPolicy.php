<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Tenancy\ValueObject;

use MultiPOS\Domain\Shared\Exception\InvalidValueException;

final readonly class PasswordPolicy
{
    public const int MIN_LENGTH = 8;

    public static function assertStrong(string $plainPassword): void
    {
        if (mb_strlen($plainPassword) < self::MIN_LENGTH) {
            throw new InvalidValueException(
                sprintf('La contrasena debe tener al menos %d caracteres.', self::MIN_LENGTH),
            );
        }

        if (preg_match('/[A-Za-z]/', $plainPassword) !== 1 || preg_match('/\d/', $plainPassword) !== 1) {
            throw new InvalidValueException(
                'La contrasena debe incluir al menos una letra y un numero.',
            );
        }
    }
}
