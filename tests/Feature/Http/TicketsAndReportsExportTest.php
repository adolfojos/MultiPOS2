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

final class TicketsAndReportsExportTest extends TestCase
{
    public function testThermalTicketsHtmlAndTextAndCsvAdministrativeReports(): void
    {
        $pdo = PdoConnectionFactory::createSqlite(':memory:');
        (new SchemaMigrator($pdo))->migrateFromFile(dirname(__DIR__, 3) . '/database/migrations/001_schema.sql');

        $fixedNow = new DateTimeImmutable('2026-07-01 11:30:00');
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
                return ExchangeRate::fromDecimalString('65.0000');
            }
        };

        $hasher = new Argon2PasswordHasher();
        (new PdoUserRepository($pdo))->save(new User(
            id: Uuid::fromString('00000000-0000-4000-8000-000000000001'),
            tenantId: null,
            fullName: 'Root Platform',
            email: Email::fromString('root@multipos.ve'),
            passwordHash: $hasher->hash('RootPass123!'),
            role: UserRole::SUPER_ADMIN,
            active: true,
            createdAt: $fixedNow,
        ));

        $kernel = new ApplicationKernel($pdo, 'phase4-test-secret', $clock, $bcvProvider);

        // Login SuperAdmin, sync BCV y alta de comercio
        $superLogin = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'root@multipos.ve',
            'password' => 'RootPass123!',
        ]));
        $superHeaders = ['authorization' => 'Bearer ' . $this->nestedString($superLogin->decodedJson(), 'data', 'token')];

        $kernel->handle(new Request('POST', '/api/v1/exchange-rate/sync-bcv', headers: $superHeaders));

        $kernel->handle(new Request('POST', '/api/v1/tenants', headers: $superHeaders, body: [
            'business_name' => 'Bodegon Los Palos Grandes',
            'legal_name' => 'Inversiones LPG C.A.',
            'rif' => 'J-30999888-1',
            'fiscal_address' => 'Los Palos Grandes, Caracas',
            'phone' => '04129998877',
            'license_plan_code' => 'PRO',
            'license_expires_at' => '2027-07-01T23:59:59+00:00',
            'admin_full_name' => 'Laura Admin',
            'admin_email' => 'laura@lpg.ve',
            'admin_password' => 'LauraPass123!',
        ]));

        // Login Admin comercio y configurar ticket 58mm
        $adminLogin = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'laura@lpg.ve',
            'password' => 'LauraPass123!',
        ]));
        $adminHeaders = ['authorization' => 'Bearer ' . $this->nestedString($adminLogin->decodedJson(), 'data', 'token')];

        $kernel->handle(new Request('PUT', '/api/v1/tenant/settings', headers: $adminHeaders, body: [
            'business_name' => 'Bodegon Los Palos Grandes',
            'legal_name' => 'Inversiones LPG C.A.',
            'rif' => 'J-30999888-1',
            'fiscal_address' => 'Los Palos Grandes, Caracas',
            'phone' => '04129998877',
            'ticket_header_text' => 'Bienvenido a LPG',
            'ticket_footer_text' => 'Vuelva pronto!',
            'ticket_paper_width_mm' => 58,
            'ticket_show_rif' => true,
            'ticket_show_exchange_rate' => true,
        ]));

        // Crear vendedor para probar RBAC de exportaciones
        $kernel->handle(new Request('POST', '/api/v1/tenant/users', headers: $adminHeaders, body: [
            'full_name' => 'Pedro Caja',
            'email' => 'pedro@lpg.ve',
            'password' => 'PedroPass123!',
            'role' => 'SELLER',
        ]));
        $sellerLogin = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'pedro@lpg.ve',
            'password' => 'PedroPass123!',
        ]));
        $sellerHeaders = ['authorization' => 'Bearer ' . $this->nestedString($sellerLogin->decodedJson(), 'data', 'token')];

        // Crear producto y cliente
        $prodResp = $kernel->handle(new Request('POST', '/api/v1/inventory/custom', headers: $adminHeaders, body: [
            'local_sku' => 'CAFE-500G',
            'custom_name' => 'Cafe Molido Gourmet 500g',
            'unit_of_measure' => 'UNIT',
            'cost_usd' => '3.00',
            'sale_price_usd' => '5.00',
            'stock_quantity' => 15,
            'min_stock_quantity' => 5,
        ]));
        $productId = $this->nestedString($prodResp->decodedJson(), 'data', 'id');

        $custResp = $kernel->handle(new Request('POST', '/api/v1/customers', headers: $adminHeaders, body: [
            'full_name' => '=FormulaCliente',
            'document_id' => 'V-15000111',
            'whatsapp_phone' => '04141110000',
        ]));
        $customerId = $this->nestedString($custResp->decodedJson(), 'data', 'id');

        // Registrar venta mixta (Efectivo USD + Credito)
        $saleResp = $kernel->handle(new Request('POST', '/api/v1/sales', headers: $sellerHeaders, body: [
            'customer_id' => $customerId,
            'items' => [['tenant_product_id' => $productId, 'quantity' => 2]],
            'payments' => [
                ['method' => 'CASH_USD', 'currency' => 'USD', 'amount' => '4.00'],
                ['method' => 'CREDIT', 'currency' => 'USD', 'amount' => '6.00'],
            ],
        ]));
        self::assertSame(201, $saleResp->statusCode);
        $saleData = $saleResp->decodedJson()['data'];
        self::assertIsArray($saleData);
        self::assertIsArray($saleData['sale'] ?? null);
        $saleIdRaw = $saleData['sale']['id'] ?? null;
        self::assertIsString($saleIdRaw);
        $saleId = $saleIdRaw;

        // 1. Ticket HTML 58mm (accesible por Vendedor)
        $htmlTicket = $kernel->handle(new Request('GET', '/api/v1/sales/' . $saleId . '/ticket', query: ['format' => 'html'], headers: $sellerHeaders));
        self::assertSame(200, $htmlTicket->statusCode);
        self::assertStringContainsString('text/html', $htmlTicket->headers['Content-Type'] ?? '');
        self::assertStringContainsString('width: 58mm', $htmlTicket->body);
        self::assertStringContainsString('J-30999888-1', $htmlTicket->body);
        self::assertStringContainsString('65.0000', $htmlTicket->body);
        self::assertStringContainsString('USD 10.00', $htmlTicket->body);
        self::assertStringContainsString('Bs. 650.00', $htmlTicket->body);
        self::assertStringContainsString('Vuelva pronto!', $htmlTicket->body);

        // 2. Ticket TXT ESC/POS
        $txtTicket = $kernel->handle(new Request('GET', '/api/v1/sales/' . $saleId . '/ticket', query: ['format' => 'text'], headers: $sellerHeaders));
        self::assertSame(200, $txtTicket->statusCode);
        self::assertStringContainsString('text/plain', $txtTicket->headers['Content-Type'] ?? '');
        self::assertStringContainsString('FAC-000001', $txtTicket->body);
        self::assertStringContainsString('TOTAL VES:', $txtTicket->body);

        // 3. Anular venta y verificar marca ANULADO en ticket
        $voidResp = $kernel->handle(new Request('POST', '/api/v1/sales/' . $saleId . '/void', headers: $adminHeaders, body: [
            'reason' => 'Prueba de impresion anulada',
        ]));
        self::assertSame(200, $voidResp->statusCode);

        $voidedTicket = $kernel->handle(new Request('GET', '/api/v1/sales/' . $saleId . '/ticket', query: ['format' => 'text'], headers: $adminHeaders));
        self::assertStringContainsString('*** COMPROBANTE ANULADO ***', $voidedTicket->body);

        // 3b. Registrar una segunda venta a credito vigente para verificar exportacion de cartera (receivables)
        $activeCreditSale = $kernel->handle(new Request('POST', '/api/v1/sales', headers: $sellerHeaders, body: [
            'customer_id' => $customerId,
            'items' => [['tenant_product_id' => $productId, 'quantity' => 2]],
            'payments' => [
                ['method' => 'CASH_USD', 'currency' => 'USD', 'amount' => '4.00'],
                ['method' => 'CREDIT', 'currency' => 'USD', 'amount' => '6.00'],
            ],
        ]));
        self::assertSame(201, $activeCreditSale->statusCode);

        // 4. Vendedor bloqueado en exportacion CSV administrativa (403)
        $forbiddenCsv = $kernel->handle(new Request('GET', '/api/v1/analytics/export/sales', headers: $sellerHeaders));
        self::assertSame(403, $forbiddenCsv->statusCode);

        // 5. Exportaciones CSV de los 4 reportes para TenantAdmin
        foreach (['sales', 'cash-flow', 'inventory-valuation', 'receivables'] as $type) {
            $csvResp = $kernel->handle(new Request('GET', '/api/v1/analytics/export/' . $type, headers: $adminHeaders));
            self::assertSame(200, $csvResp->statusCode, 'Fallo exportacion CSV de ' . $type);
            self::assertStringContainsString('text/csv', $csvResp->headers['Content-Type'] ?? '');
            self::assertStringStartsWith("\xEF\xBB\xBF", $csvResp->body);
        }

        // Verificar proteccion anti-formula CSV en receivables (=FormulaCliente -> '=FormulaCliente)
        $recCsv = $kernel->handle(new Request('GET', '/api/v1/analytics/export/receivables', headers: $adminHeaders));
        self::assertStringContainsString("'=FormulaCliente", $recCsv->body);
        self::assertStringContainsString('390.00', $recCsv->body);
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function nestedString(array $decoded, string $first, string $second): string
    {
        $nested = $decoded[$first] ?? null;
        self::assertIsArray($nested);
        $value = $nested[$second] ?? null;
        self::assertIsString($value);

        return $value;
    }
}
