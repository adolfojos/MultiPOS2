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

final class MasterCatalogCurationAndSearchTest extends TestCase
{
    public function testMasterCatalogSearchPaginationCountsCurationWithReasonAndGenericEanControl(): void
    {
        $pdo = PdoConnectionFactory::createSqlite(':memory:');
        (new SchemaMigrator($pdo))->migrateFromFile(dirname(__DIR__, 3) . '/database/migrations/001_schema.sql');

        $fixedNow = new DateTimeImmutable('2026-12-15 08:00:00');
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

        $kernel = new ApplicationKernel($pdo, 'master-curation-secret', $clock, $bcvProvider);

        $superLogin = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'root@multipos.ve',
            'password' => 'Root1234!',
        ]));
        $superHeaders = ['authorization' => 'Bearer ' . $this->nestedString($superLogin->decodedJson(), 'data', 'token')];
        $kernel->handle(new Request('POST', '/api/v1/exchange-rate/sync-bcv', headers: $superHeaders));

        // Crear comercio proponente
        $kernel->handle(new Request('POST', '/api/v1/tenants', headers: $superHeaders, body: [
            'business_name' => 'Bodegon Los Andes',
            'legal_name' => 'Bodegon Los Andes C.A.',
            'rif' => 'J-30991122-3',
            'fiscal_address' => 'Merida',
            'phone' => '04149911223',
            'license_plan_code' => 'PRO',
            'license_expires_at' => '2027-12-15T23:59:59+00:00',
            'admin_full_name' => 'Admin Andes',
            'admin_email' => 'admin@andes.ve',
            'admin_password' => 'Admin1234!',
        ]));

        $tenantAdminHeaders = ['authorization' => 'Bearer ' . $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
                'email' => 'admin@andes.ve',
                'password' => 'Admin1234!',
            ]))->decodedJson(),
            'data',
            'token',
        )];

        // 1. Codigo EAN generico 0000000000000 debe ser rechazado (422)
        $genericEanResp = $kernel->handle(new Request('POST', '/api/v1/master-catalog', headers: $superHeaders, body: [
            'barcode' => '0000000000000',
            'name' => 'Producto Falso',
            'brand' => 'Generica',
            'unit_of_measure' => 'UNIT',
            'base_category' => 'General',
        ]));
        self::assertSame(422, $genericEanResp->statusCode);

        // 2. SuperAdmin crea producto con EAN valido -> VERIFIED, origen Plataforma
        $p1Resp = $kernel->handle(new Request('POST', '/api/v1/master-catalog', headers: $superHeaders, body: [
            'barcode' => '7591016001011',
            'name' => 'Harina Precocida 1Kg',
            'brand' => 'P.A.N.',
            'unit_of_measure' => 'KG',
            'base_category' => 'Viveres',
            'short_description' => 'Harina de maiz blanco precocida especial para arepas.',
        ]));
        self::assertSame(201, $p1Resp->statusCode);
        $p1Data = $p1Resp->decodedJson()['data'];
        self::assertIsArray($p1Data);
        self::assertSame('VALID_EAN', $p1Data['barcode_status']);
        self::assertFalse($p1Data['barcode_is_generic']);
        self::assertNull($p1Data['proposed_by_tenant_name']);

        // 3. SuperAdmin crea producto marcado "Sin EAN / Interno" -> genera INT-... y barcode_is_generic=true
        $p2Resp = $kernel->handle(new Request('POST', '/api/v1/master-catalog', headers: $superHeaders, body: [
            'internal_without_ean' => true,
            'name' => 'Queso Ahumado Artesanal',
            'brand' => 'Finca Andina',
            'unit_of_measure' => 'KG',
            'base_category' => 'Lacteos',
            'short_description' => 'Empacado al vacio con sabor ahumado tradicional.',
        ]));
        self::assertSame(201, $p2Resp->statusCode);
        $p2Data = $p2Resp->decodedJson()['data'];
        self::assertIsArray($p2Data);
        self::assertSame('GENERIC_INTERNAL', $p2Data['barcode_status']);
        self::assertTrue($p2Data['barcode_is_generic']);
        self::assertIsString($p2Data['barcode'] ?? null);
        self::assertStringStartsWith('INT-', $p2Data['barcode']);

        // 4. TenantAdmin propone producto -> PENDING con proposed_by_tenant_name = "Bodegon Los Andes"
        $p3Resp = $kernel->handle(new Request('POST', '/api/v1/master-catalog', headers: $tenantAdminHeaders, body: [
            'barcode' => '7591016002025',
            'name' => 'Aceite Vegetal 1L',
            'brand' => 'Mazeite',
            'unit_of_measure' => 'LITER',
            'base_category' => 'Aceites',
            'short_description' => 'Botella transparente con tapa dosificadora.',
        ]));
        self::assertSame(201, $p3Resp->statusCode);
        $p3Data = $p3Resp->decodedJson()['data'];
        self::assertIsArray($p3Data);
        self::assertSame('PENDING', $p3Data['verification_status']);
        self::assertSame('Bodegon Los Andes', $p3Data['proposed_by_tenant_name']);
        $p3Id = $p3Data['id'] ?? null;
        self::assertIsString($p3Id);

        // TenantAdmin NO puede curar (403)
        $forbiddenCurate = $kernel->handle(new Request('PATCH', '/api/v1/master-catalog/' . $p3Id . '/curate', headers: $tenantAdminHeaders, body: [
            'verification_status' => 'VERIFIED',
        ]));
        self::assertSame(403, $forbiddenCurate->statusCode);

        // 5. Contadores por estado y paginacion en GET /api/v1/master-catalog
        $listPage1 = $kernel->handle(new Request('GET', '/api/v1/master-catalog', query: ['page' => '1', 'per_page' => '2'], headers: $superHeaders));
        self::assertSame(200, $listPage1->statusCode);
        $json1 = $listPage1->decodedJson();
        self::assertIsArray($json1['data']);
        self::assertCount(2, $json1['data']);
        $meta1 = $json1['meta'] ?? null;
        self::assertIsArray($meta1);
        self::assertSame(3, $meta1['total']);
        self::assertSame(2, $meta1['total_pages']);
        $counts1 = $meta1['counts'] ?? null;
        self::assertIsArray($counts1);
        self::assertSame(3, $counts1['all']);
        self::assertSame(2, $counts1['verified']);
        self::assertSame(1, $counts1['pending']);
        self::assertSame(0, $counts1['rejected']);

        // Busqueda ampliada por descripcion ("dosificadora") y categoria ("Lacteos")
        $byDesc = $kernel->handle(new Request('GET', '/api/v1/master-catalog', query: ['q' => 'dosificadora'], headers: $superHeaders));
        self::assertIsArray($byDesc->decodedJson()['data']);
        self::assertCount(1, $byDesc->decodedJson()['data']);

        $byCat = $kernel->handle(new Request('GET', '/api/v1/master-catalog', query: ['q' => 'Lacteos'], headers: $superHeaders));
        self::assertIsArray($byCat->decodedJson()['data']);
        self::assertCount(1, $byCat->decodedJson()['data']);

        // 6. Rechazar sin motivo -> rechazado (422); rechazar CON motivo -> persiste rejection_reason
        $rejectNoReason = $kernel->handle(new Request('PATCH', '/api/v1/master-catalog/' . $p3Id . '/curate', headers: $superHeaders, body: [
            'verification_status' => 'REJECTED',
            'rejection_reason' => '   ',
        ]));
        self::assertSame(422, $rejectNoReason->statusCode);

        $rejectOk = $kernel->handle(new Request('PATCH', '/api/v1/master-catalog/' . $p3Id . '/curate', headers: $superHeaders, body: [
            'verification_status' => 'REJECTED',
            'rejection_reason' => 'Falta especificar presentacion exacta',
        ]));
        self::assertSame(200, $rejectOk->statusCode);
        $rejData = $rejectOk->decodedJson()['data'];
        self::assertIsArray($rejData);
        self::assertSame('REJECTED', $rejData['verification_status']);
        self::assertSame('Falta especificar presentacion exacta', $rejData['rejection_reason']);

        // Contadores actualizados tras rechazar: 2 verified, 0 pending, 1 rejected
        $afterRej = $kernel->handle(new Request('GET', '/api/v1/master-catalog', headers: $superHeaders));
        $metaRej = $afterRej->decodedJson()['meta'];
        self::assertIsArray($metaRej);
        self::assertIsArray($metaRej['counts']);
        self::assertSame(0, $metaRej['counts']['pending']);
        self::assertSame(1, $metaRej['counts']['rejected']);

        // Re-verificar limpia rejection_reason
        $reVerify = $kernel->handle(new Request('PATCH', '/api/v1/master-catalog/' . $p3Id . '/curate', headers: $superHeaders, body: [
            'verification_status' => 'VERIFIED',
        ]));
        self::assertSame(200, $reVerify->statusCode);
        $rvData = $reVerify->decodedJson()['data'];
        self::assertIsArray($rvData);
        self::assertSame('VERIFIED', $rvData['verification_status']);
        self::assertNull($rvData['rejection_reason']);

        // 7. SuperAdmin puede corregir EAN interno a un EAN-13 comercial valido durante curacion
        $p2Id = $p2Data['id'] ?? null;
        self::assertIsString($p2Id);
        $fixEan = $kernel->handle(new Request('PUT', '/api/v1/master-catalog/' . $p2Id, headers: $superHeaders, body: [
            'barcode' => '4006381333931',
            'name' => 'Queso Ahumado Artesanal',
            'brand' => 'Finca Andina',
            'unit_of_measure' => 'KG',
            'base_category' => 'Lacteos',
            'short_description' => 'Empacado al vacio con sabor ahumado tradicional.',
        ]));
        self::assertSame(200, $fixEan->statusCode);
        $fixedData = $fixEan->decodedJson()['data'];
        self::assertIsArray($fixedData);
        self::assertSame('4006381333931', $fixedData['barcode']);
        self::assertSame('VALID_EAN', $fixedData['barcode_status']);
        self::assertFalse($fixedData['barcode_is_generic']);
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
