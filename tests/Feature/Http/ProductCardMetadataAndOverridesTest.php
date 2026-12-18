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

final class ProductCardMetadataAndOverridesTest extends TestCase
{
    public function testProductCardMetadataInheritanceLocalOverridesAndTenantIsolation(): void
    {
        $pdo = PdoConnectionFactory::createSqlite(':memory:');
        (new SchemaMigrator($pdo))->migrateFromFile(dirname(__DIR__, 3) . '/database/migrations/001_schema.sql');

        $fixedNow = new DateTimeImmutable('2026-10-01 09:00:00');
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
                return ExchangeRate::fromDecimalString('937.3539');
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

        $kernel = new ApplicationKernel($pdo, 'product-card-secret', $clock, $bcvProvider);

        $superLogin = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'root@multipos.ve',
            'password' => 'Root123!',
        ]));
        $superHeaders = ['authorization' => 'Bearer ' . $this->nestedString($superLogin->decodedJson(), 'data', 'token')];
        $kernel->handle(new Request('POST', '/api/v1/exchange-rate/sync-bcv', headers: $superHeaders));

        // 1. SuperAdmin crea producto maestro con descripcion corta e imagen
        $masterResp = $kernel->handle(new Request('POST', '/api/v1/master-catalog', headers: $superHeaders, body: [
            'barcode' => '7591016001011',
            'name' => 'Harina Precocida 1Kg',
            'brand' => 'P.A.N.',
            'unit_of_measure' => 'KG',
            'base_category' => 'Viveres',
            'short_description' => 'Harina de maiz blanco precocida, paquete sellado de 1 kg.',
            'image_url' => 'https://cdn.example.ve/harina-pan.jpg',
        ]));
        self::assertSame(201, $masterResp->statusCode);
        $masterData = $masterResp->decodedJson()['data'];
        self::assertIsArray($masterData);
        self::assertSame('kg', $masterData['unit_label']);
        self::assertSame('Harina de maiz blanco precocida, paquete sellado de 1 kg.', $masterData['short_description']);
        $masterId = $masterData['id'] ?? null;
        self::assertIsString($masterId);

        // 2. Crear Tenant A y Tenant B
        $kernel->handle(new Request('POST', '/api/v1/tenants', headers: $superHeaders, body: [
            'business_name' => 'Tienda Alfa',
            'legal_name' => 'Tienda Alfa C.A.',
            'rif' => 'J-30111222-1',
            'fiscal_address' => 'Caracas',
            'phone' => '04141112222',
            'license_plan_code' => 'PRO',
            'license_expires_at' => '2027-10-01T23:59:59+00:00',
            'admin_full_name' => 'Admin Alfa',
            'admin_email' => 'admin@alfa.ve',
            'admin_password' => 'Admin123!',
        ]));
        $kernel->handle(new Request('POST', '/api/v1/tenants', headers: $superHeaders, body: [
            'business_name' => 'Tienda Beta',
            'legal_name' => 'Tienda Beta C.A.',
            'rif' => 'J-30111223-2',
            'fiscal_address' => 'Valencia',
            'phone' => '04121112222',
            'license_plan_code' => 'PRO',
            'license_expires_at' => '2027-10-01T23:59:59+00:00',
            'admin_full_name' => 'Admin Beta',
            'admin_email' => 'admin@beta.ve',
            'admin_password' => 'Admin123!',
        ]));

        $alfaHeaders = ['authorization' => 'Bearer ' . $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
                'email' => 'admin@alfa.ve',
                'password' => 'Admin123!',
            ]))->decodedJson(),
            'data',
            'token',
        )];

        $betaHeaders = ['authorization' => 'Bearer ' . $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
                'email' => 'admin@beta.ve',
                'password' => 'Admin123!',
            ]))->decodedJson(),
            'data',
            'token',
        )];

        // 3. Tenant A adopta producto maestro con ubicacion local -> hereda imagen y descripcion globales
        $adoptAlfa = $kernel->handle(new Request('POST', '/api/v1/inventory/adopt', headers: $alfaHeaders, body: [
            'master_product_id' => $masterId,
            'local_sku' => 'ALFA-HAR-01',
            'cost_usd' => '1.00',
            'sale_price_usd' => '1.50',
            'stock_quantity' => 20,
            'min_stock_quantity' => 5,
            'storage_location' => 'Almacen principal',
        ]));
        self::assertSame(201, $adoptAlfa->statusCode);
        $alfaAdopted = $adoptAlfa->decodedJson()['data'];
        self::assertIsArray($alfaAdopted);
        self::assertSame('Harina de maiz blanco precocida, paquete sellado de 1 kg.', $alfaAdopted['description']);
        self::assertSame('https://cdn.example.ve/harina-pan.jpg', $alfaAdopted['image_url']);
        self::assertSame('Almacen principal', $alfaAdopted['storage_location']);
        self::assertSame('kg', $alfaAdopted['unit_label']);
        $alfaAdoptedId = $alfaAdopted['id'] ?? null;
        self::assertIsString($alfaAdoptedId);

        // 4. Tenant A aplica override local de descripcion, imagen y ubicacion sin afectar el catalogo global
        $updAlfa = $kernel->handle(new Request('PUT', '/api/v1/inventory/' . $alfaAdoptedId, headers: $alfaHeaders, body: [
            'custom_description' => 'Lote fresco de esta semana, paquete de 1 kg.',
            'custom_image_url' => 'https://alfa.example.ve/harina-local.jpg',
            'storage_location' => 'Pasillo 2',
        ]));
        self::assertSame(200, $updAlfa->statusCode);
        $alfaUpdated = $updAlfa->decodedJson()['data'];
        self::assertIsArray($alfaUpdated);
        self::assertSame('Lote fresco de esta semana, paquete de 1 kg.', $alfaUpdated['description']);
        self::assertSame('https://alfa.example.ve/harina-local.jpg', $alfaUpdated['image_url']);
        self::assertSame('Pasillo 2', $alfaUpdated['storage_location']);

        // 5. Tenant B adopta el mismo producto maestro -> sigue recibiendo la ficha global intacta
        $adoptBeta = $kernel->handle(new Request('POST', '/api/v1/inventory/adopt', headers: $betaHeaders, body: [
            'master_product_id' => $masterId,
            'local_sku' => 'BETA-HAR-01',
            'cost_usd' => '1.10',
            'sale_price_usd' => '1.60',
            'stock_quantity' => 15,
            'min_stock_quantity' => 3,
        ]));
        self::assertSame(201, $adoptBeta->statusCode);
        $betaAdopted = $adoptBeta->decodedJson()['data'];
        self::assertIsArray($betaAdopted);
        self::assertSame('Harina de maiz blanco precocida, paquete sellado de 1 kg.', $betaAdopted['description']);
        self::assertSame('https://cdn.example.ve/harina-pan.jpg', $betaAdopted['image_url']);
        self::assertNull($betaAdopted['storage_location']);

        // 6. Tenant A crea producto exclusivo con imagen, descripcion, categoria y ubicacion + busqueda por descripcion
        $customResp = $kernel->handle(new Request('POST', '/api/v1/inventory/custom', headers: $alfaHeaders, body: [
            'local_sku' => 'QUESO-01',
            'custom_name' => 'Queso Blanco Llanero',
            'unit_of_measure' => 'KG',
            'custom_category' => 'Lacteos',
            'custom_description' => 'Textura firme y sabor tradicional, empacado al vacio.',
            'custom_image_url' => 'https://alfa.example.ve/queso.jpg',
            'storage_location' => 'Nevera 1',
            'cost_usd' => '4.00',
            'sale_price_usd' => '6.00',
            'stock_quantity' => 8,
            'min_stock_quantity' => 3,
        ]));
        self::assertSame(201, $customResp->statusCode);
        $customData = $customResp->decodedJson()['data'];
        self::assertIsArray($customData);
        self::assertSame('Lacteos', $customData['category']);
        self::assertSame('kg', $customData['unit_label']);
        self::assertSame('Nevera 1', $customData['storage_location']);
        self::assertSame('https://alfa.example.ve/queso.jpg', $customData['image_url']);
        self::assertSame('Textura firme y sabor tradicional, empacado al vacio.', $customData['description']);

        $searchPos = $kernel->handle(new Request('GET', '/api/v1/sales/pos-catalog', query: ['q' => 'vacio'], headers: $alfaHeaders));
        self::assertSame(200, $searchPos->statusCode);
        $posList = $searchPos->decodedJson()['data'];
        self::assertIsArray($posList);
        self::assertCount(1, $posList);
        self::assertIsArray($posList[0] ?? null);
        self::assertSame('QUESO-01', $posList[0]['local_sku']);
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
