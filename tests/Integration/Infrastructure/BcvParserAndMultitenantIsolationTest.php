<?php

declare(strict_types=1);

namespace MultiPOS\Tests\Integration\Infrastructure;

use DateTimeImmutable;
use MultiPOS\Domain\Catalog\Entity\MasterProduct;
use MultiPOS\Domain\Catalog\ValueObject\UnitOfMeasure;
use MultiPOS\Domain\Catalog\ValueObject\VerificationStatus;
use MultiPOS\Domain\Inventory\Entity\TenantProduct;
use MultiPOS\Domain\Shared\ValueObject\Barcode;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\Percentage;
use MultiPOS\Domain\Shared\ValueObject\PhoneNumber;
use MultiPOS\Domain\Shared\ValueObject\Rif;
use MultiPOS\Domain\Shared\ValueObject\Sku;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Entity\License;
use MultiPOS\Domain\Tenancy\Entity\Tenant;
use MultiPOS\Domain\Tenancy\ValueObject\FiscalData;
use MultiPOS\Domain\Tenancy\ValueObject\TenantStatus;
use MultiPOS\Domain\Tenancy\ValueObject\ThemeConfig;
use MultiPOS\Domain\Tenancy\ValueObject\TicketConfig;
use MultiPOS\Infrastructure\ExchangeRate\HttpBcvRateProvider;
use MultiPOS\Infrastructure\Persistence\Pdo\PdoConnectionFactory;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoMasterProductRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoTenantProductRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoTenantRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\SchemaMigrator;
use PHPUnit\Framework\TestCase;

final class BcvParserAndMultitenantIsolationTest extends TestCase
{
    public function testBcvHtmlParserExtractsOfficialUsdRateWithFourDecimals(): void
    {
        $sampleHtml = <<<'HTML'
            <div id="dolar" class="col-sm-12 col-xs-12">
                <div class="centrado textp"><strong class="strong-tb">937,35390000</strong></div>
            </div>
        HTML;

        $rate = HttpBcvRateProvider::parseUsdRateFromHtml($sampleHtml);

        self::assertSame('937.3539', $rate->toDecimalString());
        self::assertSame(9373539, $rate->rateScaled);

        $thousandsHtml = '<div id="dolar"><strong class="strong-tb">1.234,56780000</strong></div>';
        $thousandsRate = HttpBcvRateProvider::parseUsdRateFromHtml($thousandsHtml);
        self::assertSame('1234.5678', $thousandsRate->toDecimalString());
    }

    public function testStrictTenantIsolationWithSharedMasterCatalog(): void
    {
        $pdo = PdoConnectionFactory::createSqlite(':memory:');
        (new SchemaMigrator($pdo))->migrateFromFile(dirname(__DIR__, 3) . '/database/migrations/001_schema.sql');

        $now = new DateTimeImmutable('2026-06-15 09:00:00');
        $tenantRepo = new PdoTenantRepository($pdo);
        $masterRepo = new PdoMasterProductRepository($pdo);
        $inventoryRepo = new PdoTenantProductRepository($pdo);

        $tenantAId = TenantId::fromString('11111111-1111-4111-8111-111111111111');
        $tenantBId = TenantId::fromString('22222222-2222-4222-8222-222222222222');

        $tenantRepo->save($this->makeTenant($tenantAId, 'Bodegon A', 'J-10000001-1', $now));
        $tenantRepo->save($this->makeTenant($tenantBId, 'Bodegon B', 'J-10000002-2', $now));

        // Un unico registro global en Catalogo Maestro
        $master = new MasterProduct(
            id: Uuid::fromString('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            barcode: Barcode::fromString('7591016001011'),
            name: 'Harina de Maiz Precocida 1Kg',
            brand: 'P.A.N.',
            unitOfMeasure: UnitOfMeasure::KG,
            baseCategory: 'Viveres',
            imageUrl: null,
            verificationStatus: VerificationStatus::VERIFIED,
            createdAt: $now,
            updatedAt: $now,
        );
        $masterRepo->save($master);

        // Ambos comercios adoptan el mismo MasterProduct con precios y stock independientes
        $prodA = TenantProduct::adoptFromMaster(
            id: Uuid::fromString('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'),
            tenantId: $tenantAId,
            masterProduct: $master,
            localSku: Sku::fromString('PAN-01'),
            costUsd: Money::usd(100),
            profitMargin: Percentage::fromDecimalString('25.00'),
            explicitSalePriceUsd: null,
            initialStock: 50,
            minStock: 10,
            now: $now,
        );
        $prodB = TenantProduct::adoptFromMaster(
            id: Uuid::fromString('cccccccc-cccc-4ccc-8ccc-cccccccccccc'),
            tenantId: $tenantBId,
            masterProduct: $master,
            localSku: Sku::fromString('PAN-01'),
            costUsd: Money::usd(110),
            profitMargin: Percentage::fromDecimalString('40.00'),
            explicitSalePriceUsd: null,
            initialStock: 12,
            minStock: 5,
            now: $now,
        );

        // Producto exclusivo de Tenant A (master_product_id = null)
        $customA = TenantProduct::createCustom(
            id: Uuid::fromString('dddddddd-dddd-4ddd-8ddd-dddddddddddd'),
            tenantId: $tenantAId,
            localSku: Sku::fromString('COMBO-A'),
            customName: 'Combo Desayuno Criollo',
            customBarcode: null,
            customBrand: null,
            unitOfMeasure: UnitOfMeasure::PACK,
            customCategory: 'Combos',
            costUsd: Money::usd(300),
            profitMargin: Percentage::fromDecimalString('50.00'),
            explicitSalePriceUsd: null,
            initialStock: 8,
            minStock: 2,
            now: $now,
        );

        $inventoryRepo->save($prodA);
        $inventoryRepo->save($prodB);
        $inventoryRepo->save($customA);

        // Verificacion de no duplicacion global
        self::assertCount(1, $masterRepo->search('Harina'));

        // Verificacion de aislamiento estricto por tenant_id
        self::assertNull($inventoryRepo->findById($tenantBId, $prodA->id()));
        self::assertNull($inventoryRepo->findById($tenantBId, $customA->id()));
        self::assertCount(2, $inventoryRepo->findAllByTenant($tenantAId));
        self::assertCount(1, $inventoryRepo->findAllByTenant($tenantBId));

        $foundB = $inventoryRepo->findByBarcode($tenantBId, Barcode::fromString('7591016001011'));
        self::assertNotNull($foundB);
        self::assertSame(154, $foundB->salePriceUsd()->amountCents);
        self::assertSame(12, $foundB->stockQuantity());
    }

    private function makeTenant(TenantId $id, string $name, string $rif, DateTimeImmutable $now): Tenant
    {
        return new Tenant(
            id: $id,
            businessName: $name,
            status: TenantStatus::ACTIVE,
            license: new License('PRO', $now, $now->modify('+365 days')),
            fiscalData: new FiscalData($name . ' C.A.', Rif::fromString($rif), 'Caracas', PhoneNumber::fromString('04121234567')),
            ticketConfig: new TicketConfig(),
            themeConfig: new ThemeConfig(),
            bankAccounts: [],
            useManualExchangeRate: false,
            createdAt: $now,
        );
    }
}
