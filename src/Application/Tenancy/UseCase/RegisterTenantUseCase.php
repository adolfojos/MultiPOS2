<?php

declare(strict_types=1);

namespace MultiPOS\Application\Tenancy\UseCase;

use MultiPOS\Application\Tenancy\DTO\RegisterTenantInput;
use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\TransactionManagerInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Contract\PasswordHasherInterface;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;
use MultiPOS\Domain\Tenancy\Contract\UserRepositoryInterface;
use MultiPOS\Domain\Tenancy\Entity\License;
use MultiPOS\Domain\Tenancy\Entity\Tenant;
use MultiPOS\Domain\Tenancy\Entity\User;
use MultiPOS\Domain\Tenancy\ValueObject\FiscalData;
use MultiPOS\Domain\Tenancy\ValueObject\PasswordPolicy;
use MultiPOS\Domain\Tenancy\ValueObject\TenantStatus;
use MultiPOS\Domain\Tenancy\ValueObject\ThemeConfig;
use MultiPOS\Domain\Tenancy\ValueObject\TicketConfig;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;

final readonly class RegisterTenantUseCase
{
    public function __construct(
        private TenantRepositoryInterface $tenantRepository,
        private UserRepositoryInterface $userRepository,
        private PasswordHasherInterface $passwordHasher,
        private AuditLogRepositoryInterface $auditLogRepository,
        private TransactionManagerInterface $tx,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    /**
     * @return array{tenant: Tenant, adminUser: User}
     */
    public function execute(Uuid $actorSuperAdminId, RegisterTenantInput $input): array
    {
        return $this->tx->transactional(function () use ($actorSuperAdminId, $input): array {
            if ($this->tenantRepository->findByRif($input->rif) !== null) {
                throw new InvalidValueException(sprintf('Ya existe un comercio registrado con el RIF %s.', $input->rif->value));
            }

            if ($this->userRepository->findByEmail($input->adminEmail) !== null) {
                throw new InvalidValueException(sprintf('El correo %s ya esta registrado.', $input->adminEmail->value));
            }

            PasswordPolicy::assertStrong($input->adminPlainPassword);

            $now = $this->clock->now();
            $tenantId = new TenantId($this->uuidGenerator->generate());

            $tenant = new Tenant(
                id: $tenantId,
                businessName: $input->businessName,
                status: TenantStatus::ACTIVE,
                license: new License(
                    planCode: $input->licensePlanCode,
                    startsAt: $now,
                    expiresAt: $input->licenseExpiresAt,
                ),
                fiscalData: new FiscalData(
                    legalName: $input->legalName,
                    rif: $input->rif,
                    fiscalAddress: $input->fiscalAddress,
                    phone: $input->phone,
                ),
                ticketConfig: new TicketConfig(),
                themeConfig: new ThemeConfig(),
                bankAccounts: [],
                useManualExchangeRate: false,
                createdAt: $now,
            );

            $adminUser = new User(
                id: $this->uuidGenerator->generate(),
                tenantId: $tenantId,
                fullName: $input->adminFullName,
                email: $input->adminEmail,
                passwordHash: $this->passwordHasher->hash($input->adminPlainPassword),
                role: UserRole::TENANT_ADMIN,
                active: true,
                createdAt: $now,
            );

            $this->tenantRepository->save($tenant);
            $this->userRepository->save($adminUser);

            $this->auditLogRepository->append(new AuditLog(
                id: $this->uuidGenerator->generate(),
                tenantId: $tenantId,
                actorUserId: $actorSuperAdminId,
                action: 'TENANT_REGISTERED',
                entityType: 'Tenant',
                entityId: $tenantId->value(),
                metadata: ['rif' => $input->rif->value, 'plan' => $input->licensePlanCode],
                occurredAt: $now,
            ));

            return ['tenant' => $tenant, 'adminUser' => $adminUser];
        });
    }
}
