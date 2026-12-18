<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use MultiPOS\Domain\Catalog\Entity\MasterProduct;
use MultiPOS\Domain\Catalog\ValueObject\UnitOfMeasure;
use MultiPOS\Domain\Catalog\ValueObject\VerificationStatus;
use MultiPOS\Domain\ExchangeRate\Entity\ExchangeRateRecord;
use MultiPOS\Domain\ExchangeRate\ValueObject\RateSource;
use MultiPOS\Domain\Inventory\Entity\TenantProduct;
use MultiPOS\Domain\Receivables\Entity\Customer;
use MultiPOS\Domain\Shared\ValueObject\Barcode;
use MultiPOS\Domain\Shared\ValueObject\Email;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\Percentage;
use MultiPOS\Domain\Shared\ValueObject\PhoneNumber;
use MultiPOS\Domain\Shared\ValueObject\Rif;
use MultiPOS\Domain\Shared\ValueObject\Sku;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Entity\License;
use MultiPOS\Domain\Tenancy\Entity\Tenant;
use MultiPOS\Domain\Tenancy\Entity\User;
use MultiPOS\Domain\Tenancy\ValueObject\BankAccountInfo;
use MultiPOS\Domain\Tenancy\ValueObject\FiscalData;
use MultiPOS\Domain\Tenancy\ValueObject\TenantStatus;
use MultiPOS\Domain\Tenancy\ValueObject\ThemeConfig;
use MultiPOS\Domain\Tenancy\ValueObject\TicketConfig;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;
use MultiPOS\Infrastructure\Config\DotEnvLoader;
use MultiPOS\Infrastructure\ExchangeRate\HttpBcvRateProvider;
use MultiPOS\Infrastructure\Persistence\Pdo\PdoConnectionFactory;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoCustomerRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoExchangeRateRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoMasterProductRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoTenantProductRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoTenantRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoUserRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\SchemaMigrator;
use MultiPOS\Infrastructure\Security\Argon2PasswordHasher;
use MultiPOS\Infrastructure\System\SystemClock;

DotEnvLoader::load(dirname(__DIR__) . '/.env');

$pdo = PdoConnectionFactory::fromEnvironment();
$migrator = new SchemaMigrator($pdo);

try {
    $migrator->migrateFromFile(dirname(__DIR__) . '/database/migrations/001_schema.sql');
} catch (PDOException $e) {
    if (!str_contains(strtolower($e->getMessage()), 'already exists') && !str_contains(strtolower($e->getMessage()), 'duplicate')) {
        throw $e;
    }
}

try {
    $migrator->migrateFromFile(dirname(__DIR__) . '/database/migrations/002_enhance_customers.sql');
} catch (PDOException $e) {
    $msg = strtolower($e->getMessage());

    if (!str_contains($msg, 'duplicate column') && !str_contains($msg, 'already exists')) {
        throw $e;
    }
}

try {
    $migrator->migrateFromFile(dirname(__DIR__) . '/database/migrations/003_enhance_product_cards.sql');
} catch (PDOException $e) {
    $msg = strtolower($e->getMessage());

    if (!str_contains($msg, 'duplicate column') && !str_contains($msg, 'already exists')) {
        throw $e;
    }
}

try {
    $migrator->migrateFromFile(dirname(__DIR__) . '/database/migrations/004_enhance_users.sql');
} catch (PDOException $e) {
    $msg = strtolower($e->getMessage());

    if (!str_contains($msg, 'duplicate column') && !str_contains($msg, 'already exists')) {
        throw $e;
    }
}

try {
    $migrator->migrateFromFile(dirname(__DIR__) . '/database/migrations/005_enhance_master_catalog.sql');
} catch (PDOException $e) {
    $msg = strtolower($e->getMessage());

    if (!str_contains($msg, 'duplicate column') && !str_contains($msg, 'already exists')) {
        throw $e;
    }
}

$clock = new SystemClock();
$now = $clock->now();
$hasher = new Argon2PasswordHasher();

$userRepo = new PdoUserRepository($pdo);
$tenantRepo = new PdoTenantRepository($pdo);
$rateRepo = new PdoExchangeRateRepository($pdo);
$masterRepo = new PdoMasterProductRepository($pdo);
$inventoryRepo = new PdoTenantProductRepository($pdo);
$customerRepo = new PdoCustomerRepository($pdo);

// 1. SuperAdmin
$superEmail = Email::fromString('superadmin@multipos.ve');

if ($userRepo->findByEmail($superEmail) === null) {
    $userRepo->save(new User(
        id: Uuid::fromString('00000000-0000-4000-8000-000000000001'),
        tenantId: null,
        fullName: 'SuperAdmin MultiPOS2',
        email: $superEmail,
        passwordHash: $hasher->hash('SuperAdmin123!'),
        role: UserRole::SUPER_ADMIN,
        active: true,
        createdAt: $now,
    ));
}

// 2. Tasa BCV inicial (consulta oficial en vivo con respaldo)
if ($rateRepo->findLatestGlobalBcv() === null) {
    $fallbackRaw = is_string($_ENV['BCV_FALLBACK_RATE'] ?? null) && $_ENV['BCV_FALLBACK_RATE'] !== ''
        ? $_ENV['BCV_FALLBACK_RATE']
        : '937.3539';

    try {
        $initialRate = (new HttpBcvRateProvider())->fetchOfficialUsdRate();
        $rateNote = 'Sincronizacion oficial BCV al inicializar';
    } catch (Throwable) {
        $initialRate = ExchangeRate::fromDecimalString($fallbackRaw);
        $rateNote = 'Tasa de respaldo inicial (BCV no accesible durante setup)';
    }

    $rateRepo->save(new ExchangeRateRecord(
        id: Uuid::fromString('00000000-0000-4000-8000-000000000010'),
        tenantId: null,
        rate: $initialRate,
        source: RateSource::BCV_AUTO,
        effectiveAt: $now,
        createdByUserId: Uuid::fromString('00000000-0000-4000-8000-000000000001'),
        notes: $rateNote,
    ));
}

// 3. Catalogo Maestro Global
$masterPan = $masterRepo->findByBarcode(Barcode::fromString('7591016001011'));

if ($masterPan === null) {
    $masterPan = new MasterProduct(
        id: Uuid::fromString('10000000-0000-4000-8000-000000000001'),
        barcode: Barcode::fromString('7591016001011'),
        name: 'Harina de Maiz Precocida 1Kg',
        brand: 'P.A.N.',
        unitOfMeasure: UnitOfMeasure::KG,
        baseCategory: 'Viveres',
        imageUrl: null,
        verificationStatus: VerificationStatus::VERIFIED,
        createdAt: $now,
        updatedAt: $now,
        shortDescription: 'Harina de maíz blanco precocida, paquete sellado de 1 kg ideal para arepas y empanadas.',
    );
    $masterRepo->save($masterPan);
}

$masterAceite = $masterRepo->findByBarcode(Barcode::fromString('7591016002025'));

if ($masterAceite === null) {
    $masterAceite = new MasterProduct(
        id: Uuid::fromString('10000000-0000-4000-8000-000000000002'),
        barcode: Barcode::fromString('7591016002025'),
        name: 'Aceite Vegetal Mazeite 1L',
        brand: 'Mazeite',
        unitOfMeasure: UnitOfMeasure::LITER,
        baseCategory: 'Viveres',
        imageUrl: null,
        verificationStatus: VerificationStatus::VERIFIED,
        createdAt: $now,
        updatedAt: $now,
        shortDescription: 'Aceite comestible 100% vegetal refinado en botella PET de 1 litro con tapa de seguridad.',
    );
    $masterRepo->save($masterAceite);
}

// 4. Comercio Demo + Admin + Vendedor
$demoTenantId = TenantId::fromString('20000000-0000-4000-8000-000000000001');

if ($tenantRepo->findById($demoTenantId) === null) {
    $tenantRepo->save(new Tenant(
        id: $demoTenantId,
        businessName: 'Abasto Demo Caracas',
        status: TenantStatus::ACTIVE,
        license: new License('PRO_ANNUAL', $now, $now->modify('+365 days')),
        fiscalData: new FiscalData(
            legalName: 'Comercializadora Demo Caracas C.A.',
            rif: Rif::fromString('J-40123456-7'),
            fiscalAddress: 'Av. Francisco de Miranda, Chacao, Caracas',
            phone: PhoneNumber::fromString('04141234567'),
        ),
        ticketConfig: new TicketConfig(
            headerText: 'Calidad y buen precio todos los dias',
            footerText: 'Gracias por preferirnos',
            showRif: true,
            showExchangeRate: true,
            paperWidthMm: 80,
        ),
        themeConfig: new ThemeConfig(primaryColor: '#0f766e', darkModeEnabled: false),
        bankAccounts: [
            new BankAccountInfo(
                bankName: 'Banco de Venezuela',
                channel: 'Pago Movil',
                holderName: 'Comercializadora Demo Caracas C.A.',
                holderDocument: 'J-40123456-7',
                accountOrPhone: '04141234567',
            ),
        ],
        useManualExchangeRate: false,
        createdAt: $now,
    ));

    $userRepo->save(new User(
        id: Uuid::fromString('20000000-0000-4000-8000-000000000010'),
        tenantId: $demoTenantId,
        fullName: 'Administrador Demo',
        email: Email::fromString('admin@demo.multipos.ve'),
        passwordHash: $hasher->hash('Admin123!'),
        role: UserRole::TENANT_ADMIN,
        active: true,
        createdAt: $now,
    ));

    $userRepo->save(new User(
        id: Uuid::fromString('20000000-0000-4000-8000-000000000011'),
        tenantId: $demoTenantId,
        fullName: 'Vendedor Caja 1',
        email: Email::fromString('caja@demo.multipos.ve'),
        passwordHash: $hasher->hash('Caja123!'),
        role: UserRole::SELLER,
        active: true,
        createdAt: $now,
    ));

    $inventoryRepo->save(TenantProduct::adoptFromMaster(
        id: Uuid::fromString('20000000-0000-4000-8000-000000000100'),
        tenantId: $demoTenantId,
        masterProduct: $masterPan,
        localSku: Sku::fromString('VIV-PAN-1KG'),
        costUsd: Money::usd(105),
        profitMargin: Percentage::fromDecimalString('33.33'),
        explicitSalePriceUsd: Money::usd(140),
        initialStock: 40,
        minStock: 10,
        now: $now,
        storageLocation: 'Almacén principal',
    ));

    $inventoryRepo->save(TenantProduct::createCustom(
        id: Uuid::fromString('20000000-0000-4000-8000-000000000101'),
        tenantId: $demoTenantId,
        localSku: Sku::fromString('QUESO-DURA-1KG'),
        customName: 'Queso Blanco Duro Llanero 1Kg',
        customBarcode: null,
        customBrand: 'Finca Local',
        unitOfMeasure: UnitOfMeasure::KG,
        customCategory: 'Lácteos',
        costUsd: Money::usd(450),
        profitMargin: Percentage::fromDecimalString('33.33'),
        explicitSalePriceUsd: Money::usd(600),
        initialStock: 15,
        minStock: 4,
        now: $now,
        customDescription: 'Queso artesanal de textura firme y sabor tradicional, listo para rallar, empacado al vacío.',
        storageLocation: 'Nevera 1 · Almacén principal',
    ));

    $customerRepo->save(new Customer(
        id: Uuid::fromString('20000000-0000-4000-8000-000000000200'),
        tenantId: $demoTenantId,
        fullName: 'Cliente Frecuente Demo',
        documentId: 'V-19123456',
        whatsappPhone: PhoneNumber::fromString('04241234567'),
        email: Email::fromString('cliente@demo.ve'),
        createdAt: $now,
    ));
}

echo "MultiPOS2 inicializado correctamente.\n";
echo "- SuperAdmin: superadmin@multipos.ve / SuperAdmin123!\n";
echo "- Tenant Admin: admin@demo.multipos.ve / Admin123!\n";
echo "- Vendedor POS: caja@demo.multipos.ve / Caja123!\n";
