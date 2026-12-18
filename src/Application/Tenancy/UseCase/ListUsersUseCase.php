<?php

declare(strict_types=1);

namespace MultiPOS\Application\Tenancy\UseCase;

use MultiPOS\Application\Tenancy\DTO\UserListFilter;
use MultiPOS\Application\Tenancy\DTO\UserListItemDTO;
use MultiPOS\Application\Tenancy\DTO\UserListResultDTO;
use MultiPOS\Application\Tenancy\DTO\UserListSummaryDTO;
use MultiPOS\Domain\Shared\Exception\AuthorizationException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;
use MultiPOS\Domain\Tenancy\Contract\UserRepositoryInterface;
use MultiPOS\Domain\Tenancy\Entity\User;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;

final readonly class ListUsersUseCase
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private TenantRepositoryInterface $tenantRepository,
    ) {}

    public function execute(
        UserRole $actorRole,
        ?TenantId $actorTenantId,
        UserListFilter $filter,
    ): UserListResultDTO {
        if ($actorRole === UserRole::SELLER) {
            throw new AuthorizationException('Los vendedores no tienen permiso para consultar usuarios.');
        }

        $tenantNames = [];

        if ($actorRole === UserRole::SUPER_ADMIN) {
            foreach ($this->tenantRepository->findAll() as $tenant) {
                $tenantNames[$tenant->id()->value()] = $tenant->businessName();
            }

            $allUsers = $this->userRepository->findAll();
        } else {
            if ($actorTenantId === null) {
                throw new AuthorizationException('Se requiere un comercio activo para listar usuarios.');
            }

            $tenant = $this->tenantRepository->findById($actorTenantId);

            if ($tenant !== null) {
                $tenantNames[$tenant->id()->value()] = $tenant->businessName();
            }

            $allUsers = $this->userRepository->findByTenant($actorTenantId);
        }

        $total = 0;
        $active = 0;
        $inactive = 0;
        $superAdmins = 0;
        $tenantAdmins = 0;
        $sellers = 0;

        foreach ($allUsers as $u) {
            ++$total;

            if ($u->isActive()) {
                ++$active;
            } else {
                ++$inactive;
            }

            match ($u->role()) {
                UserRole::SUPER_ADMIN => ++$superAdmins,
                UserRole::TENANT_ADMIN => ++$tenantAdmins,
                UserRole::SELLER => ++$sellers,
            };
        }

        $query = $filter->search !== null && trim($filter->search) !== ''
            ? mb_strtolower(trim($filter->search))
            : null;
        $statusNorm = strtolower($filter->status);

        $items = [];

        foreach ($allUsers as $user) {
            $tenantKey = $user->tenantId()?->value();
            $tenantName = $tenantKey !== null ? ($tenantNames[$tenantKey] ?? null) : null;

            if (!$this->matches($user, $tenantName, $filter, $query, $statusNorm, $actorRole)) {
                continue;
            }

            $items[] = new UserListItemDTO(
                user: $user,
                tenantName: $tenantName,
            );
        }

        return new UserListResultDTO(
            items: $items,
            summary: new UserListSummaryDTO(
                total: $total,
                active: $active,
                inactive: $inactive,
                superAdmins: $superAdmins,
                tenantAdmins: $tenantAdmins,
                sellers: $sellers,
            ),
        );
    }

    private function matches(
        User $user,
        ?string $tenantName,
        UserListFilter $filter,
        ?string $query,
        string $statusNorm,
        UserRole $actorRole,
    ): bool {
        if ($filter->role !== null && $user->role() !== $filter->role) {
            return false;
        }

        $statusOk = match ($statusNorm) {
            'active' => $user->isActive(),
            'inactive' => !$user->isActive(),
            default => true,
        };

        if (!$statusOk) {
            return false;
        }

        if ($actorRole === UserRole::SUPER_ADMIN && $filter->tenantScope !== null && trim($filter->tenantScope) !== '') {
            $scope = trim($filter->tenantScope);

            if ($scope === 'platform') {
                if ($user->tenantId() !== null) {
                    return false;
                }
            } elseif ($user->tenantId() === null || $user->tenantId()->value() !== $scope) {
                return false;
            }
        }

        if ($query !== null) {
            $haystack = mb_strtolower(implode(' ', array_filter([
                $user->fullName(),
                $user->email()->value,
                $user->role()->label(),
                $tenantName,
            ])));

            if (!str_contains($haystack, $query)) {
                return false;
            }
        }

        return true;
    }
}
