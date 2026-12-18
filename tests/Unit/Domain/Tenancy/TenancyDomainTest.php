<?php

declare(strict_types=1);

namespace MultiPOS\Tests\Unit\Domain\Tenancy;

use DateTimeImmutable;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\Exception\LicenseExpiredException;
use MultiPOS\Domain\Shared\ValueObject\Email;
use MultiPOS\Domain\Shared\ValueObject\PhoneNumber;
use MultiPOS\Domain\Shared\ValueObject\Rif;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Entity\License;
use MultiPOS\Domain\Tenancy\Entity\Tenant;
use MultiPOS\Domain\Tenancy\Entity\User;
use MultiPOS\Domain\Tenancy\ValueObject\BankAccountInfo;
use MultiPOS\Domain\Tenancy\ValueObject\FiscalData;
use MultiPOS\Domain\Tenancy\ValueObject\LicenseStatus;
use MultiPOS\Domain\Tenancy\ValueObject\TenantStatus;
use MultiPOS\Domain\Tenancy\ValueObject\ThemeConfig;
use MultiPOS\Domain\Tenancy\ValueObject\TicketConfig;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;
use PHPUnit\Framework\TestCase;

final class TenancyDomainTest extends TestCase
{
    public function testLicenseEvaluatesActiveGracePeriodAndExpiredStates(): void
    {
        $license = new License(
            planCode: 'PRO_MONTHLY',
            startsAt: new DateTimeImmutable('2026-01-01 00:00:00'),
            expiresAt: new DateTimeImmutable('2026-02-01 00:00:00'),
            gracePeriodDays: 3,
        );

        self::assertSame(LicenseStatus::ACTIVE, $license->statusAt(new DateTimeImmutable('2026-01-20 10:00:00')));
        self::assertSame(LicenseStatus::GRACE_PERIOD, $license->statusAt(new DateTimeImmutable('2026-02-03 10:00:00')));
        self::assertSame(LicenseStatus::EXPIRED, $license->statusAt(new DateTimeImmutable('2026-02-05 10:00:00')));

        $this->expectException(LicenseExpiredException::class);
        $license->ensureActiveAt(new DateTimeImmutable('2026-02-05 10:00:00'));
    }

    public function testSuperAdminCannotBelongToATenant(): void
    {
        $this->expectException(InvalidValueException::class);

        new User(
            id: Uuid::fromString('11111111-1111-4111-8111-111111111111'),
            tenantId: TenantId::fromString('22222222-2222-4222-8222-222222222222'),
            fullName: 'Plataforma Admin',
            email: Email::fromString('super@multipos.ve'),
            passwordHash: 'hashed-secret',
            role: UserRole::SUPER_ADMIN,
            active: true,
            createdAt: new DateTimeImmutable('2026-01-01 00:00:00'),
        );
    }

    public function testTenantUpdatesFiscalTicketAndDarkModeSettings(): void
    {
        $tenant = new Tenant(
            id: TenantId::fromString('22222222-2222-4222-8222-222222222222'),
            businessName: 'Abasto El Avila',
            status: TenantStatus::ACTIVE,
            license: new License(
                planCode: 'PRO',
                startsAt: new DateTimeImmutable('2026-01-01 00:00:00'),
                expiresAt: new DateTimeImmutable('2026-12-31 23:59:59'),
            ),
            fiscalData: new FiscalData(
                legalName: 'Inversiones El Avila C.A.',
                rif: Rif::fromString('J-40123456-7'),
                fiscalAddress: 'Av. Francisco de Miranda, Caracas',
                phone: PhoneNumber::fromString('0412-5556677'),
            ),
            ticketConfig: new TicketConfig(paperWidthMm: 80),
            themeConfig: new ThemeConfig(primaryColor: '#0f766e', darkModeEnabled: true),
            bankAccounts: [
                new BankAccountInfo(
                    bankName: 'Banco de Venezuela',
                    channel: 'Pago Movil',
                    holderName: 'Inversiones El Avila C.A.',
                    holderDocument: 'J-40123456-7',
                    accountOrPhone: '04125556677',
                ),
            ],
            useManualExchangeRate: false,
            createdAt: new DateTimeImmutable('2026-01-01 00:00:00'),
        );

        $tenant->ensureOperationalAt(new DateTimeImmutable('2026-06-01 12:00:00'));

        self::assertTrue($tenant->themeConfig()->darkModeEnabled);
        self::assertCount(1, $tenant->bankAccounts());
    }
}
