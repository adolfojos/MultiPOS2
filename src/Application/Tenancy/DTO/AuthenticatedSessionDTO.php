<?php

declare(strict_types=1);

namespace MultiPOS\Application\Tenancy\DTO;

use MultiPOS\Domain\Tenancy\Entity\Tenant;
use MultiPOS\Domain\Tenancy\Entity\User;

final readonly class AuthenticatedSessionDTO
{
    public function __construct(
        public string $token,
        public User $user,
        public ?Tenant $tenant,
    ) {}
}
