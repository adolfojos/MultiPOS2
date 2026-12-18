<?php

declare(strict_types=1);

namespace MultiPOS\Application\Tenancy\UseCase;

use MultiPOS\Application\Tenancy\DTO\DeleteUserResultDTO;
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

final readonly class DeleteUserUseCase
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
    ): DeleteUserResultDTO {
        if ($actorRole === UserRole::SELLER) {
            throw new AuthorizationException('Los vendedores no tienen permiso para eliminar usuarios.');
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
                throw new AuthorizationException('No tiene permisos para eliminar un SUPER_ADMIN.');
            }
        }

        if ($actorUserId->equals($target->id())) {
            throw new DomainException('No puede eliminar ni dar de baja su propia cuenta.', 'SELF_ACTION_FORBIDDEN');
        }

        if ($target->isActive()) {
            $this->assertNotLastActiveAdmin($target);
        }

        $hasHistory = $this->userRepository->hasOperationalHistory($target->id());
        $now = $this->clock->now();

        if ($hasHistory) {
            $target->deactivate();
            $this->userRepository->save($target);

            $this->auditLogRepository->append(new AuditLog(
                id: $this->uuidGenerator->generate(),
                tenantId: $target->tenantId(),
                actorUserId: $actorUserId,
                action: 'USER_DEACTIVATED',
                entityType: 'User',
                entityId: $target->id()->value,
                metadata: [
                    'email' => $target->email()->value,
                    'reason' => 'Baja logica por historial operativo asociado',
                ],
                occurredAt: $now,
            ));

            return new DeleteUserResultDTO(
                userId: $target->id()->value,
                mode: 'DEACTIVATED',
                message: 'El usuario tiene historial operativo registrado; fue desactivado permanentemente para preservar la trazabilidad contable.',
            );
        }

        $this->userRepository->delete($target->id());

        $this->auditLogRepository->append(new AuditLog(
            id: $this->uuidGenerator->generate(),
            tenantId: $target->tenantId(),
            actorUserId: $actorUserId,
            action: 'USER_DELETED',
            entityType: 'User',
            entityId: $target->id()->value,
            metadata: [
                'email' => $target->email()->value,
                'role' => $target->role()->value,
            ],
            occurredAt: $now,
        ));

        return new DeleteUserResultDTO(
            userId: $target->id()->value,
            mode: 'DELETED',
            message: 'Usuario eliminado correctamente.',
        );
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
