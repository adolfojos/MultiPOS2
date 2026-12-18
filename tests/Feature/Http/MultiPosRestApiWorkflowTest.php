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

final class MultiPosRestApiWorkflowTest extends TestCase
{
    public function testCompleteMultitenantSaasPosCreditWhatsAppAndLicenseFlow(): void
    {
        $pdo = PdoConnectionFactory::createSqlite(':memory:');
        (new SchemaMigrator($pdo))->migrateFromFile(dirname(__DIR__, 3) . '/database/migrations/001_schema.sql');

        $fixedNow = new DateTimeImmutable('2026-06-15 10:00:00');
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
                return ExchangeRate::fromDecimalString('60.0000');
            }
        };

        // Sembrar SuperAdmin de plataforma
        $hasher = new Argon2PasswordHasher();
        (new PdoUserRepository($pdo))->save(new User(
            id: Uuid::fromString('00000000-0000-4000-8000-000000000001'),
            tenantId: null,
            fullName: 'SuperAdmin MultiPOS',
            email: Email::fromString('root@multipos.ve'),
            passwordHash: $hasher->hash('RootSecret123!'),
            role: UserRole::SUPER_ADMIN,
            active: true,
            createdAt: $fixedNow,
        ));

        $kernel = new ApplicationKernel($pdo, 'test-jwt-secret-key', $clock, $bcvProvider);

        // 1. Login SuperAdmin
        $loginSuper = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'root@multipos.ve',
            'password' => 'RootSecret123!',
        ]));
        self::assertSame(200, $loginSuper->statusCode);
        $superToken = $this->extractNestedString($loginSuper->decodedJson(), 'data', 'token');
        $superHeaders = ['authorization' => 'Bearer ' . $superToken];

        // 2. Sincronizar tasa oficial BCV
        $syncResp = $kernel->handle(new Request('POST', '/api/v1/exchange-rate/sync-bcv', headers: $superHeaders));
        self::assertSame(201, $syncResp->statusCode);
        self::assertSame('60.0000', $this->extractNestedString($syncResp->decodedJson(), 'data', 'rate'));

        // 3. SuperAdmin registra Comercio A + Admin inicial
        $regTenant = $kernel->handle(new Request('POST', '/api/v1/tenants', headers: $superHeaders, body: [
            'business_name' => 'Mercado Caracas Express',
            'legal_name' => 'Caracas Express C.A.',
            'rif' => 'J-40111222-3',
            'fiscal_address' => 'Chacao, Caracas',
            'phone' => '04141112233',
            'license_plan_code' => 'PRO_ANNUAL',
            'license_expires_at' => '2027-06-15T23:59:59+00:00',
            'admin_full_name' => 'Maria Admin',
            'admin_email' => 'admin@caracasexpress.ve',
            'admin_password' => 'AdminPass123!',
        ]));
        self::assertSame(201, $regTenant->statusCode);
        $tenantData = $regTenant->decodedJson()['data'];
        self::assertIsArray($tenantData);
        self::assertIsArray($tenantData['tenant'] ?? null);
        $tenantIdRaw = $tenantData['tenant']['id'] ?? null;
        self::assertIsString($tenantIdRaw);
        $tenantId = $tenantIdRaw;
        self::assertNotSame('', $tenantId);

        // 4. SuperAdmin registra producto en Catalogo Maestro Global (verificado automaticamente)
        $masterResp = $kernel->handle(new Request('POST', '/api/v1/master-catalog', headers: $superHeaders, body: [
            'barcode' => '7591016001011',
            'name' => 'Harina PAN 1Kg',
            'brand' => 'Empresas Polar',
            'unit_of_measure' => 'KG',
            'base_category' => 'Viveres',
        ]));
        self::assertSame(201, $masterResp->statusCode);
        $masterId = $this->extractNestedString($masterResp->decodedJson(), 'data', 'id');

        // 5. Login TenantAdmin
        $loginAdmin = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'admin@caracasexpress.ve',
            'password' => 'AdminPass123!',
        ]));
        self::assertSame(200, $loginAdmin->statusCode);
        $adminToken = $this->extractNestedString($loginAdmin->decodedJson(), 'data', 'token');
        $adminHeaders = ['authorization' => 'Bearer ' . $adminToken];

        // 6. Configurar datos bancarios y modo oscuro del comercio
        $settingsResp = $kernel->handle(new Request('PUT', '/api/v1/tenant/settings', headers: $adminHeaders, body: [
            'business_name' => 'Mercado Caracas Express',
            'legal_name' => 'Caracas Express C.A.',
            'rif' => 'J-40111222-3',
            'fiscal_address' => 'Chacao, Caracas',
            'phone' => '04141112233',
            'dark_mode_enabled' => true,
            'primary_color' => '#0f766e',
            'bank_accounts' => [
                [
                    'bank_name' => 'Banesco',
                    'channel' => 'Pago Movil',
                    'holder_name' => 'Caracas Express C.A.',
                    'holder_document' => 'J-40111222-3',
                    'account_or_phone' => '04141112233',
                ],
            ],
        ]));
        self::assertSame(200, $settingsResp->statusCode);

        // 7. Escanear codigo de barras -> devuelve candidato del Catalogo Maestro
        $scanBefore = $kernel->handle(new Request('GET', '/api/v1/inventory/scan/7591016001011', headers: $adminHeaders));
        self::assertSame(200, $scanBefore->statusCode);
        self::assertSame('MASTER_CATALOG_CANDIDATE', $this->extractNestedString($scanBefore->decodedJson(), 'data', 'match_type'));

        // 8. Adoptar en 1 clic con costo $1.00 y margen 50% ($1.50 -> Bs. 90.00)
        $adoptResp = $kernel->handle(new Request('POST', '/api/v1/inventory/adopt', headers: $adminHeaders, body: [
            'master_product_id' => $masterId,
            'local_sku' => 'PAN-1KG',
            'cost_usd' => '1.00',
            'profit_margin_percent' => '50.00',
            'stock_quantity' => 20,
            'min_stock_quantity' => 5,
        ]));
        self::assertSame(201, $adoptResp->statusCode);
        $tenantProductId = $this->extractNestedString($adoptResp->decodedJson(), 'data', 'id');

        // 9. Crear producto exclusivo del comercio (master_product_id = null)
        $customResp = $kernel->handle(new Request('POST', '/api/v1/inventory/custom', headers: $adminHeaders, body: [
            'local_sku' => 'QUESO-LLANERO',
            'custom_name' => 'Queso Blanco Llanero 1Kg',
            'unit_of_measure' => 'KG',
            'cost_usd' => '4.00',
            'sale_price_usd' => '6.00',
            'stock_quantity' => 10,
            'min_stock_quantity' => 3,
        ]));
        self::assertSame(201, $customResp->statusCode);
        $customProductId = $this->extractNestedString($customResp->decodedJson(), 'data', 'id');

        // 10. Crear vendedor y validar RBAC + aislamiento por X-Tenant-ID
        $sellerResp = $kernel->handle(new Request('POST', '/api/v1/tenant/users', headers: $adminHeaders, body: [
            'full_name' => 'Carlos Vendedor',
            'email' => 'caja@caracasexpress.ve',
            'password' => 'CajaPass123!',
            'role' => 'SELLER',
        ]));
        self::assertSame(201, $sellerResp->statusCode);

        $loginSeller = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'caja@caracasexpress.ve',
            'password' => 'CajaPass123!',
        ]));
        $sellerToken = $this->extractNestedString($loginSeller->decodedJson(), 'data', 'token');
        $sellerHeaders = ['authorization' => 'Bearer ' . $sellerToken];

        // Vendedor NO puede modificar configuracion de tienda (403)
        $forbiddenSettings = $kernel->handle(new Request('PUT', '/api/v1/tenant/settings', headers: $sellerHeaders, body: []));
        self::assertSame(403, $forbiddenSettings->statusCode);

        // Vendedor NO puede suplantar otro X-Tenant-ID (403)
        $tamperedTenant = $kernel->handle(new Request('GET', '/api/v1/inventory', headers: [
            'authorization' => 'Bearer ' . $sellerToken,
            'x-tenant-id' => '99999999-9999-4999-8999-999999999999',
        ]));
        self::assertSame(403, $tamperedTenant->statusCode);

        // 11. Vendedor crea cliente y registra venta mixta (Pago Movil VES + Credito USD)
        $custResp = $kernel->handle(new Request('POST', '/api/v1/customers', headers: $sellerHeaders, body: [
            'full_name' => 'Jose Perez',
            'document_id' => 'V-18123456',
            'whatsapp_phone' => '04249876543',
        ]));
        self::assertSame(201, $custResp->statusCode);
        $customerId = $this->extractNestedString($custResp->decodedJson(), 'data', 'id');

        // 2 Harinas ($3.00) + 1 Queso ($6.00) = $9.00. Paga Bs. 240 ($4.00 Pago Movil) + $5.00 Credito
        $saleResp = $kernel->handle(new Request('POST', '/api/v1/sales', headers: $sellerHeaders, body: [
            'customer_id' => $customerId,
            'items' => [
                ['tenant_product_id' => $tenantProductId, 'quantity' => 2],
                ['tenant_product_id' => $customProductId, 'quantity' => 1],
            ],
            'payments' => [
                ['method' => 'PAGO_MOVIL', 'currency' => 'VES', 'amount' => '240.00', 'reference' => 'PM-554433'],
                ['method' => 'CREDIT', 'currency' => 'USD', 'amount' => '5.00'],
            ],
        ]));
        self::assertSame(201, $saleResp->statusCode);
        $salePayload = $saleResp->decodedJson()['data'];
        self::assertIsArray($salePayload);
        self::assertIsArray($salePayload['credit_account'] ?? null);
        $creditIdRaw = $salePayload['credit_account']['id'] ?? null;
        self::assertIsString($creditIdRaw);
        $creditId = $creditIdRaw;
        self::assertNotSame('', $creditId);

        // 12. Abono parcial en Bs. 120.00 ($2.00) -> saldo pendiente baja a $3.00 (Bs. 180.00)
        $abonoResp = $kernel->handle(new Request('POST', '/api/v1/credits/' . $creditId . '/payments', headers: $sellerHeaders, body: [
            'method' => 'PAGO_MOVIL',
            'currency' => 'VES',
            'amount' => '120.00',
            'reference' => 'PM-778899',
        ]));
        self::assertSame(201, $abonoResp->statusCode);
        $abonoData = $abonoResp->decodedJson()['data'];
        self::assertIsArray($abonoData);
        self::assertIsArray($abonoData['balance'] ?? null);
        self::assertSame('3.00', $abonoData['balance']['usd']);

        // 13. Recordatorio de WhatsApp con saldo bimonetario y datos bancarios del tenant
        $waResp = $kernel->handle(new Request('GET', '/api/v1/credits/' . $creditId . '/whatsapp-reminder', headers: $sellerHeaders));
        self::assertSame(200, $waResp->statusCode);
        $waMsg = $this->extractNestedString($waResp->decodedJson(), 'data', 'message');
        $waLink = $this->extractNestedString($waResp->decodedJson(), 'data', 'deep_link_url');
        self::assertStringContainsString('USD 3.00', $waMsg);
        self::assertStringContainsString('Bs. 180.00', $waMsg);
        self::assertStringContainsString('Banesco', $waMsg);
        self::assertStringStartsWith('https://wa.me/584249876543?text=', $waLink);

        // 14. Segunda venta al contado + Anulacion con reposicion automatica de stock
        $cashSaleResp = $kernel->handle(new Request('POST', '/api/v1/sales', headers: $sellerHeaders, body: [
            'items' => [['tenant_product_id' => $tenantProductId, 'quantity' => 3]],
            'payments' => [['method' => 'CASH_USD', 'currency' => 'USD', 'amount' => '4.50']],
        ]));
        self::assertSame(201, $cashSaleResp->statusCode);
        $cashSaleData = $cashSaleResp->decodedJson()['data'];
        self::assertIsArray($cashSaleData);
        self::assertIsArray($cashSaleData['sale'] ?? null);
        $cashSaleIdRaw = $cashSaleData['sale']['id'] ?? null;
        self::assertIsString($cashSaleIdRaw);
        $cashSaleId = $cashSaleIdRaw;

        $voidResp = $kernel->handle(new Request('POST', '/api/v1/sales/' . $cashSaleId . '/void', headers: $adminHeaders, body: [
            'reason' => 'Cliente cancelo pedido',
        ]));
        self::assertSame(200, $voidResp->statusCode);

        // Verificar stock repuesto: inicio 20 - 2 (venta 1) - 3 (venta 2) + 3 (anulacion) = 18
        $scanAfter = $kernel->handle(new Request('GET', '/api/v1/inventory/scan/7591016001011', headers: $adminHeaders));
        $scanData = $scanAfter->decodedJson()['data'];
        self::assertIsArray($scanData);
        self::assertIsArray($scanData['local_product'] ?? null);
        self::assertSame(18, $scanData['local_product']['stock_quantity']);

        // 15. Analitica y Manifest PWA personalizado
        $dashResp = $kernel->handle(new Request('GET', '/api/v1/analytics/dashboard', headers: $adminHeaders));
        self::assertSame(200, $dashResp->statusCode);

        $manifestResp = $kernel->handle(new Request('GET', '/api/v1/pwa/manifest', query: ['tenant_id' => $tenantId]));
        self::assertSame(200, $manifestResp->statusCode);
        self::assertStringContainsString('Mercado Caracas Express', $manifestResp->body);

        // 16. SuperAdmin revoca licencia -> Middleware bloquea operacion con HTTP 402
        $revokeResp = $kernel->handle(new Request('PUT', '/api/v1/tenants/' . $tenantId . '/license', headers: $superHeaders, body: [
            'plan_code' => 'PRO_ANNUAL',
            'expires_at' => '2027-06-15T23:59:59+00:00',
            'revoked' => true,
        ]));
        self::assertSame(200, $revokeResp->statusCode);

        $blockedResp = $kernel->handle(new Request('GET', '/api/v1/inventory', headers: $adminHeaders));
        self::assertSame(402, $blockedResp->statusCode);
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function extractNestedString(array $decoded, string $first, string $second): string
    {
        $nested = $decoded[$first] ?? null;
        self::assertIsArray($nested);
        $value = $nested[$second] ?? null;
        self::assertIsString($value);

        return $value;
    }
}
