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

final class SuperAdminPlatformTest extends TestCase
{
    public function testSuperAdminPlatformLifecycleAndStrictRbacEnforcement(): void
    {
        $pdo = PdoConnectionFactory::createSqlite(':memory:');
        (new SchemaMigrator($pdo))->migrateFromFile(dirname(__DIR__, 3) . '/database/migrations/001_schema.sql');

        $fixedNow = new DateTimeImmutable('2026-08-01 09:00:00');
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
            fullName: 'SuperAdmin Plataforma',
            email: Email::fromString('super@multipos.ve'),
            passwordHash: $hasher->hash('SuperPass123!'),
            role: UserRole::SUPER_ADMIN,
            active: true,
            createdAt: $fixedNow,
        ));

        $kernel = new ApplicationKernel($pdo, 'superadmin-test-secret', $clock, $bcvProvider);

        // 1. Login SuperAdmin
        $superLogin = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'super@multipos.ve',
            'password' => 'SuperPass123!',
        ]));
        self::assertSame(200, $superLogin->statusCode);
        $superHeaders = ['authorization' => 'Bearer ' . $this->nestedString($superLogin->decodedJson(), 'data', 'token')];

        // 2. Registro manual global de tasa BCV de respaldo
        $manualGlobal = $kernel->handle(new Request('POST', '/api/v1/exchange-rate/global-manual', headers: $superHeaders, body: [
            'rate' => '937.3539',
            'notes' => 'Tasa oficial BCV verificada',
        ]));
        self::assertSame(201, $manualGlobal->statusCode);
        self::assertSame('937.3539', $this->nestedString($manualGlobal->decodedJson(), 'data', 'rate'));

        // 3. Crear comercio + Admin
        $regTenant = $kernel->handle(new Request('POST', '/api/v1/tenants', headers: $superHeaders, body: [
            'business_name' => 'Ad Service Center',
            'legal_name' => 'Ad Service Center C.A.',
            'rif' => 'J-50111222-9',
            'fiscal_address' => 'Valencia, Carabobo',
            'phone' => '04141112299',
            'license_plan_code' => 'PRO_ANNUAL',
            'license_expires_at' => '2027-08-01T23:59:59+00:00',
            'admin_full_name' => 'Adolfo Admin',
            'admin_email' => 'admin@adservice.ve',
            'admin_password' => 'AdminPass123!',
        ]));
        self::assertSame(201, $regTenant->statusCode);
        $regData = $regTenant->decodedJson()['data'];
        self::assertIsArray($regData);
        self::assertIsArray($regData['tenant'] ?? null);
        $tenantIdRaw = $regData['tenant']['id'] ?? null;
        self::assertIsString($tenantIdRaw);
        $tenantId = $tenantIdRaw;

        // 4. Detalle de comercio con lista de usuarios y edicion por SuperAdmin
        $showTenant = $kernel->handle(new Request('GET', '/api/v1/tenants/' . $tenantId, headers: $superHeaders));
        self::assertSame(200, $showTenant->statusCode);
        $showData = $showTenant->decodedJson()['data'];
        self::assertIsArray($showData);
        self::assertIsArray($showData['users'] ?? null);
        self::assertCount(1, $showData['users']);

        $editTenant = $kernel->handle(new Request('PUT', '/api/v1/tenants/' . $tenantId, headers: $superHeaders, body: [
            'business_name' => 'Ad Service Center HQ',
            'legal_name' => 'Ad Service Center C.A.',
            'rif' => 'J-50111222-9',
            'fiscal_address' => 'Av. Bolivar Norte, Valencia',
            'phone' => '04141112299',
        ]));
        self::assertSame(200, $editTenant->statusCode);
        self::assertSame('Ad Service Center HQ', $this->nestedString($editTenant->decodedJson(), 'data', 'business_name'));

        // 5. Cambio de estado: TRIAL (operativo) -> SUSPENDED (bloqueado) -> ACTIVE
        $toTrial = $kernel->handle(new Request('PATCH', '/api/v1/tenants/' . $tenantId . '/status', headers: $superHeaders, body: [
            'status' => 'TRIAL',
            'reason' => 'Periodo de prueba extendido',
        ]));
        self::assertSame(200, $toTrial->statusCode);
        self::assertSame('TRIAL', $this->nestedString($toTrial->decodedJson(), 'data', 'status'));

        // Login TenantAdmin mientras esta en TRIAL (permitido)
        $adminLogin = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'admin@adservice.ve',
            'password' => 'AdminPass123!',
        ]));
        self::assertSame(200, $adminLogin->statusCode);
        $adminHeaders = ['authorization' => 'Bearer ' . $this->nestedString($adminLogin->decodedJson(), 'data', 'token')];

        // Crear vendedor para probar RBAC de SELLER
        $kernel->handle(new Request('POST', '/api/v1/tenant/users', headers: $adminHeaders, body: [
            'full_name' => 'Cajero 1',
            'email' => 'caja@adservice.ve',
            'password' => 'CajaPass123!',
            'role' => 'SELLER',
        ]));
        $sellerLogin = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'caja@adservice.ve',
            'password' => 'CajaPass123!',
        ]));
        $sellerHeaders = ['authorization' => 'Bearer ' . $this->nestedString($sellerLogin->decodedJson(), 'data', 'token')];

        // Suspender comercio bloquea su operacion
        $toSuspended = $kernel->handle(new Request('PATCH', '/api/v1/tenants/' . $tenantId . '/status', headers: $superHeaders, body: [
            'status' => 'SUSPENDED',
            'reason' => 'Falta de pago',
        ]));
        self::assertSame(200, $toSuspended->statusCode);
        $blockedWhileSuspended = $kernel->handle(new Request('GET', '/api/v1/inventory', headers: $adminHeaders));
        self::assertSame(422, $blockedWhileSuspended->statusCode);

        // Reactivar comercio
        $kernel->handle(new Request('PATCH', '/api/v1/tenants/' . $tenantId . '/status', headers: $superHeaders, body: ['status' => 'ACTIVE']));

        // 6. Catalogo Maestro: crear, editar metadatos globales y curar
        $mpCreate = $kernel->handle(new Request('POST', '/api/v1/master-catalog', headers: $superHeaders, body: [
            'barcode' => '7591016001011',
            'name' => 'Harina PAN',
            'brand' => 'Polar',
            'unit_of_measure' => 'KG',
            'base_category' => 'Viveres',
        ]));
        self::assertSame(201, $mpCreate->statusCode);
        $mpId = $this->nestedString($mpCreate->decodedJson(), 'data', 'id');

        $mpUpdate = $kernel->handle(new Request('PUT', '/api/v1/master-catalog/' . $mpId, headers: $superHeaders, body: [
            'name' => 'Harina de Maiz Precocida 1Kg',
            'brand' => 'P.A.N.',
            'unit_of_measure' => 'KG',
            'base_category' => 'Viveres Basicos',
        ]));
        self::assertSame(200, $mpUpdate->statusCode);
        self::assertSame('Harina de Maiz Precocida 1Kg', $this->nestedString($mpUpdate->decodedJson(), 'data', 'name'));

        // 7. Overview global y Auditoria global de plataforma
        $overview = $kernel->handle(new Request('GET', '/api/v1/platform/overview', headers: $superHeaders));
        self::assertSame(200, $overview->statusCode);
        $ovData = $overview->decodedJson()['data'];
        self::assertIsArray($ovData);
        self::assertIsArray($ovData['tenants'] ?? null);
        self::assertSame(1, $ovData['tenants']['total']);
        self::assertSame(1, $ovData['tenants']['active']);

        $audit = $kernel->handle(new Request('GET', '/api/v1/platform/audit-logs', headers: $superHeaders));
        self::assertSame(200, $audit->statusCode);
        $auditList = $audit->decodedJson()['data'];
        self::assertIsArray($auditList);
        self::assertGreaterThanOrEqual(4, count($auditList));

        // 8. Seguridad RBAC estricta: TENANT_ADMIN y SELLER bloqueados con 403 en TODAS las rutas globales
        $protectedRoutes = [
            ['GET', '/api/v1/platform/overview'],
            ['GET', '/api/v1/platform/audit-logs'],
            ['GET', '/api/v1/tenants'],
            ['GET', '/api/v1/tenants/' . $tenantId],
            ['PUT', '/api/v1/tenants/' . $tenantId],
            ['PATCH', '/api/v1/tenants/' . $tenantId . '/status'],
            ['PUT', '/api/v1/tenants/' . $tenantId . '/license'],
            ['PUT', '/api/v1/master-catalog/' . $mpId],
            ['PATCH', '/api/v1/master-catalog/' . $mpId . '/curate'],
            ['POST', '/api/v1/exchange-rate/global-manual'],
        ];

        foreach ($protectedRoutes as [$method, $path]) {
            $adminAttempt = $kernel->handle(new Request($method, $path, headers: $adminHeaders, body: []));
            self::assertSame(403, $adminAttempt->statusCode, sprintf('TENANT_ADMIN debe ser bloqueado en %s %s', $method, $path));

            $sellerAttempt = $kernel->handle(new Request($method, $path, headers: $sellerHeaders, body: []));
            self::assertSame(403, $sellerAttempt->statusCode, sprintf('SELLER debe ser bloqueado en %s %s', $method, $path));
        }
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
