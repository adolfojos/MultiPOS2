<?php

declare(strict_types=1);

namespace MultiPOS\Tests\Feature\Http;

use DateTimeImmutable;
use MultiPOS\Domain\ExchangeRate\Contract\BcvRateProviderInterface;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\ValueObject\Email;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Entity\User;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;
use MultiPOS\Infrastructure\Persistence\Pdo\PdoConnectionFactory;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoUserRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\SchemaMigrator;
use MultiPOS\Infrastructure\Security\Argon2PasswordHasher;
use MultiPOS\Interfaces\Http\ApplicationKernel;
use MultiPOS\Interfaces\Http\Request;
use PHPUnit\Framework\TestCase;

final class InventoryMovementsAndAuditTest extends TestCase
{
    public function testInventoryLastMovementKardexFiltersAuditedAdjustmentsAndTenantIsolation(): void
    {
        $pdo = PdoConnectionFactory::createSqlite(':memory:');
        (new SchemaMigrator($pdo))->migrateFromFile(dirname(__DIR__, 3) . '/database/migrations/001_schema.sql');

        $fixedNow = new DateTimeImmutable('2026-12-01 10:00:00');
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
            fullName: 'Root',
            email: Email::fromString('root@multipos.ve'),
            passwordHash: $hasher->hash('Root1234!'),
            role: UserRole::SUPER_ADMIN,
            active: true,
            createdAt: $fixedNow,
        ));

        $kernel = new ApplicationKernel($pdo, 'inv-kardex-secret', $clock, $bcvProvider);

        $superLogin = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'root@multipos.ve',
            'password' => 'Root1234!',
        ]));
        $superHeaders = ['authorization' => 'Bearer ' . $this->nestedString($superLogin->decodedJson(), 'data', 'token')];
        $kernel->handle(new Request('POST', '/api/v1/exchange-rate/sync-bcv', headers: $superHeaders));

        // Crear Tenant A y Tenant B
        $kernel->handle(new Request('POST', '/api/v1/tenants', headers: $superHeaders, body: [
            'business_name' => 'Almacen Alfa',
            'legal_name' => 'Almacen Alfa C.A.',
            'rif' => 'J-30888111-1',
            'fiscal_address' => 'Caracas',
            'phone' => '04148881111',
            'license_plan_code' => 'PRO',
            'license_expires_at' => '2027-12-01T23:59:59+00:00',
            'admin_full_name' => 'Admin Alfa',
            'admin_email' => 'admin@alfa-inv.ve',
            'admin_password' => 'Admin1234!',
        ]));
        $kernel->handle(new Request('POST', '/api/v1/tenants', headers: $superHeaders, body: [
            'business_name' => 'Almacen Beta',
            'legal_name' => 'Almacen Beta C.A.',
            'rif' => 'J-30888222-2',
            'fiscal_address' => 'Valencia',
            'phone' => '04148882222',
            'license_plan_code' => 'PRO',
            'license_expires_at' => '2027-12-01T23:59:59+00:00',
            'admin_full_name' => 'Admin Beta',
            'admin_email' => 'admin@beta-inv.ve',
            'admin_password' => 'Admin1234!',
        ]));

        $alfaHeaders = ['authorization' => 'Bearer ' . $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
                'email' => 'admin@alfa-inv.ve',
                'password' => 'Admin1234!',
            ]))->decodedJson(),
            'data',
            'token',
        )];
        $betaHeaders = ['authorization' => 'Bearer ' . $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
                'email' => 'admin@beta-inv.ve',
                'password' => 'Admin1234!',
            ]))->decodedJson(),
            'data',
            'token',
        )];

        // 1. Crear 3 productos: uno optimo (20/5), uno stock bajo (3/5) y uno agotado (0/4)
        $pOptId = $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/inventory/custom', headers: $alfaHeaders, body: [
                'local_sku' => 'PROD-OPT',
                'custom_name' => 'Arroz Premium 1Kg',
                'cost_usd' => '1.00',
                'sale_price_usd' => '1.50',
                'stock_quantity' => 20,
                'min_stock_quantity' => 5,
            ]))->decodedJson(),
            'data',
            'id',
        );
        $pLowId = $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/inventory/custom', headers: $alfaHeaders, body: [
                'local_sku' => 'PROD-LOW',
                'custom_name' => 'Queso Blanco 1Kg',
                'cost_usd' => '4.00',
                'sale_price_usd' => '6.00',
                'stock_quantity' => 3,
                'min_stock_quantity' => 5,
            ]))->decodedJson(),
            'data',
            'id',
        );
        $kernel->handle(new Request('POST', '/api/v1/inventory/custom', headers: $alfaHeaders, body: [
            'local_sku' => 'PROD-OUT',
            'custom_name' => 'Azucar Refinada 1Kg',
            'cost_usd' => '0.90',
            'sale_price_usd' => '1.30',
            'stock_quantity' => 0,
            'min_stock_quantity' => 4,
        ]));

        // 2. Verificar resumen y filtros en GET /api/v1/inventory
        $invAll = $kernel->handle(new Request('GET', '/api/v1/inventory', headers: $alfaHeaders));
        self::assertSame(200, $invAll->statusCode);
        $metaAll = $invAll->decodedJson()['meta'] ?? null;
        self::assertIsArray($metaAll);
        $sumAll = $metaAll['summary'] ?? null;
        self::assertIsArray($sumAll);
        self::assertSame(3, $sumAll['total_count']);
        self::assertSame(1, $sumAll['optimal_count']);
        self::assertSame(1, $sumAll['low_stock_count']);
        self::assertSame(1, $sumAll['out_of_stock_count']);
        self::assertSame(2, $sumAll['attention_count']);

        $onlyOut = $kernel->handle(new Request('GET', '/api/v1/inventory', query: ['stock_status' => 'out_of_stock'], headers: $alfaHeaders));
        self::assertIsArray($onlyOut->decodedJson()['data']);
        self::assertCount(1, $onlyOut->decodedJson()['data']);

        $onlyLow = $kernel->handle(new Request('GET', '/api/v1/inventory', query: ['stock_status' => 'low_stock'], headers: $alfaHeaders));
        self::assertIsArray($onlyLow->decodedJson()['data']);
        self::assertCount(2, $onlyLow->decodedJson()['data']);

        $onlyOpt = $kernel->handle(new Request('GET', '/api/v1/inventory', query: ['stock_status' => 'optimal'], headers: $alfaHeaders));
        self::assertIsArray($onlyOpt->decodedJson()['data']);
        self::assertCount(1, $onlyOpt->decodedJson()['data']);

        // 3. Registrar venta de 2 unidades de PROD-OPT -> ultimo movimiento debe ser SALE (-2) con FAC-000001
        $saleResp = $kernel->handle(new Request('POST', '/api/v1/sales', headers: $alfaHeaders, body: [
            'items' => [['tenant_product_id' => $pOptId, 'quantity' => 2]],
            'payments' => [['method' => 'CASH_USD', 'currency' => 'USD', 'amount' => '3.00']],
        ]));
        self::assertSame(201, $saleResp->statusCode);

        // 4. Validaciones de ajuste auditado:
        // - Motivo vacio rechazado (422)
        $noNotes = $kernel->handle(new Request('PUT', '/api/v1/inventory/' . $pLowId, headers: $alfaHeaders, body: [
            'stock_quantity' => 10,
            'movement_type' => 'PURCHASE',
            'notes' => '   ',
        ]));
        self::assertSame(422, $noNotes->statusCode);

        // - PURCHASE que intenta restar rechazado (422)
        $badPurchase = $kernel->handle(new Request('PUT', '/api/v1/inventory/' . $pLowId, headers: $alfaHeaders, body: [
            'stock_quantity' => 1,
            'movement_type' => 'PURCHASE',
            'notes' => 'Compra invalida',
        ]));
        self::assertSame(422, $badPurchase->statusCode);

        // - Reposicion valida PURCHASE (+10 -> 13) y salida MANUAL_OUT (-2 -> 11)
        $restock = $kernel->handle(new Request('PUT', '/api/v1/inventory/' . $pLowId, headers: $alfaHeaders, body: [
            'stock_quantity' => 13,
            'movement_type' => 'PURCHASE',
            'notes' => 'Compra a proveedor #45',
        ]));
        self::assertSame(200, $restock->statusCode);

        $merma = $kernel->handle(new Request('PUT', '/api/v1/inventory/' . $pLowId, headers: $alfaHeaders, body: [
            'stock_quantity' => 11,
            'movement_type' => 'MANUAL_OUT',
            'notes' => 'Merma por empaque danado',
        ]));
        self::assertSame(200, $merma->statusCode);

        // 5. Consultar Kardex GET /api/v1/inventory/{id}/movements (todos + filtro por tipo y fecha)
        $kardexAll = $kernel->handle(new Request('GET', '/api/v1/inventory/' . $pLowId . '/movements', headers: $alfaHeaders));
        self::assertSame(200, $kardexAll->statusCode);
        $kData = $kardexAll->decodedJson()['data'];
        self::assertIsArray($kData);
        self::assertIsArray($kData['movements'] ?? null);
        self::assertCount(3, $kData['movements']); // INITIAL + PURCHASE + MANUAL_OUT

        $kardexPurchase = $kernel->handle(new Request('GET', '/api/v1/inventory/' . $pLowId . '/movements', query: ['type' => 'PURCHASE'], headers: $alfaHeaders));
        $kpData = $kardexPurchase->decodedJson()['data'];
        self::assertIsArray($kpData);
        self::assertIsArray($kpData['movements'] ?? null);
        self::assertCount(1, $kpData['movements']);
        self::assertIsArray($kpData['movements'][0] ?? null);
        self::assertSame(3, $kpData['movements'][0]['previous_stock']);
        self::assertSame(10, $kpData['movements'][0]['quantity_delta']);
        self::assertSame(13, $kpData['movements'][0]['resulting_stock']);
        self::assertSame('Admin Alfa', $kpData['movements'][0]['performed_by_name']);

        // Kardex de PROD-OPT debe incluir referencia FAC-000001 en el movimiento SALE
        $kardexOpt = $kernel->handle(new Request('GET', '/api/v1/inventory/' . $pOptId . '/movements', query: ['type' => 'SALE'], headers: $alfaHeaders));
        $koData = $kardexOpt->decodedJson()['data'];
        self::assertIsArray($koData);
        self::assertIsArray($koData['movements'] ?? null);
        self::assertCount(1, $koData['movements']);
        self::assertIsArray($koData['movements'][0] ?? null);
        self::assertSame('FAC-000001', $koData['movements'][0]['invoice_number']);
        self::assertSame(-2, $koData['movements'][0]['quantity_delta']);

        // Aislamiento multitenant: Tenant B no puede ver el Kardex de un producto de Tenant A (404)
        $crossKardex = $kernel->handle(new Request('GET', '/api/v1/inventory/' . $pLowId . '/movements', headers: $betaHeaders));
        self::assertSame(404, $crossKardex->statusCode);

        // Verificar que los ajustes manuales quedaron registrados en AuditLog
        $auditResp = $kernel->handle(new Request('GET', '/api/v1/analytics/audit-logs', headers: $alfaHeaders));
        self::assertSame(200, $auditResp->statusCode);
        self::assertStringContainsString('INVENTORY_STOCK_ADJUSTED', $auditResp->body);
        self::assertStringContainsString('Merma por empaque danado', $auditResp->body);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function nestedString(array $payload, string $k1, string $k2): string
    {
        $first = $payload[$k1] ?? null;
        self::assertIsArray($first);
        $val = $first[$k2] ?? null;
        self::assertIsString($val);

        return $val;
    }
}
