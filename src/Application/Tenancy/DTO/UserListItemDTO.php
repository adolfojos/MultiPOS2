<?php

declare(strict_types=1);

namespace MultiPOS\Application\Tenancy\DTO;

use MultiPOS\Domain\Tenancy\Entity\User;

final readonly class UserListItemDTO
{
    public function __construct(
        public User $user,
        public ?string $tenantName,
    ) {}
}
