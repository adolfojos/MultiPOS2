<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Tenancy\Entity;

use DateTimeImmutable;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Email;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;

final class User
{
    private string $fullName;

    public function __construct(
        private readonly Uuid $id,
        private readonly ?TenantId $tenantId,
        string $fullName,
        private Email $email,
        private string $passwordHash,
        private UserRole $role,
        private bool $active,
        private readonly DateTimeImmutable $createdAt,
        private ?DateTimeImmutable $lastLoginAt = null,
    ) {
        $trimmed = trim($fullName);

        if ($trimmed === '') {
            throw new InvalidValueException('El nombre del usuario no puede estar vacio.');
        }

        self::assertRoleTenantConsistency($role, $tenantId);

        if ($passwordHash === '') {
            throw new InvalidValueException('El hash de contrasena no puede estar vacio.');
        }

        $this->fullName = $trimmed;
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function tenantId(): ?TenantId
    {
        return $this->tenantId;
    }

    public function fullName(): string
    {
        return $this->fullName;
    }

    public function email(): Email
    {
        return $this->email;
    }

    public function passwordHash(): string
    {
        return $this->passwordHash;
    }

    public function role(): UserRole
    {
        return $this->role;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function lastLoginAt(): ?DateTimeImmutable
    {
        return $this->lastLoginAt;
    }

    public function updateProfile(string $fullName, Email $email, UserRole $role): void
    {
        $trimmed = trim($fullName);

        if ($trimmed === '') {
            throw new InvalidValueException('El nombre del usuario no puede estar vacio.');
        }

        self::assertRoleTenantConsistency($role, $this->tenantId);

        $this->fullName = $trimmed;
        $this->email = $email;
        $this->role = $role;
    }

    public function changePasswordHash(string $newHash): void
    {
        if ($newHash === '') {
            throw new InvalidValueException('El nuevo hash de contrasena no puede estar vacio.');
        }

        $this->passwordHash = $newHash;
    }

    public function recordLogin(DateTimeImmutable $at): void
    {
        $this->lastLoginAt = $at;
    }

    public function deactivate(): void
    {
        $this->active = false;
    }

    public function activate(): void
    {
        $this->active = true;
    }

    private static function assertRoleTenantConsistency(UserRole $role, ?TenantId $tenantId): void
    {
        if ($role === UserRole::SUPER_ADMIN && $tenantId !== null) {
            throw new InvalidValueException('Un usuario SUPER_ADMIN no debe estar vinculado a un tenant especifico.');
        }

        if ($role !== UserRole::SUPER_ADMIN && $tenantId === null) {
            throw new InvalidValueException('Los usuarios de tienda (TENANT_ADMIN / SELLER) requieren un TenantId.');
        }
    }
}
