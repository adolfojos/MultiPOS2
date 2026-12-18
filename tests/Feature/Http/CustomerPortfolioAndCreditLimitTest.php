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

final class CustomerPortfolioAndCreditLimitTest extends TestCase
{
    public function testCustomerNormalizationFiltersPaginationCreditLimitAndWhatsAppStatement(): void
    {
        $pdo = PdoConnectionFactory::createSqlite(':memory:');
        (new SchemaMigrator($pdo))->migrateFromFile(dirname(__DIR__, 3) . '/database/migrations/001_schema.sql');

        $fixedNow = new DateTimeImmutable('2026-09-10 10:00:00');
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
            passwordHash: $hasher->hash('Root123!'),
            role: UserRole::SUPER_ADMIN,
            active: true,
            createdAt: $fixedNow,
        ));

        $kernel = new ApplicationKernel($pdo, 'contacts-test-secret', $clock, $bcvProvider);

        $superLogin = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'root@multipos.ve',
            'password' => 'Root123!',
        ]));
        $superHeaders = ['authorization' => 'Bearer ' . $this->nestedString($superLogin->decodedJson(), 'data', 'token')];
        $kernel->handle(new Request('POST', '/api/v1/exchange-rate/sync-bcv', headers: $superHeaders));

        $kernel->handle(new Request('POST', '/api/v1/tenants', headers: $superHeaders, body: [
            'business_name' => 'Ferreteria Central',
            'legal_name' => 'Ferreteria Central C.A.',
            'rif' => 'J-30112233-4',
            'fiscal_address' => 'Maracay, Aragua',
            'phone' => '04141112233',
            'license_plan_code' => 'PRO',
            'license_expires_at' => '2027-09-10T23:59:59+00:00',
            'admin_full_name' => 'Admin Ferre',
            'admin_email' => 'admin@ferre.ve',
            'admin_password' => 'Admin123!',
        ]));

        $adminLogin = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'admin@ferre.ve',
            'password' => 'Admin123!',
        ]));
        $adminHeaders = ['authorization' => 'Bearer ' . $this->nestedString($adminLogin->decodedJson(), 'data', 'token')];

        // Configurar datos bancarios del comercio
        $kernel->handle(new Request('PUT', '/api/v1/tenant/settings', headers: $adminHeaders, body: [
            'business_name' => 'Ferreteria Central',
            'legal_name' => 'Ferreteria Central C.A.',
            'rif' => 'J-30112233-4',
            'fiscal_address' => 'Maracay, Aragua',
            'phone' => '04141112233',
            'bank_accounts' => [
                [
                    'bank_name' => 'Mercantil',
                    'channel' => 'Pago Movil',
                    'holder_name' => 'Ferreteria Central C.A.',
                    'holder_document' => 'J-30112233-4',
                    'account_or_phone' => '04141112233',
                ],
            ],
        ]));

        // Producto de $10.00
        $prodResp = $kernel->handle(new Request('POST', '/api/v1/inventory/custom', headers: $adminHeaders, body: [
            'local_sku' => 'TALADRO-01',
            'custom_name' => 'Taladro Percutor',
            'cost_usd' => '6.00',
            'sale_price_usd' => '10.00',
            'stock_quantity' => 10,
            'min_stock_quantity' => 2,
        ]));
        $productId = $this->nestedString($prodResp->decodedJson(), 'data', 'id');

        // 1. Crear cliente con documento desnormalizado, WhatsApp local y limite de credito USD 15.00
        $c1Resp = $kernel->handle(new Request('POST', '/api/v1/customers', headers: $adminHeaders, body: [
            'full_name' => 'Carlos Mendez',
            'document_id' => 'v 18.123.456',
            'whatsapp_phone' => '0414-555 66 77',
            'credit_limit_usd' => '15.00',
        ]));
        self::assertSame(201, $c1Resp->statusCode);
        self::assertSame('V-18123456', $this->nestedString($c1Resp->decodedJson(), 'data', 'document_id'));
        self::assertSame('+584145556677', $this->nestedString($c1Resp->decodedJson(), 'data', 'whatsapp_phone'));
        $c1Data = $c1Resp->decodedJson()['data'];
        self::assertIsArray($c1Data);
        self::assertIsArray($c1Data['portfolio'] ?? null);
        self::assertSame('UP_TO_DATE', $c1Data['portfolio']['status']);
        self::assertSame('15.00', $c1Data['portfolio']['available_credit_usd']);
        $c1Id = $this->nestedString($c1Resp->decodedJson(), 'data', 'id');

        // 2. Crear segundo cliente sin WhatsApp (para probar filtro with_whatsapp)
        $c2Resp = $kernel->handle(new Request('POST', '/api/v1/customers', headers: $adminHeaders, body: [
            'full_name' => 'Empresa Constructora Alfa',
            'document_id' => 'j 40.999.888-1',
        ]));
        self::assertSame(201, $c2Resp->statusCode);
        self::assertSame('J-40999888-1', $this->nestedString($c2Resp->decodedJson(), 'data', 'document_id'));

        // 3. Intento de venta a credito de $20.00 supera limite de $15.00 -> rechazado (400)
        $exceededSale = $kernel->handle(new Request('POST', '/api/v1/sales', headers: $adminHeaders, body: [
            'customer_id' => $c1Id,
            'items' => [['tenant_product_id' => $productId, 'quantity' => 2]],
            'payments' => [['method' => 'CREDIT', 'currency' => 'USD', 'amount' => '20.00']],
        ]));
        self::assertSame(400, $exceededSale->statusCode);
        self::assertStringContainsString('CREDIT_LIMIT_EXCEEDED', $exceededSale->body);

        // 4. Venta a credito valida de $10.00 con vencimiento en el pasado (mora de 5 dias)
        $validSale = $kernel->handle(new Request('POST', '/api/v1/sales', headers: $adminHeaders, body: [
            'customer_id' => $c1Id,
            'credit_due_date' => '2026-09-05T23:59:59+00:00',
            'items' => [['tenant_product_id' => $productId, 'quantity' => 1]],
            'payments' => [['method' => 'CREDIT', 'currency' => 'USD', 'amount' => '10.00']],
        ]));
        self::assertSame(201, $validSale->statusCode);
        $validData = $validSale->decodedJson()['data'];
        self::assertIsArray($validData);
        self::assertIsArray($validData['credit_account'] ?? null);
        $creditIdRaw = $validData['credit_account']['id'] ?? null;
        self::assertIsString($creditIdRaw);
        $creditId = $creditIdRaw;

        // 5. Verificar filtros y paginacion en GET /api/v1/customers
        $withDebt = $kernel->handle(new Request('GET', '/api/v1/customers', query: ['filter' => 'with_debt', 'page' => '1', 'per_page' => '10'], headers: $adminHeaders));
        self::assertSame(200, $withDebt->statusCode);
        $debtDecoded = $withDebt->decodedJson();
        self::assertIsArray($debtDecoded['data'] ?? null);
        self::assertCount(1, $debtDecoded['data']);
        self::assertIsArray($debtDecoded['meta'] ?? null);
        self::assertSame(1, $debtDecoded['meta']['total']);

        $withWa = $kernel->handle(new Request('GET', '/api/v1/customers', query: ['filter' => 'with_whatsapp'], headers: $adminHeaders));
        self::assertIsArray($withWa->decodedJson()['data'] ?? null);
        self::assertCount(1, $withWa->decodedJson()['data']);

        $overdue = $kernel->handle(new Request('GET', '/api/v1/customers', query: ['filter' => 'overdue'], headers: $adminHeaders));
        self::assertIsArray($overdue->decodedJson()['data'] ?? null);
        self::assertCount(1, $overdue->decodedJson()['data']);

        // 5b. Busqueda bajo demanda para modal POS (por nombre, cedula sin prefijo y telefono)
        foreach (['Carlos', '18123456', '5556677'] as $term) {
            $searchResp = $kernel->handle(new Request('GET', '/api/v1/customers', query: ['q' => $term, 'per_page' => '20'], headers: $adminHeaders));
            self::assertSame(200, $searchResp->statusCode);
            $rows = $searchResp->decodedJson()['data'] ?? null;
            self::assertIsArray($rows);
            self::assertCount(1, $rows, 'Fallo busqueda bajo demanda con termino: ' . $term);
            self::assertIsArray($rows[0] ?? null);
            self::assertSame($c1Id, $rows[0]['id']);
        }

        // 6. Detalle del cliente con trazabilidad de tasa BCV y estado de cuenta WhatsApp
        $detailResp = $kernel->handle(new Request('GET', '/api/v1/customers/' . $c1Id, headers: $adminHeaders));
        self::assertSame(200, $detailResp->statusCode);
        self::assertStringContainsString('100.0000', $detailResp->body);
        self::assertStringContainsString('FAC-000001', $detailResp->body);

        $waResp = $kernel->handle(new Request('GET', '/api/v1/customers/' . $c1Id . '/whatsapp-statement', headers: $adminHeaders));
        self::assertSame(200, $waResp->statusCode);
        $waMsg = $this->nestedString($waResp->decodedJson(), 'data', 'message');
        self::assertStringContainsString('USD 10.00', $waMsg);
        self::assertStringContainsString('Bs. 1000.00', $waMsg);
        self::assertStringContainsString('Mercantil', $waMsg);

        // 7. Bloqueo de baja logica mientras tenga deuda activa
        $blockedDelete = $kernel->handle(new Request('DELETE', '/api/v1/customers/' . $c1Id, headers: $adminHeaders));
        self::assertSame(400, $blockedDelete->statusCode);
        self::assertStringContainsString('CUSTOMER_HAS_OPEN_DEBT', $blockedDelete->body);

        // 8. Saldar credito en VES (Bs. 1000.00 a tasa 100.0000 = $10.00) y luego dar de baja
        $payResp = $kernel->handle(new Request('POST', '/api/v1/credits/' . $creditId . '/payments', headers: $adminHeaders, body: [
            'method' => 'PAGO_MOVIL',
            'currency' => 'VES',
            'amount' => '1000.00',
            'reference' => 'PM-SALDO',
        ]));
        self::assertSame(201, $payResp->statusCode);

        $okDelete = $kernel->handle(new Request('DELETE', '/api/v1/customers/' . $c1Id, headers: $adminHeaders));
        self::assertSame(200, $okDelete->statusCode);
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
