<?php

declare(strict_types=1);

namespace MultiPOS\Tests\Unit\Domain\Inventory;

use DateTimeImmutable;
use MultiPOS\Domain\Catalog\Entity\MasterProduct;
use MultiPOS\Domain\Catalog\ValueObject\UnitOfMeasure;
use MultiPOS\Domain\Catalog\ValueObject\VerificationStatus;
use MultiPOS\Domain\Inventory\Entity\TenantProduct;
use MultiPOS\Domain\Shared\Exception\InsufficientStockException;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Barcode;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\Percentage;
use MultiPOS\Domain\Shared\ValueObject\Sku;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use PHPUnit\Framework\TestCase;

final class HybridCatalogInventoryTest extends TestCase
{
    public function testTenantAdoptsMasterProductWithOneClickAndProjectsBimonetaryPrices(): void
    {
        $now = new DateTimeImmutable('2026-06-01 10:00:00');
        $master = new MasterProduct(
            id: Uuid::fromString('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            barcode: Barcode::fromString('7591016001011'),
            name: 'Harina de Maiz Precocida 1Kg',
            brand: 'P.A.N.',
            unitOfMeasure: UnitOfMeasure::KG,
            baseCategory: 'Viveres',
            imageUrl: 'https://cdn.multipos.ve/pan-1kg.webp',
            verificationStatus: VerificationStatus::PENDING,
            createdAt: $now,
            updatedAt: $now,
        );

        $master->verify($now);
        self::assertSame(VerificationStatus::VERIFIED, $master->verificationStatus());

        $tenantProduct = TenantProduct::adoptFromMaster(
            id: Uuid::fromString('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'),
            tenantId: TenantId::fromString('22222222-2222-4222-8222-222222222222'),
            masterProduct: $master,
            localSku: Sku::fromString('VIV-PAN-001'),
            costUsd: Money::usd(100),
            profitMargin: Percentage::fromDecimalString('30.00'),
            explicitSalePriceUsd: null,
            initialStock: 10,
            minStock: 3,
            now: $now,
        );

        $snapshot = $tenantProduct->resolveSnapshot($master, ExchangeRate::fromDecimalString('60.0000'));

        self::assertFalse($snapshot->isCustomProduct);
        self::assertSame('Harina de Maiz Precocida 1Kg', $snapshot->name);
        self::assertSame('P.A.N.', $snapshot->brand);
        self::assertSame('1.30', $snapshot->salePrice->usd->toDecimalString());
        self::assertSame('78.00', $snapshot->salePrice->ves->toDecimalString());
        self::assertFalse($snapshot->lowStock);

        $tenantProduct->deductStock(8, $now);
        self::assertSame(2, $tenantProduct->stockQuantity());
        self::assertTrue($tenantProduct->isLowStock());

        $tenantProduct->restock(5, $now);
        self::assertSame(7, $tenantProduct->stockQuantity());
    }

    public function testCustomProductWithoutMasterIdRequiresCustomName(): void
    {
        $now = new DateTimeImmutable('2026-06-01 10:00:00');

        $this->expectException(InvalidValueException::class);

        new TenantProduct(
            id: Uuid::fromString('cccccccc-cccc-4ccc-8ccc-cccccccccccc'),
            tenantId: TenantId::fromString('22222222-2222-4222-8222-222222222222'),
            masterProductId: null,
            localSku: Sku::fromString('COMBO-01'),
            customName: '   ',
            customBarcode: null,
            customBrand: null,
            customUnitOfMeasure: UnitOfMeasure::PACK,
            customCategory: 'Promociones',
            costUsd: Money::usd(500),
            profitMargin: Percentage::fromDecimalString('25.00'),
            salePriceUsd: Money::usd(625),
            stockQuantity: 5,
            minStockQuantity: 1,
            active: true,
            createdAt: $now,
            updatedAt: $now,
        );
    }

    public function testDeductingMoreThanAvailableStockThrowsException(): void
    {
        $now = new DateTimeImmutable('2026-06-01 10:00:00');
        $custom = TenantProduct::createCustom(
            id: Uuid::fromString('dddddddd-dddd-4ddd-8ddd-dddddddddddd'),
            tenantId: TenantId::fromString('22222222-2222-4222-8222-222222222222'),
            localSku: Sku::fromString('PAN-CAMP-01'),
            customName: 'Pan Campesino Artesanal',
            customBarcode: null,
            customBrand: 'Horno Local',
            unitOfMeasure: UnitOfMeasure::UNIT,
            customCategory: 'Panaderia',
            costUsd: Money::usd(80),
            profitMargin: Percentage::fromDecimalString('50.00'),
            explicitSalePriceUsd: Money::usd(120),
            initialStock: 3,
            minStock: 2,
            now: $now,
        );

        $this->expectException(InsufficientStockException::class);
        $custom->deductStock(4, $now);
    }
}
