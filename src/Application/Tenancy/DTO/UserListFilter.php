<?php

declare(strict_types=1);

namespace MultiPOS\Application\Tenancy\DTO;

use MultiPOS\Domain\Tenancy\ValueObject\UserRole;

final readonly class UserListFilter
{
    public function __construct(
        public ?string $search = null,
        public ?UserRole $role = null,
        public string $status = 'all',
        public ?string $tenantScope = null,
    ) {}
}
