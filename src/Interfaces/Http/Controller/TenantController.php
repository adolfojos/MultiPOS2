<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http\Controller;

use DateTimeImmutable;
use MultiPOS\Application\Tenancy\DTO\RegisterTenantInput;
use MultiPOS\Application\Tenancy\DTO\UpdateTenantSettingsInput;
use MultiPOS\Application\Tenancy\UseCase\ChangeTenantStatusUseCase;
use MultiPOS\Application\Tenancy\UseCase\CreateTenantUserUseCase;
use MultiPOS\Application\Tenancy\UseCase\RegisterTenantUseCase;
use MultiPOS\Application\Tenancy\UseCase\RenewTenantLicenseUseCase;
use MultiPOS\Application\Tenancy\UseCase\UpdateTenantBySuperAdminUseCase;
use MultiPOS\Application\Tenancy\UseCase\UpdateTenantSettingsUseCase;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Email;
use MultiPOS\Domain\Shared\ValueObject\PhoneNumber;
use MultiPOS\Domain\Shared\ValueObject\Rif;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;
use MultiPOS\Domain\Tenancy\Contract\UserRepositoryInterface;
use MultiPOS\Domain\Tenancy\ValueObject\BankAccountInfo;
use MultiPOS\Domain\Tenancy\ValueObject\FiscalData;
use MultiPOS\Domain\Tenancy\ValueObject\TenantStatus;
use MultiPOS\Domain\Tenancy\ValueObject\ThemeConfig;
use MultiPOS\Domain\Tenancy\ValueObject\TicketConfig;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;
use MultiPOS\Interfaces\Http\JsonResponder;
use MultiPOS\Interfaces\Http\Request;
use MultiPOS\Interfaces\Http\Response;
use MultiPOS\Interfaces\Http\Validation\InputValidator;

final readonly class TenantController
{
    public function __construct(
        private RegisterTenantUseCase $registerTenantUseCase,
        private UpdateTenantSettingsUseCase $updateSettingsUseCase,
        private RenewTenantLicenseUseCase $renewLicenseUseCase,
        private ChangeTenantStatusUseCase $changeStatusUseCase,
        private UpdateTenantBySuperAdminUseCase $updateBySuperAdminUseCase,
        private CreateTenantUserUseCase $createUserUseCase,
        private TenantRepositoryInterface $tenantRepository,
        private UserRepositoryInterface $userRepository,
        private ClockInterface $clock,
    ) {}

    public function listAll(Request $request): Response
    {
        $now = $this->clock->now();
        $tenants = array_map(
            static fn($t): array => JsonResponder::tenant($t, $now),
            $this->tenantRepository->findAll(),
        );

        return JsonResponder::ok($tenants);
    }

    public function register(Request $request): Response
    {
        $context = $request->requireContext();

        $input = new RegisterTenantInput(
            businessName: InputValidator::requireString($request->body, 'business_name'),
            legalName: InputValidator::requireString($request->body, 'legal_name'),
            rif: Rif::fromString(InputValidator::requireString($request->body, 'rif')),
            fiscalAddress: InputValidator::requireString($request->body, 'fiscal_address'),
            phone: PhoneNumber::fromString(InputValidator::requireString($request->body, 'phone')),
            licensePlanCode: InputValidator::requireString($request->body, 'license_plan_code'),
            licenseExpiresAt: new DateTimeImmutable(InputValidator::requireString($request->body, 'license_expires_at')),
            adminFullName: InputValidator::requireString($request->body, 'admin_full_name'),
            adminEmail: Email::fromString(InputValidator::requireString($request->body, 'admin_email')),
            adminPlainPassword: InputValidator::requireString($request->body, 'admin_password'),
        );

        $result = $this->registerTenantUseCase->execute($context->userId(), $input);

        return JsonResponder::ok([
            'tenant' => JsonResponder::tenant($result['tenant'], $this->clock->now()),
            'admin_user' => JsonResponder::user($result['adminUser']),
        ], 201);
    }

    public function renewLicense(Request $request): Response
    {
        $context = $request->requireContext();
        $tenantId = TenantId::fromString($request->routeParam('id'));

        $tenant = $this->renewLicenseUseCase->execute(
            tenantId: $tenantId,
            actorSuperAdminId: $context->userId(),
            planCode: InputValidator::requireString($request->body, 'plan_code'),
            expiresAt: new DateTimeImmutable(InputValidator::requireString($request->body, 'expires_at')),
            gracePeriodDays: InputValidator::optionalInt($request->body, 'grace_period_days') ?? 3,
            revoked: InputValidator::optionalBool($request->body, 'revoked', false) ?? false,
        );

        return JsonResponder::ok(JsonResponder::tenant($tenant, $this->clock->now()));
    }

    public function show(Request $request): Response
    {
        $tenantId = TenantId::fromString($request->routeParam('id'));
        $tenant = $this->tenantRepository->findById($tenantId);

        if ($tenant === null) {
            throw new EntityNotFoundException('Tenant', $tenantId->value());
        }

        $users = array_map(
            static fn($u): array => JsonResponder::user($u),
            $this->userRepository->findByTenant($tenantId),
        );

        return JsonResponder::ok([
            'tenant' => JsonResponder::tenant($tenant, $this->clock->now()),
            'users' => $users,
        ]);
    }

    public function updateBySuperAdmin(Request $request): Response
    {
        $context = $request->requireContext();
        $tenantId = TenantId::fromString($request->routeParam('id'));

        $tenant = $this->updateBySuperAdminUseCase->execute(
            tenantId: $tenantId,
            actorSuperAdminId: $context->userId(),
            businessName: InputValidator::requireString($request->body, 'business_name'),
            fiscalData: new FiscalData(
                legalName: InputValidator::requireString($request->body, 'legal_name'),
                rif: Rif::fromString(InputValidator::requireString($request->body, 'rif')),
                fiscalAddress: InputValidator::requireString($request->body, 'fiscal_address'),
                phone: PhoneNumber::fromString(InputValidator::requireString($request->body, 'phone')),
            ),
        );

        return JsonResponder::ok(JsonResponder::tenant($tenant, $this->clock->now()));
    }

    public function changeStatus(Request $request): Response
    {
        $context = $request->requireContext();
        $tenantId = TenantId::fromString($request->routeParam('id'));
        $statusRaw = strtoupper(InputValidator::requireString($request->body, 'status'));
        $status = TenantStatus::tryFrom($statusRaw);

        if ($status === null) {
            throw new InvalidValueException(sprintf('Estado de comercio invalido: "%s". Use ACTIVE, TRIAL o SUSPENDED.', $statusRaw));
        }

        $tenant = $this->changeStatusUseCase->execute(
            tenantId: $tenantId,
            actorSuperAdminId: $context->userId(),
            newStatus: $status,
            reason: InputValidator::optionalString($request->body, 'reason'),
        );

        return JsonResponder::ok(JsonResponder::tenant($tenant, $this->clock->now()));
    }

    public function getSettings(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $tenant = $this->tenantRepository->findById($tenantId);

        if ($tenant === null) {
            throw new EntityNotFoundException('Tenant', $tenantId->value());
        }

        return JsonResponder::ok(JsonResponder::tenant($tenant, $this->clock->now()));
    }

    public function updateSettings(Request $request): Response
    {
        $context = $request->requireContext();
        $tenantId = $context->requireTenantId();

        $bankItems = InputValidator::optionalListOfObjects($request->body, 'bank_accounts');
        $bankAccounts = [];

        foreach ($bankItems as $b) {
            $bankAccounts[] = new BankAccountInfo(
                bankName: InputValidator::requireString($b, 'bank_name'),
                channel: InputValidator::requireString($b, 'channel'),
                holderName: InputValidator::optionalString($b, 'holder_name') ?? '',
                holderDocument: InputValidator::optionalString($b, 'holder_document') ?? '',
                accountOrPhone: InputValidator::requireString($b, 'account_or_phone'),
            );
        }

        $input = new UpdateTenantSettingsInput(
            businessName: InputValidator::requireString($request->body, 'business_name'),
            fiscalData: new FiscalData(
                legalName: InputValidator::requireString($request->body, 'legal_name'),
                rif: Rif::fromString(InputValidator::requireString($request->body, 'rif')),
                fiscalAddress: InputValidator::requireString($request->body, 'fiscal_address'),
                phone: PhoneNumber::fromString(InputValidator::requireString($request->body, 'phone')),
            ),
            ticketConfig: new TicketConfig(
                headerText: InputValidator::optionalString($request->body, 'ticket_header_text') ?? '',
                footerText: InputValidator::optionalString($request->body, 'ticket_footer_text') ?? 'Gracias por su compra',
                showRif: InputValidator::optionalBool($request->body, 'ticket_show_rif', true) ?? true,
                showExchangeRate: InputValidator::optionalBool($request->body, 'ticket_show_exchange_rate', true) ?? true,
                paperWidthMm: InputValidator::optionalInt($request->body, 'ticket_paper_width_mm') ?? 80,
            ),
            themeConfig: new ThemeConfig(
                primaryColor: InputValidator::optionalString($request->body, 'primary_color') ?? '#0f766e',
                logoUrl: InputValidator::optionalString($request->body, 'logo_url'),
                darkModeEnabled: InputValidator::optionalBool($request->body, 'dark_mode_enabled', false) ?? false,
            ),
            bankAccounts: $bankAccounts,
            useManualExchangeRate: InputValidator::optionalBool($request->body, 'use_manual_exchange_rate', false) ?? false,
        );

        $tenant = $this->updateSettingsUseCase->execute($tenantId, $context->userId(), $input);

        return JsonResponder::ok(JsonResponder::tenant($tenant, $this->clock->now()));
    }

    public function listUsers(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $users = array_map(
            static fn($u): array => JsonResponder::user($u),
            $this->userRepository->findByTenant($tenantId),
        );

        return JsonResponder::ok($users);
    }

    public function createUser(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $roleRaw = InputValidator::requireString($request->body, 'role');
        $role = UserRole::tryFrom($roleRaw);

        if ($role === null) {
            throw new InvalidValueException(sprintf('Rol invalido: "%s".', $roleRaw));
        }

        $user = $this->createUserUseCase->execute(
            tenantId: $tenantId,
            fullName: InputValidator::requireString($request->body, 'full_name'),
            email: Email::fromString(InputValidator::requireString($request->body, 'email')),
            plainPassword: InputValidator::requireString($request->body, 'password'),
            role: $role,
        );

        return JsonResponder::ok(JsonResponder::user($user), 201);
    }
}
