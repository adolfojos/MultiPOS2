<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Tenancy\Contract;

use MultiPOS\Domain\Shared\ValueObject\Email;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Entity\User;

interface UserRepositoryInterface
{
    public function findById(Uuid $userId): ?User;

    public function findByEmail(Email $email): ?User;

    /**
     * @return list<User>
     */
    public function findByTenant(TenantId $tenantId): array;

    /**
     * @return list<User>
     */
    public function findAll(): array;

    public function hasOperationalHistory(Uuid $userId): bool;

    public function save(User $user): void;

    public function delete(Uuid $userId): void;
}
