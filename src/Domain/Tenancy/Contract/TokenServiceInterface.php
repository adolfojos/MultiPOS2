<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Tenancy\Contract;

use MultiPOS\Domain\Tenancy\Entity\User;

interface TokenServiceInterface
{
    public function issueForUser(User $user): string;

    public function parseContext(string $token): TenantContextInterface;
}
