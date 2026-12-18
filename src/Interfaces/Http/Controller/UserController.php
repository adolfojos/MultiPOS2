<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http\Controller;

use MultiPOS\Application\Tenancy\DTO\UserListFilter;
use MultiPOS\Application\Tenancy\UseCase\CreateUserUseCase;
use MultiPOS\Application\Tenancy\UseCase\DeleteUserUseCase;
use MultiPOS\Application\Tenancy\UseCase\ListUsersUseCase;
use MultiPOS\Application\Tenancy\UseCase\ToggleUserStatusUseCase;
use MultiPOS\Application\Tenancy\UseCase\UpdateUserUseCase;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Email;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;
use MultiPOS\Interfaces\Http\JsonResponder;
use MultiPOS\Interfaces\Http\Request;
use MultiPOS\Interfaces\Http\Response;
use MultiPOS\Interfaces\Http\Validation\InputValidator;

final readonly class UserController
{
    public function __construct(
        private ListUsersUseCase $listUsersUseCase,
        private CreateUserUseCase $createUserUseCase,
        private UpdateUserUseCase $updateUserUseCase,
        private ToggleUserStatusUseCase $toggleUserStatusUseCase,
        private DeleteUserUseCase $deleteUserUseCase,
        private TenantRepositoryInterface $tenantRepository,
    ) {}

    public function list(Request $request): Response
    {
        $context = $request->requireContext();
        $roleRaw = $request->queryParam('role');
        $role = null;

        if ($roleRaw !== null && trim($roleRaw) !== '') {
            $role = UserRole::tryFrom(strtoupper(trim($roleRaw)));

            if ($role === null) {
                throw new InvalidValueException(sprintf('Rol invalido para filtro: "%s".', $roleRaw));
            }
        }

        $filter = new UserListFilter(
            search: $request->queryParam('q'),
            role: $role,
            status: strtolower($request->queryParam('status') ?? 'all'),
            tenantScope: $request->queryParam('tenant_id'),
        );

        $result = $this->listUsersUseCase->execute(
            actorRole: $context->role(),
            actorTenantId: $context->tenantId(),
            filter: $filter,
        );

        return JsonResponder::ok(
            data: array_map(
                static fn($item): array => JsonResponder::user($item->user, $item->tenantName),
                $result->items,
            ),
            statusCode: 200,
            meta: [
                'summary' => JsonResponder::userSummary($result->summary),
            ],
        );
    }

    public function create(Request $request): Response
    {
        $context = $request->requireContext();
        $roleRaw = strtoupper(InputValidator::requireString($request->body, 'role'));
        $role = UserRole::tryFrom($roleRaw);

        if ($role === null) {
            throw new InvalidValueException(sprintf('Rol invalido: "%s".', $roleRaw));
        }

        $requestedTenantRaw = InputValidator::optionalString($request->body, 'tenant_id');
        $requestedTenantId = $requestedTenantRaw !== null ? TenantId::fromString($requestedTenantRaw) : null;
        $active = InputValidator::optionalBool($request->body, 'active', true) ?? true;

        $user = $this->createUserUseCase->execute(
            actorUserId: $context->userId(),
            actorRole: $context->role(),
            actorTenantId: $context->tenantId(),
            fullName: InputValidator::requireString($request->body, 'full_name'),
            email: Email::fromString(InputValidator::requireString($request->body, 'email')),
            plainPassword: InputValidator::requireString($request->body, 'password'),
            targetRole: $role,
            requestedTenantId: $requestedTenantId,
            active: $active,
        );

        $tenantName = $user->tenantId() !== null
            ? $this->tenantRepository->findById($user->tenantId())?->businessName()
            : null;

        return JsonResponder::ok(JsonResponder::user($user, $tenantName), 201);
    }

    public function update(Request $request): Response
    {
        $context = $request->requireContext();
        $targetUserId = Uuid::fromString($request->routeParam('id'));
        $roleRaw = strtoupper(InputValidator::requireString($request->body, 'role'));
        $role = UserRole::tryFrom($roleRaw);

        if ($role === null) {
            throw new InvalidValueException(sprintf('Rol invalido: "%s".', $roleRaw));
        }

        $user = $this->updateUserUseCase->execute(
            actorUserId: $context->userId(),
            actorRole: $context->role(),
            actorTenantId: $context->tenantId(),
            targetUserId: $targetUserId,
            fullName: InputValidator::requireString($request->body, 'full_name'),
            email: Email::fromString(InputValidator::requireString($request->body, 'email')),
            newRole: $role,
            active: InputValidator::optionalBool($request->body, 'active'),
            newPlainPassword: InputValidator::optionalString($request->body, 'password'),
        );

        $tenantName = $user->tenantId() !== null
            ? $this->tenantRepository->findById($user->tenantId())?->businessName()
            : null;

        return JsonResponder::ok(JsonResponder::user($user, $tenantName));
    }

    public function toggleStatus(Request $request): Response
    {
        $context = $request->requireContext();
        $targetUserId = Uuid::fromString($request->routeParam('id'));
        $active = InputValidator::optionalBool($request->body, 'active');

        if ($active === null) {
            throw new InvalidValueException('El campo "active" (true/false) es obligatorio.');
        }

        $user = $this->toggleUserStatusUseCase->execute(
            actorUserId: $context->userId(),
            actorRole: $context->role(),
            actorTenantId: $context->tenantId(),
            targetUserId: $targetUserId,
            active: $active,
        );

        $tenantName = $user->tenantId() !== null
            ? $this->tenantRepository->findById($user->tenantId())?->businessName()
            : null;

        return JsonResponder::ok(JsonResponder::user($user, $tenantName));
    }

    public function delete(Request $request): Response
    {
        $context = $request->requireContext();
        $targetUserId = Uuid::fromString($request->routeParam('id'));

        $result = $this->deleteUserUseCase->execute(
            actorUserId: $context->userId(),
            actorRole: $context->role(),
            actorTenantId: $context->tenantId(),
            targetUserId: $targetUserId,
        );

        return JsonResponder::ok([
            'user_id' => $result->userId,
            'mode' => $result->mode,
            'message' => $result->message,
        ]);
    }
}
