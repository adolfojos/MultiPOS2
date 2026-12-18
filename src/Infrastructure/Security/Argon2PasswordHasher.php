<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Security;

use MultiPOS\Domain\Tenancy\Contract\PasswordHasherInterface;

final readonly class Argon2PasswordHasher implements PasswordHasherInterface
{
    public function hash(string $plainPassword): string
    {
        $algorithm = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;

        return password_hash($plainPassword, $algorithm);
    }

    public function verify(string $plainPassword, string $passwordHash): bool
    {
        return password_verify($plainPassword, $passwordHash);
    }
}
