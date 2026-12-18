<?php

declare(strict_types=1);

namespace MultiPOS\Application\Tenancy\UseCase;

use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\AuthorizationException;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Email;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Contract\PasswordHasherInterface;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;
use MultiPOS\Domain\Tenancy\Contract\UserRepositoryInterface;
use MultiPOS\Domain\Tenancy\Entity\User;
use MultiPOS\Domain\Tenancy\ValueObject\PasswordPolicy;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;

final readonly class CreateUserUseCase
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private TenantRepositoryInterface $tenantRepository,
        private PasswordHasherInterface $passwordHasher,
        private AuditLogRepositoryInterface $auditLogRepository,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    public function execute(
        Uuid $actorUserId,
        UserRole $actorRole,
        ?TenantId $actorTenantId,
        string $fullName,
        Email $email,
        string $plainPassword,
        UserRole $targetRole,
        ?TenantId $requestedTenantId = null,
        bool $active = true,
    ): User {
        if ($actorRole === UserRole::SELLER) {
            throw new AuthorizationException('Los vendedores no tienen permiso para crear usuarios.');
        }

        if ($actorRole === UserRole::TENANT_ADMIN) {
            if ($actorTenantId === null) {
                throw new AuthorizationException('Se requiere un comercio activo para crear usuarios.');
            }

            if ($targetRole === UserRole::SUPER_ADMIN) {
                throw new AuthorizationException('Un Administrador de comercio no puede crear usuarios SUPER_ADMIN.');
            }

            if ($requestedTenantId !== null && !$requestedTenantId->equals($actorTenantId)) {
                throw new AuthorizationException('No puede crear usuarios en otro comercio.');
            }

            $effectiveTenantId = $actorTenantId;
        } else {
            // SUPER_ADMIN
            if ($targetRole === UserRole::SUPER_ADMIN) {
                $effectiveTenantId = null;
            } else {
                if ($requestedTenantId === null) {
                    throw new InvalidValueException('Debe seleccionar un comercio para usuarios Administrador o Vendedor.');
                }

                if ($this->tenantRepository->findById($requestedTenantId) === null) {
                    throw new EntityNotFoundException('Tenant', $requestedTenantId->value());
                }

                $effectiveTenantId = $requestedTenantId;
            }
        }

        PasswordPolicy::assertStrong($plainPassword);

        if ($this->userRepository->findByEmail($email) !== null) {
            throw new InvalidValueException(sprintf('El correo %s ya esta registrado.', $email->value));
        }

        $now = $this->clock->now();
        $user = new User(
            id: $this->uuidGenerator->generate(),
            tenantId: $effectiveTenantId,
            fullName: $fullName,
            email: $email,
            passwordHash: $this->passwordHasher->hash($plainPassword),
            role: $targetRole,
            active: $active,
            createdAt: $now,
        );

        $this->userRepository->save($user);

        $this->auditLogRepository->append(new AuditLog(
            id: $this->uuidGenerator->generate(),
            tenantId: $effectiveTenantId,
            actorUserId: $actorUserId,
            action: 'USER_CREATED',
            entityType: 'User',
            entityId: $user->id()->value,
            metadata: [
                'email' => $user->email()->value,
                'role' => $user->role()->value,
                'active' => $user->isActive(),
            ],
            occurredAt: $now,
        ));

        return $user;
    }
}
