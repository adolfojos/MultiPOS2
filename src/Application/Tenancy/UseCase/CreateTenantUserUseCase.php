<?php

declare(strict_types=1);

namespace MultiPOS\Application\Tenancy\UseCase;

use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Email;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Tenancy\Contract\PasswordHasherInterface;
use MultiPOS\Domain\Tenancy\Contract\UserRepositoryInterface;
use MultiPOS\Domain\Tenancy\Entity\User;
use MultiPOS\Domain\Tenancy\ValueObject\PasswordPolicy;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;

final readonly class CreateTenantUserUseCase
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private PasswordHasherInterface $passwordHasher,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    public function execute(
        TenantId $tenantId,
        string $fullName,
        Email $email,
        string $plainPassword,
        UserRole $role,
    ): User {
        if ($role === UserRole::SUPER_ADMIN) {
            throw new InvalidValueException('No se puede crear un usuario SUPER_ADMIN dentro de un comercio.');
        }

        PasswordPolicy::assertStrong($plainPassword);

        if ($this->userRepository->findByEmail($email) !== null) {
            throw new InvalidValueException(sprintf('El correo %s ya esta registrado.', $email->value));
        }

        $user = new User(
            id: $this->uuidGenerator->generate(),
            tenantId: $tenantId,
            fullName: $fullName,
            email: $email,
            passwordHash: $this->passwordHasher->hash($plainPassword),
            role: $role,
            active: true,
            createdAt: $this->clock->now(),
        );

        $this->userRepository->save($user);

        return $user;
    }
}
