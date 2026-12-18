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

final class FinancesReceivablesAndCashFlowTest extends TestCase
{
    public function testEnrichedReceivablesFiltersPaidProtectionAndCashFlowBreakdown(): void
    {
        $pdo = PdoConnectionFactory::createSqlite(':memory:');
        (new SchemaMigrator($pdo))->migrateFromFile(dirname(__DIR__, 3) . '/database/migrations/001_schema.sql');

        $fixedNow = new DateTimeImmutable('2026-11-10 15:00:00');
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

        $kernel = new ApplicationKernel($pdo, 'finances-test-secret', $clock, $bcvProvider);

        $superLogin = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'root@multipos.ve',
            'password' => 'Root1234!',
        ]));
        $superHeaders = ['authorization' => 'Bearer ' . $this->nestedString($superLogin->decodedJson(), 'data', 'token')];
        $kernel->handle(new Request('POST', '/api/v1/exchange-rate/sync-bcv', headers: $superHeaders));

        $kernel->handle(new Request('POST', '/api/v1/tenants', headers: $superHeaders, body: [
            'business_name' => 'Distribuidora Finanzas',
            'legal_name' => 'Distribuidora Finanzas C.A.',
            'rif' => 'J-30777888-9',
            'fiscal_address' => 'Caracas',
            'phone' => '04147778888',
            'license_plan_code' => 'PRO',
            'license_expires_at' => '2027-11-10T23:59:59+00:00',
            'admin_full_name' => 'Admin Finanzas',
            'admin_email' => 'admin@finanzas.ve',
            'admin_password' => 'Admin1234!',
        ]));

        $adminHeaders = ['authorization' => 'Bearer ' . $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
                'email' => 'admin@finanzas.ve',
                'password' => 'Admin1234!',
            ]))->decodedJson(),
            'data',
            'token',
        )];

        // Producto $10.00
        $prodResp = $kernel->handle(new Request('POST', '/api/v1/inventory/custom', headers: $adminHeaders, body: [
            'local_sku' => 'FIN-PROD-01',
            'custom_name' => 'Caja de Aceite',
            'cost_usd' => '6.00',
            'sale_price_usd' => '10.00',
            'stock_quantity' => 50,
            'min_stock_quantity' => 5,
        ]));
        $prodId = $this->nestedString($prodResp->decodedJson(), 'data', 'id');

        // 2 Clientes
        $c1Id = $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/customers', headers: $adminHeaders, body: [
                'full_name' => 'Elena Morales',
                'document_id' => 'V-14555666',
                'whatsapp_phone' => '04145550001',
            ]))->decodedJson(),
            'data',
            'id',
        );
        $c2Id = $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/customers', headers: $adminHeaders, body: [
                'full_name' => 'Jorge Rivas',
                'document_id' => 'V-20111222',
                'whatsapp_phone' => '04145550002',
            ]))->decodedJson(),
            'data',
            'id',
        );

        // 1. Venta de contado ($10.00 efectivo USD)
        $cashSale = $kernel->handle(new Request('POST', '/api/v1/sales', headers: $adminHeaders, body: [
            'items' => [['tenant_product_id' => $prodId, 'quantity' => 1]],
            'payments' => [['method' => 'CASH_USD', 'currency' => 'USD', 'amount' => '10.00']],
        ]));
        self::assertSame(201, $cashSale->statusCode);

        // 2. Venta a credito vencida (Elena, $20.00, vencio 2026-11-01)
        $overdueSale = $kernel->handle(new Request('POST', '/api/v1/sales', headers: $adminHeaders, body: [
            'customer_id' => $c1Id,
            'credit_due_date' => '2026-11-01T23:59:59+00:00',
            'items' => [['tenant_product_id' => $prodId, 'quantity' => 2]],
            'payments' => [['method' => 'CREDIT', 'currency' => 'USD', 'amount' => '20.00']],
        ]));
        self::assertSame(201, $overdueSale->statusCode);

        // 3. Venta a credito que se pagara completa (Jorge, $10.00, vence 2026-11-25)
        $paidSale = $kernel->handle(new Request('POST', '/api/v1/sales', headers: $adminHeaders, body: [
            'customer_id' => $c2Id,
            'credit_due_date' => '2026-11-25T23:59:59+00:00',
            'items' => [['tenant_product_id' => $prodId, 'quantity' => 1]],
            'payments' => [['method' => 'CREDIT', 'currency' => 'USD', 'amount' => '10.00']],
        ]));
        self::assertSame(201, $paidSale->statusCode);
        $paidSaleData = $paidSale->decodedJson()['data'];
        self::assertIsArray($paidSaleData);
        self::assertIsArray($paidSaleData['credit_account'] ?? null);
        $paidCreditId = $paidSaleData['credit_account']['id'] ?? null;
        self::assertIsString($paidCreditId);

        // Registrar abono completo de Jorge por Pago Movil (Bs. 1000.00 = USD 10.00)
        $payFull = $kernel->handle(new Request('POST', '/api/v1/credits/' . $paidCreditId . '/payments', headers: $adminHeaders, body: [
            'method' => 'PAGO_MOVIL',
            'currency' => 'VES',
            'amount' => '1000.00',
            'reference' => 'PM-FULL-01',
        ]));
        self::assertSame(201, $payFull->statusCode);

        // 4. Intentar abonar sobre cuenta ya PAID -> bloqueado (400 CREDIT_ALREADY_PAID)
        $payAgain = $kernel->handle(new Request('POST', '/api/v1/credits/' . $paidCreditId . '/payments', headers: $adminHeaders, body: [
            'method' => 'CASH_USD',
            'currency' => 'USD',
            'amount' => '1.00',
        ]));
        self::assertSame(400, $payAgain->statusCode);
        self::assertStringContainsString('CREDIT_ALREADY_PAID', $payAgain->body);

        // 5. Intentar recordatorio WhatsApp sobre cuenta ya PAID -> bloqueado (400 CREDIT_ALREADY_PAID)
        $waOnPaid = $kernel->handle(new Request('GET', '/api/v1/credits/' . $paidCreditId . '/whatsapp-reminder', headers: $adminHeaders));
        self::assertSame(400, $waOnPaid->statusCode);
        self::assertStringContainsString('CREDIT_ALREADY_PAID', $waOnPaid->body);

        // 6. Verificar GET /api/v1/credits enriquecido y filtros reales (all, overdue, paid, pending, q)
        $allCredits = $kernel->handle(new Request('GET', '/api/v1/credits', headers: $adminHeaders));
        self::assertSame(200, $allCredits->statusCode);
        $allJson = $allCredits->decodedJson();
        $meta = $allJson['meta'] ?? null;
        self::assertIsArray($meta);
        $summary = $meta['summary'] ?? null;
        self::assertIsArray($summary);
        self::assertSame(2, $summary['total_count']);
        self::assertSame(1, $summary['pending_count']);
        self::assertSame(1, $summary['paid_count']);
        self::assertSame(1, $summary['overdue_count']);

        $overdueOnly = $kernel->handle(new Request('GET', '/api/v1/credits', query: ['status' => 'overdue'], headers: $adminHeaders));
        $overdueRows = $overdueOnly->decodedJson()['data'];
        self::assertIsArray($overdueRows);
        self::assertCount(1, $overdueRows);
        self::assertIsArray($overdueRows[0] ?? null);
        self::assertSame('OVERDUE', $overdueRows[0]['status']);
        self::assertSame('FAC-000002', $overdueRows[0]['invoice_number']);
        self::assertIsArray($overdueRows[0]['customer'] ?? null);
        self::assertSame('Elena Morales', $overdueRows[0]['customer']['full_name']);
        self::assertSame('V-14555666', $overdueRows[0]['customer']['document_id']);

        $paidOnly = $kernel->handle(new Request('GET', '/api/v1/credits', query: ['status' => 'paid'], headers: $adminHeaders));
        $paidRows = $paidOnly->decodedJson()['data'];
        self::assertIsArray($paidRows);
        self::assertCount(1, $paidRows);
        self::assertIsArray($paidRows[0] ?? null);
        self::assertSame('FAC-000003', $paidRows[0]['invoice_number']);

        $byInvoice = $kernel->handle(new Request('GET', '/api/v1/credits', query: ['q' => 'FAC-000002'], headers: $adminHeaders));
        self::assertIsArray($byInvoice->decodedJson()['data']);
        self::assertCount(1, $byInvoice->decodedJson()['data']);

        // 7. Verificar desglose de Flujo de Caja: ventas de contado ($10) vs abonos cobrados ($10) = total $20
        $cfResp = $kernel->handle(new Request('GET', '/api/v1/analytics/cash-flow', query: ['days' => '1'], headers: $adminHeaders));
        self::assertSame(200, $cfResp->statusCode);
        $cf = $cfResp->decodedJson()['data'];
        self::assertIsArray($cf);
        self::assertIsArray($cf['total_inflow'] ?? null);
        self::assertSame('20.00', $cf['total_inflow']['usd']);
        self::assertIsArray($cf['cash_sales_inflow'] ?? null);
        self::assertSame('10.00', $cf['cash_sales_inflow']['usd']);
        self::assertSame(1, $cf['cash_sales_count']);
        self::assertIsArray($cf['credit_collections_inflow'] ?? null);
        self::assertSame('10.00', $cf['credit_collections_inflow']['usd']);
        self::assertSame(1, $cf['credit_collections_count']);
        self::assertIsArray($cf['total_credit_pending'] ?? null);
        self::assertSame('20.00', $cf['total_credit_pending']['usd']);
        self::assertIsArray($cf['by_payment_method'] ?? null);
        self::assertCount(2, $cf['by_payment_method']);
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
