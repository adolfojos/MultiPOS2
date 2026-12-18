<?php

declare(strict_types=1);

namespace MultiPOS\Application\Tenancy\UseCase;

use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\AuthorizationException;
use MultiPOS\Domain\Shared\Exception\DomainException;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Email;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Contract\PasswordHasherInterface;
use MultiPOS\Domain\Tenancy\Contract\UserRepositoryInterface;
use MultiPOS\Domain\Tenancy\Entity\User;
use MultiPOS\Domain\Tenancy\ValueObject\PasswordPolicy;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;

final readonly class UpdateUserUseCase
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private PasswordHasherInterface $passwordHasher,
        private AuditLogRepositoryInterface $auditLogRepository,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    public function execute(
        Uuid $actorUserId,
        UserRole $actorRole,
        ?TenantId $actorTenantId,
        Uuid $targetUserId,
        string $fullName,
        Email $email,
        UserRole $newRole,
        ?bool $active = null,
        ?string $newPlainPassword = null,
    ): User {
        if ($actorRole === UserRole::SELLER) {
            throw new AuthorizationException('Los vendedores no tienen permiso para editar usuarios.');
        }

        $target = $this->userRepository->findById($targetUserId);

        if ($target === null) {
            throw new EntityNotFoundException('User', $targetUserId->value);
        }

        if ($actorRole === UserRole::TENANT_ADMIN) {
            if ($actorTenantId === null || $target->tenantId() === null || !$target->tenantId()->equals($actorTenantId)) {
                throw new EntityNotFoundException('User', $targetUserId->value);
            }

            if ($target->role() === UserRole::SUPER_ADMIN || $newRole === UserRole::SUPER_ADMIN) {
                throw new AuthorizationException('No tiene permisos para gestionar o asignar el rol SUPER_ADMIN.');
            }
        } elseif ($target->tenantId() === null && $newRole !== UserRole::SUPER_ADMIN) {
            throw new InvalidValueException('Un usuario de plataforma (SUPER_ADMIN) no puede convertirse en usuario de tienda sin comercio.');
        } elseif ($target->tenantId() !== null && $newRole === UserRole::SUPER_ADMIN) {
            throw new InvalidValueException('Un usuario vinculado a un comercio no puede convertirse en SUPER_ADMIN.');
        }

        $isSelf = $actorUserId->equals($target->id());

        if ($isSelf && $newRole !== $target->role()) {
            throw new DomainException('No puede modificar su propio rol.', 'SELF_ACTION_FORBIDDEN');
        }

        if ($isSelf && $active === false) {
            throw new DomainException('No puede desactivar su propia cuenta.', 'SELF_ACTION_FORBIDDEN');
        }

        $willBeActive = $active ?? $target->isActive();
        $losesAdminPrivilege = ($target->isActive() && !$willBeActive) || ($newRole !== $target->role());

        if ($losesAdminPrivilege) {
            $this->assertNotLastActiveAdmin($target);
        }

        if (!$target->email()->equals($email)) {
            $existingByEmail = $this->userRepository->findByEmail($email);

            if ($existingByEmail !== null && !$existingByEmail->id()->equals($target->id())) {
                throw new InvalidValueException(sprintf('El correo %s ya esta en uso por otro usuario.', $email->value));
            }
        }

        $passwordChanged = false;

        if ($newPlainPassword !== null && $newPlainPassword !== '') {
            PasswordPolicy::assertStrong($newPlainPassword);
            $target->changePasswordHash($this->passwordHasher->hash($newPlainPassword));
            $passwordChanged = true;
        }

        $previousRole = $target->role()->value;
        $target->updateProfile($fullName, $email, $newRole);

        if ($active !== null) {
            if ($active) {
                $target->activate();
            } else {
                $target->deactivate();
            }
        }

        $this->userRepository->save($target);

        $this->auditLogRepository->append(new AuditLog(
            id: $this->uuidGenerator->generate(),
            tenantId: $target->tenantId(),
            actorUserId: $actorUserId,
            action: 'USER_UPDATED',
            entityType: 'User',
            entityId: $target->id()->value,
            metadata: [
                'email' => $target->email()->value,
                'previous_role' => $previousRole,
                'role' => $target->role()->value,
                'active' => $target->isActive(),
                'password_changed' => $passwordChanged,
            ],
            occurredAt: $this->clock->now(),
        ));

        return $target;
    }

    private function assertNotLastActiveAdmin(User $target): void
    {
        if (!$target->isActive()) {
            return;
        }

        if ($target->role() === UserRole::SUPER_ADMIN) {
            $activeSupers = 0;

            foreach ($this->userRepository->findAll() as $u) {
                if ($u->role() === UserRole::SUPER_ADMIN && $u->isActive()) {
                    ++$activeSupers;
                }
            }

            if ($activeSupers <= 1) {
                throw new DomainException(
                    'Debe permanecer al menos un Super Administrador activo en la plataforma.',
                    'LAST_SUPER_ADMIN_REQUIRED',
                );
            }

            return;
        }

        if ($target->role() === UserRole::TENANT_ADMIN && $target->tenantId() !== null) {
            $activeTenantAdmins = 0;

            foreach ($this->userRepository->findByTenant($target->tenantId()) as $u) {
                if ($u->role() === UserRole::TENANT_ADMIN && $u->isActive()) {
                    ++$activeTenantAdmins;
                }
            }

            if ($activeTenantAdmins <= 1) {
                throw new DomainException(
                    'Debe permanecer al menos un Administrador activo en el comercio.',
                    'LAST_TENANT_ADMIN_REQUIRED',
                );
            }
        }
    }
}
