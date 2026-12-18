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

final class SalesHistoryFiltersAndVoidTest extends TestCase
{
    public function testSalesHistoryPreservesFrozenRatesFiltersSummaryDetailAndVoidCleansUpCredit(): void
    {
        $pdo = PdoConnectionFactory::createSqlite(':memory:');
        (new SchemaMigrator($pdo))->migrateFromFile(dirname(__DIR__, 3) . '/database/migrations/001_schema.sql');

        $fixedNow = new DateTimeImmutable('2026-09-10 14:30:00');
        $clock = new readonly class ($fixedNow) implements ClockInterface {
            public function __construct(private DateTimeImmutable $now) {}

            public function now(): DateTimeImmutable
            {
                return $this->now;
            }
        };

        $bcvProvider = new class implements BcvRateProviderInterface {
            public string $rateDecimal = '100.0000';

            public function fetchOfficialUsdRate(): ExchangeRate
            {
                return ExchangeRate::fromDecimalString($this->rateDecimal);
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

        $kernel = new ApplicationKernel($pdo, 'history-test-secret', $clock, $bcvProvider);

        $superLogin = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'root@multipos.ve',
            'password' => 'Root123!',
        ]));
        $superHeaders = ['authorization' => 'Bearer ' . $this->nestedString($superLogin->decodedJson(), 'data', 'token')];

        // 1. Sincronizar tasa inicial BCV = 100.0000 Bs/USD
        $sync1 = $kernel->handle(new Request('POST', '/api/v1/exchange-rate/sync-bcv', headers: $superHeaders));
        self::assertSame(201, $sync1->statusCode);

        // 2. Crear Tenant A y Tenant B (para verificar aislamiento multitenant en GET /sales/{id})
        $kernel->handle(new Request('POST', '/api/v1/tenants', headers: $superHeaders, body: [
            'business_name' => 'Abasto Norte',
            'legal_name' => 'Abasto Norte C.A.',
            'rif' => 'J-30998877-1',
            'fiscal_address' => 'Valencia, Carabobo',
            'phone' => '04121234567',
            'license_plan_code' => 'PRO',
            'license_expires_at' => '2027-09-10T23:59:59+00:00',
            'admin_full_name' => 'Admin Norte',
            'admin_email' => 'admin@norte.ve',
            'admin_password' => 'Admin123!',
        ]));
        $kernel->handle(new Request('POST', '/api/v1/tenants', headers: $superHeaders, body: [
            'business_name' => 'Abasto Sur',
            'legal_name' => 'Abasto Sur C.A.',
            'rif' => 'J-30998878-2',
            'fiscal_address' => 'Barquisimeto, Lara',
            'phone' => '04141234567',
            'license_plan_code' => 'PRO',
            'license_expires_at' => '2027-09-10T23:59:59+00:00',
            'admin_full_name' => 'Admin Sur',
            'admin_email' => 'admin@sur.ve',
            'admin_password' => 'Admin123!',
        ]));

        $adminALogin = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'admin@norte.ve',
            'password' => 'Admin123!',
        ]));
        $adminAHeaders = ['authorization' => 'Bearer ' . $this->nestedString($adminALogin->decodedJson(), 'data', 'token')];

        $adminBLogin = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'admin@sur.ve',
            'password' => 'Admin123!',
        ]));
        $adminBHeaders = ['authorization' => 'Bearer ' . $this->nestedString($adminBLogin->decodedJson(), 'data', 'token')];

        // 3. Crear producto ($10.00, stock 10) y cliente en Tenant A
        $prodResp = $kernel->handle(new Request('POST', '/api/v1/inventory/custom', headers: $adminAHeaders, body: [
            'local_sku' => 'CAFE-500G',
            'custom_name' => 'Cafe Molido 500g',
            'cost_usd' => '6.00',
            'sale_price_usd' => '10.00',
            'stock_quantity' => 10,
            'min_stock_quantity' => 2,
        ]));
        self::assertSame(201, $prodResp->statusCode);
        $productId = $this->nestedString($prodResp->decodedJson(), 'data', 'id');

        $custResp = $kernel->handle(new Request('POST', '/api/v1/customers', headers: $adminAHeaders, body: [
            'full_name' => 'Ana Maria Torres',
            'document_id' => 'V-19888777',
            'whatsapp_phone' => '04149998877',
            'credit_limit_usd' => '50.00',
        ]));
        self::assertSame(201, $custResp->statusCode);
        $customerId = $this->nestedString($custResp->decodedJson(), 'data', 'id');

        // 4. Venta 1 (Contado Pago Movil) a tasa 100.0000 -> $10.00 = Bs. 1000.00
        $sale1Resp = $kernel->handle(new Request('POST', '/api/v1/sales', headers: $adminAHeaders, body: [
            'items' => [['tenant_product_id' => $productId, 'quantity' => 1]],
            'payments' => [[
                'method' => 'PAGO_MOVIL',
                'currency' => 'VES',
                'amount' => '1000.00',
                'reference' => 'REF-778899',
            ]],
        ]));
        self::assertSame(201, $sale1Resp->statusCode);
        $sale1Data = $sale1Resp->decodedJson()['data'];
        self::assertIsArray($sale1Data);
        self::assertIsArray($sale1Data['sale'] ?? null);
        $sale1Id = $sale1Data['sale']['id'] ?? null;
        self::assertIsString($sale1Id);

        // 5. Cambiar tasa global BCV a 200.0000 y registrar Venta 2 (A credito) -> $20.00 = Bs. 4000.00
        $bcvProvider->rateDecimal = '200.0000';
        $sync2 = $kernel->handle(new Request('POST', '/api/v1/exchange-rate/sync-bcv', headers: $superHeaders));
        self::assertSame(201, $sync2->statusCode);

        $sale2Resp = $kernel->handle(new Request('POST', '/api/v1/sales', headers: $adminAHeaders, body: [
            'customer_id' => $customerId,
            'credit_due_date' => '2026-09-25T23:59:59+00:00',
            'items' => [['tenant_product_id' => $productId, 'quantity' => 2]],
            'payments' => [[
                'method' => 'CREDIT',
                'currency' => 'USD',
                'amount' => '20.00',
            ]],
        ]));
        self::assertSame(201, $sale2Resp->statusCode);
        $sale2Data = $sale2Resp->decodedJson()['data'];
        self::assertIsArray($sale2Data);
        self::assertIsArray($sale2Data['sale'] ?? null);
        $sale2Id = $sale2Data['sale']['id'] ?? null;
        self::assertIsString($sale2Id);

        // 6. Listar historial sin filtros: debe preservar tasas historicas 100 y 200 y sumar $30.00 / Bs. 5000.00
        $listAll = $kernel->handle(new Request('GET', '/api/v1/sales', headers: $adminAHeaders));
        self::assertSame(200, $listAll->statusCode);
        $allJson = $listAll->decodedJson();
        $allItems = $allJson['data'];
        self::assertIsArray($allItems);
        self::assertCount(2, $allItems);

        $metaAll = $allJson['meta'] ?? null;
        self::assertIsArray($metaAll);
        self::assertSame(2, $metaAll['total']);
        $summaryAll = $metaAll['summary'] ?? null;
        self::assertIsArray($summaryAll);
        self::assertSame(2, $summaryAll['completed_count']);
        self::assertSame(0, $summaryAll['voided_count']);
        self::assertSame(1, $summaryAll['credit_count']);
        self::assertSame(1, $summaryAll['cash_count']);
        self::assertSame('30.00', $summaryAll['completed_total_usd']);
        self::assertSame('5000.00', $summaryAll['completed_total_ves']);

        $byId = [];

        foreach ($allItems as $row) {
            self::assertIsArray($row);
            $id = $row['id'] ?? null;
            self::assertIsString($id);
            $byId[$id] = $row;
        }

        self::assertSame('100.0000', $byId[$sale1Id]['applied_rate']);
        self::assertSame('1000.00', $byId[$sale1Id]['total_ves']);
        self::assertSame('CASH', $byId[$sale1Id]['sale_condition']);
        self::assertNull($byId[$sale1Id]['customer']);

        self::assertSame('200.0000', $byId[$sale2Id]['applied_rate']);
        self::assertSame('4000.00', $byId[$sale2Id]['total_ves']);
        self::assertSame('CREDIT', $byId[$sale2Id]['sale_condition']);
        self::assertIsArray($byId[$sale2Id]['customer']);
        self::assertSame('Ana Maria Torres', $byId[$sale2Id]['customer']['full_name']);
        self::assertIsArray($byId[$sale2Id]['credit_info']);
        self::assertSame('20.00', $byId[$sale2Id]['credit_info']['balance_usd']);

        // 7. Filtros acumulables y paginacion
        $byCustomer = $kernel->handle(new Request('GET', '/api/v1/sales', query: ['q' => 'Ana'], headers: $adminAHeaders));
        self::assertSame(200, $byCustomer->statusCode);
        self::assertIsArray($byCustomer->decodedJson()['data']);
        self::assertCount(1, $byCustomer->decodedJson()['data']);
        $metaCust = $byCustomer->decodedJson()['meta'];
        self::assertIsArray($metaCust);
        self::assertIsArray($metaCust['summary']);
        self::assertSame('20.00', $metaCust['summary']['completed_total_usd']);
        self::assertSame('4000.00', $metaCust['summary']['completed_total_ves']);

        $byRef = $kernel->handle(new Request('GET', '/api/v1/sales', query: ['q' => 'REF-778899'], headers: $adminAHeaders));
        self::assertSame(200, $byRef->statusCode);
        self::assertIsArray($byRef->decodedJson()['data']);
        self::assertCount(1, $byRef->decodedJson()['data']);

        $byCredit = $kernel->handle(new Request('GET', '/api/v1/sales', query: ['status' => 'credit'], headers: $adminAHeaders));
        self::assertSame(200, $byCredit->statusCode);
        self::assertIsArray($byCredit->decodedJson()['data']);
        self::assertCount(1, $byCredit->decodedJson()['data']);

        $byMethod = $kernel->handle(new Request('GET', '/api/v1/sales', query: ['payment_method' => 'PAGO_MOVIL'], headers: $adminAHeaders));
        self::assertSame(200, $byMethod->statusCode);
        self::assertIsArray($byMethod->decodedJson()['data']);
        self::assertCount(1, $byMethod->decodedJson()['data']);

        $byAmount = $kernel->handle(new Request('GET', '/api/v1/sales', query: ['min_usd' => '15.00', 'max_usd' => '25.00'], headers: $adminAHeaders));
        self::assertSame(200, $byAmount->statusCode);
        self::assertIsArray($byAmount->decodedJson()['data']);
        self::assertCount(1, $byAmount->decodedJson()['data']);

        $byDateMatch = $kernel->handle(new Request('GET', '/api/v1/sales', query: ['from' => '2026-09-10', 'to' => '2026-09-10'], headers: $adminAHeaders));
        self::assertSame(200, $byDateMatch->statusCode);
        self::assertIsArray($byDateMatch->decodedJson()['data']);
        self::assertCount(2, $byDateMatch->decodedJson()['data']);

        $byDateEmpty = $kernel->handle(new Request('GET', '/api/v1/sales', query: ['from' => '2026-09-11', 'to' => '2026-09-12'], headers: $adminAHeaders));
        self::assertSame(200, $byDateEmpty->statusCode);
        self::assertIsArray($byDateEmpty->decodedJson()['data']);
        self::assertCount(0, $byDateEmpty->decodedJson()['data']);

        $paginated = $kernel->handle(new Request('GET', '/api/v1/sales', query: ['per_page' => '1', 'page' => '1'], headers: $adminAHeaders));
        self::assertSame(200, $paginated->statusCode);
        $pagJson = $paginated->decodedJson();
        self::assertIsArray($pagJson['data']);
        self::assertCount(1, $pagJson['data']);
        self::assertIsArray($pagJson['meta']);
        self::assertSame(2, $pagJson['meta']['total']);
        self::assertSame(2, $pagJson['meta']['total_pages']);
        self::assertIsArray($pagJson['meta']['summary']);
        self::assertSame('30.00', $pagJson['meta']['summary']['completed_total_usd']);

        // 8. Detalle previo GET /api/v1/sales/{id} + aislamiento multitenant
        $detailResp = $kernel->handle(new Request('GET', '/api/v1/sales/' . $sale2Id, headers: $adminAHeaders));
        self::assertSame(200, $detailResp->statusCode);
        $detailData = $detailResp->decodedJson()['data'];
        self::assertIsArray($detailData);
        self::assertSame('200.0000', $detailData['applied_rate']);
        self::assertIsArray($detailData['items']);
        self::assertCount(1, $detailData['items']);
        self::assertIsArray($detailData['items'][0] ?? null);
        self::assertSame('Cafe Molido 500g', $detailData['items'][0]['name']);

        $crossTenantDetail = $kernel->handle(new Request('GET', '/api/v1/sales/' . $sale2Id, headers: $adminBHeaders));
        self::assertSame(404, $crossTenantDetail->statusCode);

        // 9. Anular venta a credito SIN motivo (motivo opcional) -> repone stock y elimina CreditAccount sin abonos
        $voidResp = $kernel->handle(new Request('POST', '/api/v1/sales/' . $sale2Id . '/void', headers: $adminAHeaders, body: []));
        self::assertSame(200, $voidResp->statusCode);
        $voidData = $voidResp->decodedJson()['data'];
        self::assertIsArray($voidData);
        self::assertSame('VOIDED', $voidData['status']);
        self::assertSame('Anulacion administrativa', $voidData['void_reason']);

        // Verificar que la cuenta por cobrar sin abonos fue eliminada
        $creditsAfterVoid = $kernel->handle(new Request('GET', '/api/v1/credits', headers: $adminAHeaders));
        self::assertSame(200, $creditsAfterVoid->statusCode);
        self::assertIsArray($creditsAfterVoid->decodedJson()['data']);
        self::assertCount(0, $creditsAfterVoid->decodedJson()['data']);

        // Verificar reposicion de stock (10 inicial - 1 venta1 - 2 venta2 + 2 anulacion = 9)
        $invAfterVoid = $kernel->handle(new Request('GET', '/api/v1/inventory', headers: $adminAHeaders));
        self::assertSame(200, $invAfterVoid->statusCode);
        $invItems = $invAfterVoid->decodedJson()['data'];
        self::assertIsArray($invItems);
        self::assertIsArray($invItems[0] ?? null);
        self::assertSame(9, $invItems[0]['stock_quantity']);

        // Verificar resumen actualizado y filtro status=voided
        $listAfterVoid = $kernel->handle(new Request('GET', '/api/v1/sales', headers: $adminAHeaders));
        $metaAfterVoid = $listAfterVoid->decodedJson()['meta'];
        self::assertIsArray($metaAfterVoid);
        self::assertIsArray($metaAfterVoid['summary']);
        self::assertSame(1, $metaAfterVoid['summary']['completed_count']);
        self::assertSame(1, $metaAfterVoid['summary']['voided_count']);
        self::assertSame('10.00', $metaAfterVoid['summary']['completed_total_usd']);
        self::assertSame('1000.00', $metaAfterVoid['summary']['completed_total_ves']);
        self::assertSame('20.00', $metaAfterVoid['summary']['voided_total_usd']);
        self::assertSame('4000.00', $metaAfterVoid['summary']['voided_total_ves']);

        $voidedOnly = $kernel->handle(new Request('GET', '/api/v1/sales', query: ['status' => 'voided'], headers: $adminAHeaders));
        self::assertSame(200, $voidedOnly->statusCode);
        $voidedRows = $voidedOnly->decodedJson()['data'];
        self::assertIsArray($voidedRows);
        self::assertCount(1, $voidedRows);
        self::assertIsArray($voidedRows[0] ?? null);
        self::assertSame($sale2Id, $voidedRows[0]['id']);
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
