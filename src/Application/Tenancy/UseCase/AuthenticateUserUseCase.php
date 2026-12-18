<?php

declare(strict_types=1);

namespace MultiPOS\Application\Tenancy\UseCase;

use MultiPOS\Application\Tenancy\DTO\AuthenticatedSessionDTO;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Exception\AuthorizationException;
use MultiPOS\Domain\Shared\ValueObject\Email;
use MultiPOS\Domain\Tenancy\Contract\PasswordHasherInterface;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;
use MultiPOS\Domain\Tenancy\Contract\TokenServiceInterface;
use MultiPOS\Domain\Tenancy\Contract\UserRepositoryInterface;

final readonly class AuthenticateUserUseCase
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private TenantRepositoryInterface $tenantRepository,
        private PasswordHasherInterface $passwordHasher,
        private TokenServiceInterface $tokenService,
        private ClockInterface $clock,
    ) {}

    public function execute(Email $email, string $plainPassword): AuthenticatedSessionDTO
    {
        $user = $this->userRepository->findByEmail($email);

        if ($user === null || !$user->isActive() || !$this->passwordHasher->verify($plainPassword, $user->passwordHash())) {
            throw new AuthorizationException('Credenciales invalidas o usuario inactivo.');
        }

        $tenant = null;

        $now = $this->clock->now();

        if ($user->tenantId() !== null) {
            $tenant = $this->tenantRepository->findById($user->tenantId());

            if ($tenant === null) {
                throw new AuthorizationException('El comercio asociado al usuario no existe.');
            }

            $tenant->ensureOperationalAt($now);
        }

        $user->recordLogin($now);
        $this->userRepository->save($user);

        $token = $this->tokenService->issueForUser($user);

        return new AuthenticatedSessionDTO(
            token: $token,
            user: $user,
            tenant: $tenant,
        );
    }
}
