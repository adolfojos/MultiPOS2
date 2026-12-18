<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Tenancy\ValueObject;

enum UserRole: string
{
    case SUPER_ADMIN = 'SUPER_ADMIN';
    case TENANT_ADMIN = 'TENANT_ADMIN';
    case SELLER = 'SELLER';

    public function isPlatformRole(): bool
    {
        return $this === self::SUPER_ADMIN;
    }

    public function canManageTenantSettings(): bool
    {
        return $this === self::TENANT_ADMIN;
    }

    public function canCurateMasterCatalog(): bool
    {
        return $this === self::SUPER_ADMIN;
    }

    public function label(): string
    {
        return match ($this) {
            self::SUPER_ADMIN => 'Super Administrador',
            self::TENANT_ADMIN => 'Administrador',
            self::SELLER => 'Vendedor',
        };
    }
}
