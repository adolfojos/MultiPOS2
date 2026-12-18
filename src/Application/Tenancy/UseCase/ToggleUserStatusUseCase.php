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
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Contract\UserRepositoryInterface;
use MultiPOS\Domain\Tenancy\Entity\User;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;

final readonly class ToggleUserStatusUseCase
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private AuditLogRepositoryInterface $auditLogRepository,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    public function execute(
        Uuid $actorUserId,
        UserRole $actorRole,
        ?TenantId $actorTenantId,
        Uuid $targetUserId,
        bool $active,
    ): User {
        if ($actorRole === UserRole::SELLER) {
            throw new AuthorizationException('Los vendedores no tienen permiso para cambiar el estado de usuarios.');
        }

        $target = $this->userRepository->findById($targetUserId);

        if ($target === null) {
            throw new EntityNotFoundException('User', $targetUserId->value);
        }

        if ($actorRole === UserRole::TENANT_ADMIN) {
            if ($actorTenantId === null || $target->tenantId() === null || !$target->tenantId()->equals($actorTenantId)) {
                throw new EntityNotFoundException('User', $targetUserId->value);
            }

            if ($target->role() === UserRole::SUPER_ADMIN) {
                throw new AuthorizationException('No tiene permisos para modificar un SUPER_ADMIN.');
            }
        }

        if (!$active && $actorUserId->equals($target->id())) {
            throw new DomainException('No puede desactivar su propia cuenta.', 'SELF_ACTION_FORBIDDEN');
        }

        if (!$active && $target->isActive()) {
            $this->assertNotLastActiveAdmin($target);
        }

        if ($active) {
            $target->activate();
        } else {
            $target->deactivate();
        }

        $this->userRepository->save($target);

        $this->auditLogRepository->append(new AuditLog(
            id: $this->uuidGenerator->generate(),
            tenantId: $target->tenantId(),
            actorUserId: $actorUserId,
            action: 'USER_STATUS_CHANGED',
            entityType: 'User',
            entityId: $target->id()->value,
            metadata: [
                'email' => $target->email()->value,
                'active' => $target->isActive(),
            ],
            occurredAt: $this->clock->now(),
        ));

        return $target;
    }

    private function assertNotLastActiveAdmin(User $target): void
    {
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
            $activeAdmins = 0;

            foreach ($this->userRepository->findByTenant($target->tenantId()) as $u) {
                if ($u->role() === UserRole::TENANT_ADMIN && $u->isActive()) {
                    ++$activeAdmins;
                }
            }

            if ($activeAdmins <= 1) {
                throw new DomainException(
                    'Debe permanecer al menos un Administrador activo en el comercio.',
                    'LAST_TENANT_ADMIN_REQUIRED',
                );
            }
        }
    }
}
