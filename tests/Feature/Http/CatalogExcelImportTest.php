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
use MultiPOS\Infrastructure\ImportExport\NativeSpreadsheetWriter;
use MultiPOS\Infrastructure\Persistence\Pdo\PdoConnectionFactory;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoUserRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\SchemaMigrator;
use MultiPOS\Infrastructure\Security\Argon2PasswordHasher;
use MultiPOS\Interfaces\Http\ApplicationKernel;
use MultiPOS\Interfaces\Http\Request;
use PHPUnit\Framework\TestCase;

final class CatalogExcelImportTest extends TestCase
{
    public function testTenantAndMasterExcelCsvImportPreviewCommitAuditAndErrorReport(): void
    {
        $pdo = PdoConnectionFactory::createSqlite(':memory:');
        (new SchemaMigrator($pdo))->migrateFromFile(dirname(__DIR__, 3) . '/database/migrations/001_schema.sql');

        $fixedNow = new DateTimeImmutable('2026-12-15 10:00:00');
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
            fullName: 'Root Platform',
            email: Email::fromString('root@multipos.ve'),
            passwordHash: $hasher->hash('Root1234!'),
            role: UserRole::SUPER_ADMIN,
            active: true,
            createdAt: $fixedNow,
        ));

        $kernel = new ApplicationKernel($pdo, 'excel-import-test-secret', $clock, $bcvProvider);

        $superHeaders = ['authorization' => 'Bearer ' . $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
                'email' => 'root@multipos.ve',
                'password' => 'Root1234!',
            ]))->decodedJson(),
            'data',
            'token',
        )];
        $kernel->handle(new Request('POST', '/api/v1/exchange-rate/sync-bcv', headers: $superHeaders));

        // Crear comercio 1 y comercio 2 para validar aislamiento multitenant y RBAC
        $kernel->handle(new Request('POST', '/api/v1/tenants', headers: $superHeaders, body: [
            'business_name' => 'Mercado Central',
            'legal_name' => 'Mercado Central C.A.',
            'rif' => 'J-30112233-4',
            'fiscal_address' => 'Caracas',
            'phone' => '04141122334',
            'license_plan_code' => 'PRO',
            'license_expires_at' => '2027-12-15T23:59:59+00:00',
            'admin_full_name' => 'Admin Central',
            'admin_email' => 'admin@central.ve',
            'admin_password' => 'Admin1234!',
        ]));

        $kernel->handle(new Request('POST', '/api/v1/tenants', headers: $superHeaders, body: [
            'business_name' => 'Tienda Norte',
            'legal_name' => 'Tienda Norte C.A.',
            'rif' => 'J-30998877-5',
            'fiscal_address' => 'Valencia',
            'phone' => '04129988775',
            'license_plan_code' => 'PRO',
            'license_expires_at' => '2027-12-15T23:59:59+00:00',
            'admin_full_name' => 'Admin Norte',
            'admin_email' => 'admin@norte.ve',
            'admin_password' => 'Admin1234!',
        ]));

        $tenant1Headers = ['authorization' => 'Bearer ' . $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
                'email' => 'admin@central.ve',
                'password' => 'Admin1234!',
            ]))->decodedJson(),
            'data',
            'token',
        )];

        $tenant2Headers = ['authorization' => 'Bearer ' . $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
                'email' => 'admin@norte.ve',
                'password' => 'Admin1234!',
            ]))->decodedJson(),
            'data',
            'token',
        )];

        // Crear vendedor en comercio 1 para verificar RBAC (403)
        $sellerCreate = $kernel->handle(new Request('POST', '/api/v1/tenant/users', headers: $tenant1Headers, body: [
            'full_name' => 'Cajero Uno',
            'email' => 'cajero@central.ve',
            'password' => 'Cajero123!',
            'role' => 'SELLER',
        ]));
        self::assertSame(201, $sellerCreate->statusCode);
        $sellerHeaders = ['authorization' => 'Bearer ' . $this->nestedString(
            $kernel->handle(new Request('POST', '/api/v1/auth/login', body: [
                'email' => 'cajero@central.ve',
                'password' => 'Cajero123!',
            ]))->decodedJson(),
            'data',
            'token',
        )];

        // 1. Verificar RBAC: vendedor no puede importar inventario; admin de tienda no puede importar catalogo maestro
        self::assertSame(403, $kernel->handle(new Request('GET', '/api/v1/inventory/import/template', headers: $sellerHeaders))->statusCode);
        self::assertSame(403, $kernel->handle(new Request('GET', '/api/v1/master-catalog/import/template', headers: $tenant1Headers))->statusCode);

        // 2. Descargar plantillas oficiales .xlsx y .csv (autenticadas y directas) y validar formato binario / roundtrip
        $pubMasterXlsx = $kernel->handle(new Request('GET', '/api/v1/public/import-templates/master', query: ['format' => 'xlsx']));
        self::assertSame(200, $pubMasterXlsx->statusCode);
        self::assertStringStartsWith('PK', $pubMasterXlsx->body);

        $pubInvalid = $kernel->handle(new Request('GET', '/api/v1/public/import-templates/other', query: ['format' => 'xlsx']));
        self::assertSame(422, $pubInvalid->statusCode);

        $tplTenantXlsx = $kernel->handle(new Request('GET', '/api/v1/inventory/import/template', query: ['format' => 'xlsx'], headers: $tenant1Headers));
        self::assertSame(200, $tplTenantXlsx->statusCode);
        self::assertStringStartsWith('PK', $tplTenantXlsx->body);

        $tplTenantCsv = $kernel->handle(new Request('GET', '/api/v1/inventory/import/template', query: ['format' => 'csv'], headers: $tenant1Headers));
        self::assertSame(200, $tplTenantCsv->statusCode);
        self::assertStringContainsString('EJEMPLO-QUESO-1K', $tplTenantCsv->body);

        // Roundtrip: subir la plantilla .xlsx recien descargada al endpoint /preview
        $tplPreview = $kernel->handle(new Request('POST', '/api/v1/inventory/import/preview', headers: $tenant1Headers, body: [
            'filename' => 'plantilla_catalogo_comercio.xlsx',
            'content_base64' => base64_encode($tplTenantXlsx->body),
        ]));
        self::assertSame(200, $tplPreview->statusCode);
        $tplPreviewData = $tplPreview->decodedJson()['data'];
        self::assertIsArray($tplPreviewData);
        self::assertSame(1, $tplPreviewData['total_rows']);
        self::assertSame(1, $tplPreviewData['valid_count']);
        self::assertSame(0, $tplPreviewData['error_count']);

        // 3. Crear 2 productos existentes en Comercio 1 para probar duplicados (actualizar y sumar stock)
        $prodA = $kernel->handle(new Request('POST', '/api/v1/inventory/custom', headers: $tenant1Headers, body: [
            'local_sku' => 'CAFE-500G',
            'custom_name' => 'Cafe Molido 500g',
            'cost_usd' => '3.00',
            'sale_price_usd' => '4.00',
            'stock_quantity' => 5,
            'min_stock_quantity' => 2,
        ]));
        self::assertSame(201, $prodA->statusCode);

        $prodB = $kernel->handle(new Request('POST', '/api/v1/inventory/custom', headers: $tenant1Headers, body: [
            'local_sku' => 'ARROZ-1KG',
            'custom_name' => 'Arroz Blanco 1Kg',
            'cost_usd' => '1.10',
            'sale_price_usd' => '1.60',
            'stock_quantity' => 10,
            'min_stock_quantity' => 3,
        ]));
        self::assertSame(201, $prodB->statusCode);
        $prodBId = $this->nestedString($prodB->decodedJson(), 'data', 'id');

        // 4. Construir archivo .xlsx real con 4 filas: valida, duplicado update, duplicado add_stock, error
        $writer = new NativeSpreadsheetWriter();
        $tenantXlsxBinary = $writer->writeXlsx(
            'Importacion',
            ['SKU', 'EAN/UPC', 'Nombre', 'Descripción', 'Marca', 'Categoría', 'Unidad', 'Costo USD', 'Precio USD', 'Stock inicial', 'Stock mínimo'],
            [
                ['LECHE-1L', '7591016002223', 'Leche Completa 1L', 'Leche entera UHT larga duracion', 'Los Andes', 'Lácteos', 'L', '1,25', '1,80', '24', '6'],
                ['CAFE-500G', '', 'Cafe Molido Gourmet 500g', 'Tueste oscuro molido fino', 'Fama', 'Despensa', 'g', '3,50', '5,00', '8', '3'],
                ['ARROZ-1KG', '', 'Arroz Blanco 1Kg', 'Grano largo tipo I', 'Mary', 'Víveres', 'kg', '1.15', '1.70', '12', '4'],
                ['BAD-ROW', '0000000000000', '', 'Fila invalida', 'X', 'General', 'tonelada', '-2', '-5', '-1', '0'],
            ],
        );

        $previewResp = $kernel->handle(new Request('POST', '/api/v1/inventory/import/preview', headers: $tenant1Headers, body: [
            'filename' => 'lote_productos.xlsx',
            'content_base64' => base64_encode($tenantXlsxBinary),
        ]));
        self::assertSame(200, $previewResp->statusCode);
        $previewData = $previewResp->decodedJson()['data'];
        self::assertIsArray($previewData);
        self::assertSame(4, $previewData['total_rows']);
        self::assertSame(1, $previewData['valid_count']);
        self::assertSame(2, $previewData['duplicate_count']);
        self::assertSame(1, $previewData['error_count']);

        $previewRows = $this->requireArray($previewData['rows'] ?? null);
        $row0 = $this->requireArray($previewRows[0] ?? null);
        $row0Norm = $this->requireArray($row0['normalized'] ?? null);
        $row1 = $this->requireArray($previewRows[1] ?? null);
        $row2 = $this->requireArray($previewRows[2] ?? null);
        $row3 = $this->requireArray($previewRows[3] ?? null);
        self::assertSame('VALID', $row0['status']);
        self::assertSame('1.80', $row0Norm['sale_price_usd']);
        self::assertSame('180.00', $row0Norm['sale_price_ves']);
        self::assertSame('DUPLICATE', $row1['status']);
        self::assertSame('DUPLICATE', $row2['status']);
        self::assertSame('ERROR', $row3['status']);
        self::assertSame(5, $row3['row_number']);
        self::assertNotEmpty($row3['errors']);

        // Validar aislamiento multitenant: Comercio 2 ve las 3 primeras filas como VALID (no colisiona con Comercio 1)
        $tenant2Preview = $kernel->handle(new Request('POST', '/api/v1/inventory/import/preview', headers: $tenant2Headers, body: [
            'filename' => 'lote_productos.xlsx',
            'content_base64' => base64_encode($tenantXlsxBinary),
        ]));
        self::assertSame(200, $tenant2Preview->statusCode);
        $tenant2Data = $this->requireArray($tenant2Preview->decodedJson()['data'] ?? null);
        self::assertSame(3, $tenant2Data['valid_count']);
        self::assertSame(0, $tenant2Data['duplicate_count']);

        // 5. Confirmar importacion en Comercio 1: fila 2 create, fila 3 update, fila 4 add_stock, fila 5 error
        $commitPayloadRows = [];
        foreach ($previewRows as $idx => $row) {
            self::assertIsArray($row);
            $action = match ($idx) {
                0 => 'create',
                1 => 'update',
                2 => 'add_stock',
                default => 'error',
            };
            $normalized = is_array($row['normalized'] ?? null) ? $row['normalized'] : [];
            $commitPayloadRows[] = array_merge($normalized, [
                'row_number' => $row['row_number'],
                'action' => $action,
                'errors' => $row['errors'],
            ]);
        }

        $commitResp = $kernel->handle(new Request('POST', '/api/v1/inventory/import/commit', headers: $tenant1Headers, body: [
            'filename' => 'lote_productos.xlsx',
            'rows' => $commitPayloadRows,
        ]));
        self::assertSame(200, $commitResp->statusCode);
        $commitData = $this->requireArray($commitResp->decodedJson()['data'] ?? null);
        self::assertSame(1, $commitData['created_count']);
        self::assertSame(1, $commitData['updated_count']);
        self::assertSame(1, $commitData['stock_added_count']);
        self::assertSame(0, $commitData['skipped_count']);
        self::assertSame(1, $commitData['error_count']);
        $commitIssues = $this->requireArray($commitData['issues'] ?? null);
        self::assertCount(1, $commitIssues);

        // Verificar stock sumado en ARROZ-1KG (10 + 12 = 22) y movimiento PURCHASE en Kardex
        $kardexResp = $kernel->handle(new Request('GET', '/api/v1/inventory/' . $prodBId . '/movements', query: ['type' => 'PURCHASE'], headers: $tenant1Headers));
        self::assertSame(200, $kardexResp->statusCode);
        $kardexData = $this->requireArray($kardexResp->decodedJson()['data'] ?? null);
        $kardexProduct = $this->requireArray($kardexData['product'] ?? null);
        $kardexMovs = $this->requireArray($kardexData['movements'] ?? null);
        self::assertCount(1, $kardexMovs);
        $kardexMov0 = $this->requireArray($kardexMovs[0] ?? null);
        self::assertSame(22, $kardexProduct['stock_quantity']);
        self::assertSame('PURCHASE', $kardexMov0['movement_type']);
        self::assertSame(10, $kardexMov0['previous_stock']);
        self::assertSame(12, $kardexMov0['quantity_delta']);
        self::assertSame(22, $kardexMov0['resulting_stock']);

        // Verificar registro de auditoria del comercio
        $auditResp = $kernel->handle(new Request('GET', '/api/v1/analytics/audit-logs', headers: $tenant1Headers));
        self::assertSame(200, $auditResp->statusCode);
        self::assertStringContainsString('INVENTORY_BULK_IMPORTED', $auditResp->body);

        // Verificar que CSV con punto y coma y coma decimal funciona igualmente
        $csvContent = "SKU;EAN/UPC;Nombre;Descripción;Marca;Categoría;Unidad;Costo USD;Precio USD;Stock inicial;Stock mínimo\r\n"
            . "PASTA-500G;;Pasta Corta 500g;Semola de trigo durum;Ronco;Víveres;paq;0,95;1,40;30;5\r\n";
        $csvPreview = $kernel->handle(new Request('POST', '/api/v1/inventory/import/preview', headers: $tenant1Headers, body: [
            'filename' => 'pasta.csv',
            'content_base64' => base64_encode($csvContent),
        ]));
        self::assertSame(200, $csvPreview->statusCode);
        $csvData = $this->requireArray($csvPreview->decodedJson()['data'] ?? null);
        $csvRows = $this->requireArray($csvData['rows'] ?? null);
        $csvRow0 = $this->requireArray($csvRows[0] ?? null);
        $csvRow0Norm = $this->requireArray($csvRow0['normalized'] ?? null);
        self::assertSame(1, $csvData['valid_count']);
        self::assertSame('1.40', $csvRow0Norm['sale_price_usd']);

        // 6. Importacion del Catalogo Maestro Global (SuperAdmin)
        $tplMasterXlsx = $kernel->handle(new Request('GET', '/api/v1/master-catalog/import/template', query: ['format' => 'xlsx'], headers: $superHeaders));
        self::assertSame(200, $tplMasterXlsx->statusCode);
        self::assertStringStartsWith('PK', $tplMasterXlsx->body);

        // Crear un producto maestro previo para probar duplicado
        $kernel->handle(new Request('POST', '/api/v1/master-catalog', headers: $superHeaders, body: [
            'barcode' => '7591016001011',
            'name' => 'Harina PAN Original',
            'brand' => 'P.A.N.',
            'unit_of_measure' => 'KG',
            'base_category' => 'Viveres',
        ]));

        $masterXlsx = $writer->writeXlsx(
            'Maestro',
            ['EAN/UPC', 'Nombre', 'Descripción', 'Marca', 'Categoría', 'Unidad', 'Estado'],
            [
                ['7591016005552', 'Azucar Refinada 1Kg', 'Azucar blanca refinada', 'Montalban', 'Víveres', 'kg', 'Verificado'],
                ['Sin EAN', 'Queso Artesanal de Mano', 'Elaboracion diaria tradicional', 'Finca Sol', 'Lácteos', 'und', 'Pendiente'],
                ['7591016001011', 'Harina PAN Precocida 1Kg', 'Empaque actualizado', 'P.A.N.', 'Víveres', 'kg', 'Verificado'],
                ['0000000000000', 'Producto Generico Invalido', 'No debe pasar', 'X', 'Otros', 'und', 'Verificado'],
            ],
        );

        $masterPreviewResp = $kernel->handle(new Request('POST', '/api/v1/master-catalog/import/preview', headers: $superHeaders, body: [
            'filename' => 'maestro.xlsx',
            'content_base64' => base64_encode($masterXlsx),
        ]));
        self::assertSame(200, $masterPreviewResp->statusCode);
        $mpData = $this->requireArray($masterPreviewResp->decodedJson()['data'] ?? null);
        $mpRows = $this->requireArray($mpData['rows'] ?? null);
        $mpRow1 = $this->requireArray($mpRows[1] ?? null);
        $mpRow1Norm = $this->requireArray($mpRow1['normalized'] ?? null);
        self::assertSame(4, $mpData['total_rows']);
        self::assertSame(2, $mpData['valid_count']);
        self::assertSame(1, $mpData['duplicate_count']);
        self::assertSame(1, $mpData['error_count']);
        self::assertTrue($mpRow1Norm['internal_without_ean']);

        $masterCommitRows = [];
        foreach ($mpRows as $idx => $row) {
            self::assertIsArray($row);
            $action = match ($idx) {
                0, 1 => 'create',
                2 => 'update',
                default => 'error',
            };
            $normalized = is_array($row['normalized'] ?? null) ? $row['normalized'] : [];
            $masterCommitRows[] = array_merge($normalized, [
                'row_number' => $row['row_number'],
                'action' => $action,
                'errors' => $row['errors'],
            ]);
        }

        $masterCommitResp = $kernel->handle(new Request('POST', '/api/v1/master-catalog/import/commit', headers: $superHeaders, body: [
            'filename' => 'maestro.xlsx',
            'rows' => $masterCommitRows,
        ]));
        self::assertSame(200, $masterCommitResp->statusCode);
        $mcData = $this->requireArray($masterCommitResp->decodedJson()['data'] ?? null);
        self::assertSame(2, $mcData['created_count']);
        self::assertSame(1, $mcData['updated_count']);
        self::assertSame(1, $mcData['error_count']);

        // 7. Descargar reporte de errores en .xlsx y .csv
        $errXlsxResp = $kernel->handle(new Request('POST', '/api/v1/import/error-report', headers: $tenant1Headers, body: [
            'format' => 'xlsx',
            'issues' => $commitIssues,
        ]));
        self::assertSame(200, $errXlsxResp->statusCode);
        self::assertStringStartsWith('PK', $errXlsxResp->body);

        $errCsvResp = $kernel->handle(new Request('POST', '/api/v1/import/error-report', headers: $tenant1Headers, body: [
            'format' => 'csv',
            'issues' => $commitIssues,
        ]));
        self::assertSame(200, $errCsvResp->statusCode);
        self::assertStringContainsString('BAD-ROW', $errCsvResp->body);
    }

    /**
     * @return array<int|string, mixed>
     */
    private function requireArray(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function nestedString(array $decoded, string $first, string $second): string
    {
        self::assertArrayHasKey($first, $decoded);
        self::assertIsArray($decoded[$first]);
        self::assertArrayHasKey($second, $decoded[$first]);
        self::assertIsString($decoded[$first][$second]);

        return $decoded[$first][$second];
    }
}
