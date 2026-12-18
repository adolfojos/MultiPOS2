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

final class UserManagementAndSecurityTest extends TestCase
{
    public function testTenantAndPlatformUserManagementSecurityRevocationAndSafeDeletion(): void
    {
        $pdo = PdoConnectionFactory::createSqlite(':memory:');
        (new SchemaMigrator($pdo))->migrateFromFile(dirname(__DIR__, 3) . '/database/migrations/001_schema.sql');

        $fixedNow = new DateTimeImmutable('2026-10-15 11:00:00');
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
        $rootId = '00000000-0000-4000-8000-000000000001';
        (new PdoUserRepository($pdo))->save(new User(
            id: Uuid::fromString($rootId),
            tenantId: null,
            fullName: 'Root Platform',
            email: Email::fromString('root@multipos.ve'),
            passwordHash: $hasher->hash('Root1234!'),
            role: UserRole::SUPER_ADMIN,
            active: true,
            createdAt: $fixedNow,
        ));

        $kernel = new ApplicationKernel($pdo, 'users-security-secret', $clock, $bcvProvider);

        // 1. Login SuperAdmin y verificar registro de last_login_at
        $superLogin = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'root@multipos.ve',
            'password' => 'Root1234!',
        ]));
        self::assertSame(200, $superLogin->statusCode);
        $superData = $superLogin->decodedJson()['data'];
        self::assertIsArray($superData);
        self::assertIsArray($superData['user'] ?? null);
        self::assertNotNull($superData['user']['last_login_at']);
        $superHeaders = ['authorization' => 'Bearer ' . $this->nestedString($superLogin->decodedJson(), 'data', 'token')];
        $kernel->handle(new Request('POST', '/api/v1/exchange-rate/sync-bcv', headers: $superHeaders));

        // 2. Crear Tenant A y Tenant B
        $tenantAResp = $kernel->handle(new Request('POST', '/api/v1/tenants', headers: $superHeaders, body: [
            'business_name' => 'Comercio A',
            'legal_name' => 'Comercio A C.A.',
            'rif' => 'J-30555111-1',
            'fiscal_address' => 'Caracas',
            'phone' => '04141111111',
            'license_plan_code' => 'PRO',
            'license_expires_at' => '2027-10-15T23:59:59+00:00',
            'admin_full_name' => 'Admin A',
            'admin_email' => 'admin.a@test.ve',
            'admin_password' => 'AdminA123!',
        ]));
        self::assertSame(201, $tenantAResp->statusCode);
        $tenantAData = $tenantAResp->decodedJson()['data'];
        self::assertIsArray($tenantAData);
        self::assertIsArray($tenantAData['tenant'] ?? null);
        self::assertIsArray($tenantAData['admin_user'] ?? null);
        $tenantAId = $tenantAData['tenant']['id'] ?? null;
        $adminAId = $tenantAData['admin_user']['id'] ?? null;
        self::assertIsString($tenantAId);
        self::assertIsString($adminAId);

        $tenantBResp = $kernel->handle(new Request('POST', '/api/v1/tenants', headers: $superHeaders, body: [
            'business_name' => 'Comercio B',
            'legal_name' => 'Comercio B C.A.',
            'rif' => 'J-30555222-2',
            'fiscal_address' => 'Maracay',
            'phone' => '04142222222',
            'license_plan_code' => 'PRO',
            'license_expires_at' => '2027-10-15T23:59:59+00:00',
            'admin_full_name' => 'Admin B',
            'admin_email' => 'admin.b@test.ve',
            'admin_password' => 'AdminB123!',
        ]));
        self::assertSame(201, $tenantBResp->statusCode);
        $tenantBData = $tenantBResp->decodedJson()['data'];
        self::assertIsArray($tenantBData);
        self::assertIsArray($tenantBData['admin_user'] ?? null);
        $adminBId = $tenantBData['admin_user']['id'] ?? null;
        self::assertIsString($adminBId);

        $adminAHeaders = ['authorization' => 'Bearer ' . $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
                'email' => 'admin.a@test.ve',
                'password' => 'AdminA123!',
            ]))->decodedJson(),
            'data',
            'token',
        )];

        // 3. Validaciones: contrasena debil rechazada (422) y escalada a SUPER_ADMIN bloqueada (403)
        $weakPwd = $kernel->handle(new Request('POST', '/api/v1/tenant/users', headers: $adminAHeaders, body: [
            'full_name' => 'Vendedor Debil',
            'email' => 'debil@test.ve',
            'password' => '12345',
            'role' => 'SELLER',
        ]));
        self::assertSame(422, $weakPwd->statusCode);

        $escalate = $kernel->handle(new Request('POST', '/api/v1/tenant/users', headers: $adminAHeaders, body: [
            'full_name' => 'Intento Super',
            'email' => 'fake.super@test.ve',
            'password' => 'StrongPass1!',
            'role' => 'SUPER_ADMIN',
        ]));
        self::assertSame(403, $escalate->statusCode);

        // 4. TenantAdmin A crea dos vendedores (uno sin historial y otro que realizara una venta)
        $seller1Resp = $kernel->handle(new Request('POST', '/api/v1/tenant/users', headers: $adminAHeaders, body: [
            'full_name' => 'Carlos Cajero',
            'email' => 'carlos@test.ve',
            'password' => 'Carlos123!',
            'role' => 'SELLER',
        ]));
        self::assertSame(201, $seller1Resp->statusCode);
        $seller1Id = $this->nestedString($seller1Resp->decodedJson(), 'data', 'id');

        $seller2Resp = $kernel->handle(new Request('POST', '/api/v1/tenant/users', headers: $adminAHeaders, body: [
            'full_name' => 'Lucia Caja',
            'email' => 'lucia@test.ve',
            'password' => 'Lucia123!',
            'role' => 'SELLER',
        ]));
        self::assertSame(201, $seller2Resp->statusCode);
        $seller2Id = $this->nestedString($seller2Resp->decodedJson(), 'data', 'id');

        // Correo duplicado rechazado (422)
        $dupEmail = $kernel->handle(new Request('POST', '/api/v1/tenant/users', headers: $adminAHeaders, body: [
            'full_name' => 'Otro Carlos',
            'email' => 'carlos@test.ve',
            'password' => 'Carlos999!',
            'role' => 'SELLER',
        ]));
        self::assertSame(422, $dupEmail->statusCode);

        // 5. Seller inicia sesion y verifica que no puede gestionar usuarios (403)
        $seller1Login = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'carlos@test.ve',
            'password' => 'Carlos123!',
        ]));
        self::assertSame(200, $seller1Login->statusCode);
        $seller1Headers = ['authorization' => 'Bearer ' . $this->nestedString($seller1Login->decodedJson(), 'data', 'token')];

        $sellerListUsers = $kernel->handle(new Request('GET', '/api/v1/tenant/users', headers: $seller1Headers));
        self::assertSame(403, $sellerListUsers->statusCode);

        // 6. Aislamiento multitenant: Admin A no puede editar ni desactivar a Admin B (404)
        $crossTenantEdit = $kernel->handle(new Request('PATCH', '/api/v1/tenant/users/' . $adminBId . '/status', headers: $adminAHeaders, body: [
            'active' => false,
        ]));
        self::assertSame(404, $crossTenantEdit->statusCode);

        // 7. Proteccion de cuenta propia: Admin A no puede desactivarse ni eliminarse a si mismo
        $selfDeactivate = $kernel->handle(new Request('PATCH', '/api/v1/tenant/users/' . $adminAId . '/status', headers: $adminAHeaders, body: [
            'active' => false,
        ]));
        self::assertSame(400, $selfDeactivate->statusCode);
        self::assertStringContainsString('SELF_ACTION_FORBIDDEN', $selfDeactivate->body);

        $selfDelete = $kernel->handle(new Request('DELETE', '/api/v1/tenant/users/' . $adminAId, headers: $adminAHeaders));
        self::assertSame(400, $selfDelete->statusCode);
        self::assertStringContainsString('SELF_ACTION_FORBIDDEN', $selfDelete->body);

        // 8. Revocacion inmediata de sesion JWT al desactivar un usuario
        $posBefore = $kernel->handle(new Request('GET', '/api/v1/sales/pos-catalog', headers: $seller1Headers));
        self::assertSame(200, $posBefore->statusCode);

        $deactSeller1 = $kernel->handle(new Request('PATCH', '/api/v1/tenant/users/' . $seller1Id . '/status', headers: $adminAHeaders, body: [
            'active' => false,
        ]));
        self::assertSame(200, $deactSeller1->statusCode);

        // El JWT ya emitido de seller1 debe ser rechazado inmediatamente con 401
        $posAfter = $kernel->handle(new Request('GET', '/api/v1/sales/pos-catalog', headers: $seller1Headers));
        self::assertSame(401, $posAfter->statusCode);

        // 9. Filtros y edicion de usuario (con cambio opcional de contrasena)
        $filteredInactive = $kernel->handle(new Request('GET', '/api/v1/tenant/users', query: ['status' => 'inactive'], headers: $adminAHeaders));
        self::assertSame(200, $filteredInactive->statusCode);
        self::assertIsArray($filteredInactive->decodedJson()['data']);
        self::assertCount(1, $filteredInactive->decodedJson()['data']);

        $editSeller1 = $kernel->handle(new Request('PUT', '/api/v1/tenant/users/' . $seller1Id, headers: $adminAHeaders, body: [
            'full_name' => 'Carlos Cajero Senior',
            'email' => 'carlos.sr@test.ve',
            'role' => 'SELLER',
            'active' => true,
            'password' => 'NuevaClave99!',
        ]));
        self::assertSame(200, $editSeller1->statusCode);
        self::assertSame('Carlos Cajero Senior', $this->nestedString($editSeller1->decodedJson(), 'data', 'full_name'));

        $loginNewPwd = $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
            'email' => 'carlos.sr@test.ve',
            'password' => 'NuevaClave99!',
        ]));
        self::assertSame(200, $loginNewPwd->statusCode);

        // 10. Baja segura:
        // - seller1 no tiene operaciones -> eliminacion fisica (DELETED)
        $delPhysical = $kernel->handle(new Request('DELETE', '/api/v1/tenant/users/' . $seller1Id, headers: $adminAHeaders));
        self::assertSame(200, $delPhysical->statusCode);
        self::assertSame('DELETED', $this->nestedString($delPhysical->decodedJson(), 'data', 'mode'));

        // - seller2 registra una venta -> al eliminar hace baja logica (DEACTIVATED) para preservar trazabilidad
        $prodResp = $kernel->handle(new Request('POST', '/api/v1/inventory/custom', headers: $adminAHeaders, body: [
            'local_sku' => 'AGUA-1L',
            'custom_name' => 'Agua Mineral 1L',
            'cost_usd' => '0.50',
            'sale_price_usd' => '1.00',
            'stock_quantity' => 10,
            'min_stock_quantity' => 2,
        ]));
        $prodId = $this->nestedString($prodResp->decodedJson(), 'data', 'id');

        $seller2Headers = ['authorization' => 'Bearer ' . $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
                'email' => 'lucia@test.ve',
                'password' => 'Lucia123!',
            ]))->decodedJson(),
            'data',
            'token',
        )];
        $saleBySeller2 = $kernel->handle(new Request('POST', '/api/v1/sales', headers: $seller2Headers, body: [
            'items' => [['tenant_product_id' => $prodId, 'quantity' => 1]],
            'payments' => [['method' => 'CASH_USD', 'currency' => 'USD', 'amount' => '1.00']],
        ]));
        self::assertSame(201, $saleBySeller2->statusCode);

        $delLogical = $kernel->handle(new Request('DELETE', '/api/v1/tenant/users/' . $seller2Id, headers: $adminAHeaders));
        self::assertSame(200, $delLogical->statusCode);
        self::assertSame('DEACTIVATED', $this->nestedString($delLogical->decodedJson(), 'data', 'mode'));

        // 11. Gestion global SuperAdmin: listar con filtro por alcance y proteccion del ultimo SuperAdmin
        $platformList = $kernel->handle(new Request('GET', '/api/v1/platform/users', query: ['tenant_id' => $tenantAId], headers: $superHeaders));
        self::assertSame(200, $platformList->statusCode);
        $platRows = $platformList->decodedJson()['data'];
        self::assertIsArray($platRows);
        self::assertCount(2, $platRows); // Admin A + Lucia (inactiva)

        // SuperAdmin intenta desactivar al unico Admin activo de Tenant A -> LAST_TENANT_ADMIN_REQUIRED
        $deactLastTenantAdmin = $kernel->handle(new Request('PATCH', '/api/v1/platform/users/' . $adminAId . '/status', headers: $superHeaders, body: [
            'active' => false,
        ]));
        self::assertSame(400, $deactLastTenantAdmin->statusCode);
        self::assertStringContainsString('LAST_TENANT_ADMIN_REQUIRED', $deactLastTenantAdmin->body);

        // SuperAdmin crea un segundo SuperAdmin
        $secondSuper = $kernel->handle(new Request('POST', '/api/v1/platform/users', headers: $superHeaders, body: [
            'full_name' => 'Soporte Plataforma',
            'email' => 'soporte@multipos.ve',
            'password' => 'Soporte123!',
            'role' => 'SUPER_ADMIN',
        ]));
        self::assertSame(201, $secondSuper->statusCode);

        $onlyPlatform = $kernel->handle(new Request('GET', '/api/v1/platform/users', query: ['tenant_id' => 'platform'], headers: $superHeaders));
        self::assertSame(200, $onlyPlatform->statusCode);
        self::assertIsArray($onlyPlatform->decodedJson()['data']);
        self::assertCount(2, $onlyPlatform->decodedJson()['data']);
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
