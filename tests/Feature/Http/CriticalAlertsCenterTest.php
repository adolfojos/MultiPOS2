<?php

declare(strict_types=1);

namespace MultiPOS\Tests\Feature\Http;

use DateTimeImmutable;
use MultiPOS\Domain\ExchangeRate\Contract\BcvRateProviderInterface;
use MultiPOS\Domain\ExchangeRate\Entity\ExchangeRateRecord;
use MultiPOS\Domain\ExchangeRate\ValueObject\RateSource;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\ValueObject\Email;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Entity\User;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;
use MultiPOS\Infrastructure\Persistence\Pdo\PdoConnectionFactory;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoExchangeRateRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoUserRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\SchemaMigrator;
use MultiPOS\Infrastructure\Security\Argon2PasswordHasher;
use MultiPOS\Interfaces\Http\ApplicationKernel;
use MultiPOS\Interfaces\Http\Request;
use PHPUnit\Framework\TestCase;

final class CriticalAlertsCenterTest extends TestCase
{
    public function testTenantAndSuperAdminAlertsRbacIsolationRestockExportAndLiveResolution(): void
    {
        $pdo = PdoConnectionFactory::createSqlite(':memory:');
        (new SchemaMigrator($pdo))->migrateFromFile(dirname(__DIR__, 3) . '/database/migrations/001_schema.sql');

        $fixedNow = new DateTimeImmutable('2026-12-19 18:00:00');
        $clock = new readonly class ($fixedNow) implements ClockInterface {
            public function __construct(private DateTimeImmutable $now) {}

            public function now(): DateTimeImmutable
            {
                return $this->now;
            }
        };

        $bcvProvider = new readonly class implements BcvRateProviderInterface {
            public function fetchOfficialUsdRate(): ExchangeRate
            {
                return ExchangeRate::fromDecimalString('100.0000');
            }
        };

        $hasher = new Argon2PasswordHasher();
        (new PdoUserRepository($pdo))->save(new User(
            id: Uuid::fromString('00000000-0000-4000-8000-000000000001'),
            tenantId: null,
            fullName: 'Root Platform',
            email: Email::fromString('root@multipos.ve'),
            passwordHash: $hasher->hash('Root1234!'),
            role: UserRole::SUPER_ADMIN,
            active: true,
            createdAt: $fixedNow,
        ));

        // Sembrar tasa BCV antigua (> 72h) para probar alerta BCV_RATE_STALE (CRITICAL) en SuperAdmin
        (new PdoExchangeRateRepository($pdo))->save(new ExchangeRateRecord(
            id: Uuid::fromString('00000000-0000-4000-8000-000000000099'),
            tenantId: null,
            rate: ExchangeRate::fromDecimalString('95.0000'),
            source: RateSource::BCV_AUTO,
            effectiveAt: $fixedNow->modify('-80 hours'),
        ));

        $kernel = new ApplicationKernel($pdo, 'alerts-center-test-secret', $clock, $bcvProvider);

        $superHeaders = ['authorization' => 'Bearer ' . $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
                'email' => 'root@multipos.ve',
                'password' => 'Root1234!',
            ]))->decodedJson(),
            'data',
            'token',
        )];

        // Crear Comercio 1 (licencia vence en 4 dias -> LICENSE_EXPIRING_SOON) y Comercio 2 (limpio, licencia larga)
        $t1Resp = $kernel->handle(new Request('POST', '/api/v1/tenants', headers: $superHeaders, body: [
            'business_name' => 'Abasto El Sol',
            'legal_name' => 'Abasto El Sol C.A.',
            'rif' => 'J-30112233-4',
            'fiscal_address' => 'Caracas',
            'phone' => '04141122334',
            'license_plan_code' => 'PRO',
            'license_expires_at' => $fixedNow->modify('+4 days')->format('c'),
            'admin_full_name' => 'Admin Sol',
            'admin_email' => 'admin@sol.ve',
            'admin_password' => 'Admin1234!',
        ]));
        self::assertSame(201, $t1Resp->statusCode);

        $t2Resp = $kernel->handle(new Request('POST', '/api/v1/tenants', headers: $superHeaders, body: [
            'business_name' => 'Bodegon Limpio',
            'legal_name' => 'Bodegon Limpio C.A.',
            'rif' => 'J-30998877-5',
            'fiscal_address' => 'Valencia',
            'phone' => '04129988775',
            'license_plan_code' => 'PRO',
            'license_expires_at' => $fixedNow->modify('+180 days')->format('c'),
            'admin_full_name' => 'Admin Limpio',
            'admin_email' => 'admin@limpio.ve',
            'admin_password' => 'Admin1234!',
        ]));
        self::assertSame(201, $t2Resp->statusCode);
        $t2Data = $this->requireArray($t2Resp->decodedJson()['data'] ?? null);
        $t2Tenant = $this->requireArray($t2Data['tenant'] ?? null);
        $t2Id = is_string($t2Tenant['id'] ?? null) ? $t2Tenant['id'] : '';

        // Crear Comercio 3 y suspenderlo para alerta TENANT_SUSPENDED
        $t3Resp = $kernel->handle(new Request('POST', '/api/v1/tenants', headers: $superHeaders, body: [
            'business_name' => 'Tienda Suspendida',
            'legal_name' => 'Tienda Suspendida C.A.',
            'rif' => 'J-30776655-1',
            'fiscal_address' => 'Maracay',
            'phone' => '04167766551',
            'license_plan_code' => 'BASIC',
            'license_expires_at' => $fixedNow->modify('+90 days')->format('c'),
            'admin_full_name' => 'Admin Susp',
            'admin_email' => 'admin@susp.ve',
            'admin_password' => 'Admin1234!',
        ]));
        $t3Data = $this->requireArray($t3Resp->decodedJson()['data'] ?? null);
        $t3Tenant = $this->requireArray($t3Data['tenant'] ?? null);
        $t3Id = is_string($t3Tenant['id'] ?? null) ? $t3Tenant['id'] : '';
        self::assertSame(200, $kernel->handle(new Request('PATCH', '/api/v1/tenants/' . $t3Id . '/status', headers: $superHeaders, body: ['status' => 'SUSPENDED']))->statusCode);

        $admin1Headers = ['authorization' => 'Bearer ' . $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
                'email' => 'admin@sol.ve',
                'password' => 'Admin1234!',
            ]))->decodedJson(),
            'data',
            'token',
        )];

        $admin2Headers = ['authorization' => 'Bearer ' . $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
                'email' => 'admin@limpio.ve',
                'password' => 'Admin1234!',
            ]))->decodedJson(),
            'data',
            'token',
        )];

        // Crear vendedor en Comercio 1 para validar RBAC
        self::assertSame(201, $kernel->handle(new Request('POST', '/api/v1/tenant/users', headers: $admin1Headers, body: [
            'full_name' => 'Vendedor Sol',
            'email' => 'caja@sol.ve',
            'password' => 'Caja1234!',
            'role' => 'SELLER',
        ]))->statusCode);
        $seller1Headers = ['authorization' => 'Bearer ' . $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
                'email' => 'caja@sol.ve',
                'password' => 'Caja1234!',
            ]))->decodedJson(),
            'data',
            'token',
        )];

        // 1. Crear escenario de alertas en Comercio 1:
        //    - P1: Agotado (stock 0) + sin EAN
        $pOosId = $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/inventory/custom', headers: $admin1Headers, body: [
                'local_sku' => 'AGOTADO-01',
                'custom_name' => 'Harina Agotada 1Kg',
                'cost_usd' => '1.00',
                'sale_price_usd' => '1.50',
                'stock_quantity' => 0,
                'min_stock_quantity' => 5,
            ]))->decodedJson(),
            'data',
            'id',
        );

        //    - P2: Stock bajo (2 vs min 4) + margen negativo (costo 6.00 >= precio 5.00) + EAN valido
        $pLowMarginId = $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/inventory/custom', headers: $admin1Headers, body: [
                'local_sku' => 'QUESO-BAJO',
                'custom_name' => 'Queso Blanco Duro 1Kg',
                'custom_barcode' => '7591016001011',
                'cost_usd' => '6.00',
                'sale_price_usd' => '5.00',
                'stock_quantity' => 2,
                'min_stock_quantity' => 4,
            ]))->decodedJson(),
            'data',
            'id',
        );

        //    - P3: Stock normal (20) para ventas/anulacion/ajuste inusual
        $pNormalId = $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/inventory/custom', headers: $admin1Headers, body: [
                'local_sku' => 'ARROZ-OK',
                'custom_name' => 'Arroz Blanco 1Kg',
                'custom_barcode' => '7591016002223',
                'cost_usd' => '1.00',
                'sale_price_usd' => '10.00',
                'stock_quantity' => 20,
                'min_stock_quantity' => 3,
            ]))->decodedJson(),
            'data',
            'id',
        );

        //    - Ajuste manual inusual (-6 unidades via MANUAL_OUT)
        self::assertSame(200, $kernel->handle(new Request('PUT', '/api/v1/inventory/' . $pNormalId, headers: $admin1Headers, body: [
            'stock_quantity' => 14,
            'movement_type' => 'MANUAL_OUT',
            'notes' => 'Merma por humedad en deposito',
        ]))->statusCode);

        //    - Cliente con limite USD 20.00 -> venta a credito USD 20.00 vencida (hace 2 dias) -> CREDIT_OVERDUE + CREDIT_LIMIT_EXCEEDED
        $custId = $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/customers', headers: $admin1Headers, body: [
                'full_name' => 'Maria Perez',
                'document_id' => 'V-18111222',
                'whatsapp_phone' => '04141112222',
                'credit_limit_usd' => '20.00',
            ]))->decodedJson(),
            'data',
            'id',
        );

        self::assertSame(201, $kernel->handle(new Request('POST', '/api/v1/sales', headers: $admin1Headers, body: [
            'customer_id' => $custId,
            'credit_due_date' => $fixedNow->modify('-2 days')->format('Y-m-d'),
            'items' => [['tenant_product_id' => $pNormalId, 'quantity' => 2]],
            'payments' => [['method' => 'CREDIT', 'currency' => 'USD', 'amount' => '20.00']],
        ]))->statusCode);

        //    - Venta adicional que luego se anula -> RECENT_VOIDED_SALE
        $saleVoidResp = $kernel->handle(new Request('POST', '/api/v1/sales', headers: $admin1Headers, body: [
            'items' => [['tenant_product_id' => $pNormalId, 'quantity' => 1]],
            'payments' => [['method' => 'CASH_USD', 'currency' => 'USD', 'amount' => '10.00']],
        ]));
        self::assertSame(201, $saleVoidResp->statusCode);
        $saleVoidData = $this->requireArray($saleVoidResp->decodedJson()['data'] ?? null);
        $saleVoidObj = $this->requireArray($saleVoidData['sale'] ?? null);
        $saleVoidId = is_string($saleVoidObj['id'] ?? null) ? $saleVoidObj['id'] : '';
        self::assertNotSame('', $saleVoidId);
        self::assertSame(200, $kernel->handle(new Request('POST', '/api/v1/sales/' . $saleVoidId . '/void', headers: $admin1Headers, body: [
            'reason' => 'Error de facturacion en caja',
        ]))->statusCode);

        // 2. Consultar GET /api/v1/alerts como TENANT_ADMIN
        $adminAlertsResp = $kernel->handle(new Request('GET', '/api/v1/alerts', headers: $admin1Headers));
        self::assertSame(200, $adminAlertsResp->statusCode);
        $adminAlerts = $this->requireArray($adminAlertsResp->decodedJson()['data'] ?? null);
        $adminItems = $this->requireArray($adminAlerts['items'] ?? null);
        $codes = $this->extractCodes($adminItems);

        self::assertContains('OUT_OF_STOCK', $codes);
        self::assertContains('LOW_STOCK', $codes);
        self::assertContains('NEGATIVE_OR_ZERO_MARGIN', $codes);
        self::assertContains('MISSING_BARCODE_OR_INTERNAL', $codes);
        self::assertContains('CREDIT_OVERDUE', $codes);
        self::assertContains('CREDIT_LIMIT_EXCEEDED', $codes);
        self::assertContains('RECENT_VOIDED_SALE', $codes);
        self::assertContains('UNUSUAL_STOCK_ADJUSTMENT', $codes);
        self::assertGreaterThanOrEqual(4, $adminAlerts['critical']);

        // 3. Consultar GET /api/v1/alerts como SELLER -> NO debe ver CATALOG ni OPERATIONS, y ADJUST_STOCK tiene can_act=false
        $sellerAlertsResp = $kernel->handle(new Request('GET', '/api/v1/alerts', headers: $seller1Headers));
        self::assertSame(200, $sellerAlertsResp->statusCode);
        $sellerAlerts = $this->requireArray($sellerAlertsResp->decodedJson()['data'] ?? null);
        $sellerItems = $this->requireArray($sellerAlerts['items'] ?? null);
        $sellerCodes = $this->extractCodes($sellerItems);

        self::assertContains('OUT_OF_STOCK', $sellerCodes);
        self::assertContains('CREDIT_OVERDUE', $sellerCodes);
        self::assertNotContains('NEGATIVE_OR_ZERO_MARGIN', $sellerCodes);
        self::assertNotContains('RECENT_VOIDED_SALE', $sellerCodes);
        self::assertNotContains('UNUSUAL_STOCK_ADJUSTMENT', $sellerCodes);

        foreach ($sellerItems as $si) {
            self::assertIsArray($si);

            if ($si['code'] === 'OUT_OF_STOCK') {
                self::assertFalse($si['can_act']);
            }
        }

        // RBAC: SELLER no puede descargar lista de reposicion ni ver alertas de plataforma; TENANT_ADMIN no puede ver alertas de plataforma
        self::assertSame(403, $kernel->handle(new Request('GET', '/api/v1/alerts/restock-list', headers: $seller1Headers))->statusCode);
        self::assertSame(403, $kernel->handle(new Request('GET', '/api/v1/platform/alerts', headers: $admin1Headers))->statusCode);

        // 4. Aislamiento multitenant: Comercio 2 no tiene ninguna alerta
        $t2AlertsResp = $kernel->handle(new Request('GET', '/api/v1/alerts', headers: $admin2Headers));
        self::assertSame(200, $t2AlertsResp->statusCode);
        $t2Alerts = $this->requireArray($t2AlertsResp->decodedJson()['data'] ?? null);
        self::assertSame(0, $t2Alerts['total']);

        // 5. Exportar lista de reposicion (.xlsx y .csv)
        $restockXlsx = $kernel->handle(new Request('GET', '/api/v1/alerts/restock-list', query: ['format' => 'xlsx'], headers: $admin1Headers));
        self::assertSame(200, $restockXlsx->statusCode);
        self::assertStringStartsWith('PK', $restockXlsx->body);

        $restockCsv = $kernel->handle(new Request('GET', '/api/v1/alerts/restock-list', query: ['format' => 'csv'], headers: $admin1Headers));
        self::assertSame(200, $restockCsv->statusCode);
        self::assertStringContainsString('AGOTADO-01', $restockCsv->body);
        self::assertStringContainsString('QUESO-BAJO', $restockCsv->body);

        // 6. Resolucion en el lugar: reponer AGOTADO-01 (stock -> 12) debe eliminar OUT_OF_STOCK y descontar critical
        self::assertSame(200, $kernel->handle(new Request('PUT', '/api/v1/inventory/' . $pOosId, headers: $admin1Headers, body: [
            'stock_quantity' => 12,
            'movement_type' => 'PURCHASE',
            'notes' => 'Reposicion desde Zona Critica',
        ]))->statusCode);

        $afterRestock = $this->requireArray($kernel->handle(new Request('GET', '/api/v1/alerts', headers: $admin1Headers))->decodedJson()['data'] ?? null);
        $afterCodes = $this->extractCodes($this->requireArray($afterRestock['items'] ?? null));
        self::assertNotContains('OUT_OF_STOCK', $afterCodes);
        self::assertLessThan($adminAlerts['critical'], $afterRestock['critical']);

        // 7. Alertas de Super Administrador:
        //    - Comercio 1 propone producto maestro pendiente -> MASTER_PENDING_CURATION
        //    - SuperAdmin crea producto maestro Sin EAN / Interno -> MASTER_GENERIC_OR_INVALID_EAN
        self::assertSame(201, $kernel->handle(new Request('POST', '/api/v1/master-catalog', headers: $admin1Headers, body: [
            'barcode' => '7591016005552',
            'name' => 'Aceite Propuesto 1L',
            'brand' => 'Mazeite',
            'unit_of_measure' => 'LITER',
            'base_category' => 'Viveres',
        ]))->statusCode);

        self::assertSame(201, $kernel->handle(new Request('POST', '/api/v1/master-catalog', headers: $superHeaders, body: [
            'internal_without_ean' => true,
            'name' => 'Producto Sin EAN',
            'brand' => 'Artesanal',
            'unit_of_measure' => 'UNIT',
            'base_category' => 'General',
        ]))->statusCode);

        $platResp = $kernel->handle(new Request('GET', '/api/v1/platform/alerts', headers: $superHeaders));
        self::assertSame(200, $platResp->statusCode);
        $platData = $this->requireArray($platResp->decodedJson()['data'] ?? null);
        $platCodes = $this->extractCodes($this->requireArray($platData['items'] ?? null));

        self::assertContains('TENANT_SUSPENDED', $platCodes);
        self::assertContains('LICENSE_EXPIRING_SOON', $platCodes);
        self::assertContains('MASTER_PENDING_CURATION', $platCodes);
        self::assertContains('MASTER_GENERIC_OR_INVALID_EAN', $platCodes);
        self::assertContains('BCV_RATE_STALE', $platCodes);
        self::assertNotSame('', $t2Id);
        self::assertNotSame('', $pLowMarginId);

        // Resolver alerta BCV sincronizando tasa -> BCV_RATE_STALE debe desaparecer de inmediato
        self::assertSame(201, $kernel->handle(new Request('POST', '/api/v1/exchange-rate/sync-bcv', headers: $superHeaders))->statusCode);
        $platAfterSync = $this->requireArray($kernel->handle(new Request('GET', '/api/v1/platform/alerts', headers: $superHeaders))->decodedJson()['data'] ?? null);
        $platAfterCodes = $this->extractCodes($this->requireArray($platAfterSync['items'] ?? null));
        self::assertNotContains('BCV_RATE_STALE', $platAfterCodes);
    }

    /**
     * @param array<int|string, mixed> $items
     * @return list<string>
     */
    private function extractCodes(array $items): array
    {
        $codes = [];

        foreach ($items as $item) {
            if (is_array($item) && is_string($item['code'] ?? null)) {
                $codes[] = $item['code'];
            }
        }

        return $codes;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function requireArray(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function nestedString(array $decoded, string $first, string $second): string
    {
        self::assertArrayHasKey($first, $decoded);
        self::assertIsArray($decoded[$first]);
        self::assertArrayHasKey($second, $decoded[$first]);
        self::assertIsString($decoded[$first][$second]);

        return $decoded[$first][$second];
    }
}
