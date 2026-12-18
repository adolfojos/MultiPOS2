<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http\Controller;

use MultiPOS\Application\Tenancy\UseCase\AuthenticateUserUseCase;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\ValueObject\Email;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;
use MultiPOS\Domain\Tenancy\Contract\UserRepositoryInterface;
use MultiPOS\Interfaces\Http\JsonResponder;
use MultiPOS\Interfaces\Http\Request;
use MultiPOS\Interfaces\Http\Response;
use MultiPOS\Interfaces\Http\Validation\InputValidator;

final readonly class AuthController
{
    public function __construct(
        private AuthenticateUserUseCase $authenticateUseCase,
        private UserRepositoryInterface $userRepository,
        private TenantRepositoryInterface $tenantRepository,
        private ClockInterface $clock,
    ) {}

    public function login(Request $request): Response
    {
        $email = Email::fromString(InputValidator::requireString($request->body, 'email'));
        $password = InputValidator::requireString($request->body, 'password');

        $session = $this->authenticateUseCase->execute($email, $password);

        return JsonResponder::ok([
            'token' => $session->token,
            'user' => JsonResponder::user($session->user),
            'tenant' => $session->tenant !== null ? JsonResponder::tenant($session->tenant, $this->clock->now()) : null,
        ]);
    }

    public function me(Request $request): Response
    {
        $context = $request->requireContext();
        $user = $this->userRepository->findById($context->userId());

        if ($user === null) {
            throw new EntityNotFoundException('User', $context->userId()->value);
        }

        $tenant = $context->tenantId() !== null
            ? $this->tenantRepository->findById($context->tenantId())
            : null;

        return JsonResponder::ok([
            'user' => JsonResponder::user($user),
            'tenant' => $tenant !== null ? JsonResponder::tenant($tenant, $this->clock->now()) : null,
        ]);
    }
}
