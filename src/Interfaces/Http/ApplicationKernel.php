<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http;

use MultiPOS\Application\Alerts\UseCase\GetPlatformAlertsUseCase;
use MultiPOS\Application\Alerts\UseCase\GetTenantAlertsUseCase;
use MultiPOS\Application\Analytics\UseCase\ExportAdminReportUseCase;
use MultiPOS\Application\Analytics\UseCase\GetCashFlowReportUseCase;
use MultiPOS\Application\Analytics\UseCase\GetDashboardMetricsUseCase;
use MultiPOS\Application\Analytics\UseCase\GetInventoryValuationUseCase;
use MultiPOS\Application\Analytics\UseCase\ListAuditLogsUseCase;
use MultiPOS\Application\Catalog\UseCase\CurateMasterProductUseCase;
use MultiPOS\Application\Catalog\UseCase\ProposeMasterProductUseCase;
use MultiPOS\Application\Catalog\UseCase\SearchMasterCatalogUseCase;
use MultiPOS\Application\Catalog\UseCase\UpdateMasterProductUseCase;
use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Application\ExchangeRate\UseCase\SetGlobalBcvRateUseCase;
use MultiPOS\Application\ExchangeRate\UseCase\SetManualExchangeRateUseCase;
use MultiPOS\Application\ExchangeRate\UseCase\SyncBcvRateUseCase;
use MultiPOS\Application\Import\UseCase\CommitMasterCatalogImportUseCase;
use MultiPOS\Application\Import\UseCase\CommitTenantCatalogImportUseCase;
use MultiPOS\Application\Import\UseCase\PreviewMasterCatalogImportUseCase;
use MultiPOS\Application\Import\UseCase\PreviewTenantCatalogImportUseCase;
use MultiPOS\Application\Inventory\UseCase\AdoptMasterProductUseCase;
use MultiPOS\Application\Inventory\UseCase\CreateCustomTenantProductUseCase;
use MultiPOS\Application\Inventory\UseCase\ListInventoryWithAuditUseCase;
use MultiPOS\Application\Inventory\UseCase\ListProductStockMovementsUseCase;
use MultiPOS\Application\Inventory\UseCase\ListTenantInventoryUseCase;
use MultiPOS\Application\Inventory\UseCase\ScanOrLookupProductUseCase;
use MultiPOS\Application\Inventory\UseCase\UpdateTenantProductUseCase;
use MultiPOS\Application\Platform\UseCase\GetPlatformOverviewUseCase;
use MultiPOS\Application\Platform\UseCase\ListPlatformAuditLogsUseCase;
use MultiPOS\Application\Receivables\UseCase\DeactivateCustomerUseCase;
use MultiPOS\Application\Receivables\UseCase\GenerateCustomerWhatsAppStatementUseCase;
use MultiPOS\Application\Receivables\UseCase\GenerateWhatsAppReminderUseCase;
use MultiPOS\Application\Receivables\UseCase\GetCustomerDetailUseCase;
use MultiPOS\Application\Receivables\UseCase\ListCreditAccountsUseCase;
use MultiPOS\Application\Receivables\UseCase\ListCustomersUseCase;
use MultiPOS\Application\Receivables\UseCase\RecordCreditPaymentUseCase;
use MultiPOS\Application\Receivables\UseCase\SaveCustomerUseCase;
use MultiPOS\Application\Sales\UseCase\GenerateSaleTicketUseCase;
use MultiPOS\Application\Sales\UseCase\GetPosCatalogUseCase;
use MultiPOS\Application\Sales\UseCase\GetSaleDetailUseCase;
use MultiPOS\Application\Sales\UseCase\ListSalesUseCase;
use MultiPOS\Application\Sales\UseCase\RecordSaleUseCase;
use MultiPOS\Application\Sales\UseCase\VoidSaleUseCase;
use MultiPOS\Application\Tenancy\UseCase\AuthenticateUserUseCase;
use MultiPOS\Application\Tenancy\UseCase\ChangeTenantStatusUseCase;
use MultiPOS\Application\Tenancy\UseCase\CreateTenantUserUseCase;
use MultiPOS\Application\Tenancy\UseCase\CreateUserUseCase;
use MultiPOS\Application\Tenancy\UseCase\DeleteUserUseCase;
use MultiPOS\Application\Tenancy\UseCase\ListUsersUseCase;
use MultiPOS\Application\Tenancy\UseCase\RegisterTenantUseCase;
use MultiPOS\Application\Tenancy\UseCase\RenewTenantLicenseUseCase;
use MultiPOS\Application\Tenancy\UseCase\ToggleUserStatusUseCase;
use MultiPOS\Application\Tenancy\UseCase\UpdateTenantBySuperAdminUseCase;
use MultiPOS\Application\Tenancy\UseCase\UpdateTenantSettingsUseCase;
use MultiPOS\Application\Tenancy\UseCase\UpdateUserUseCase;
use MultiPOS\Domain\ExchangeRate\Contract\BcvRateProviderInterface;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;
use MultiPOS\Infrastructure\ExchangeRate\HttpBcvRateProvider;
use MultiPOS\Infrastructure\Export\CsvReportExporter;
use MultiPOS\Infrastructure\Export\ThermalTicketRenderer;
use MultiPOS\Infrastructure\ImportExport\NativeSpreadsheetReader;
use MultiPOS\Infrastructure\ImportExport\NativeSpreadsheetWriter;
use MultiPOS\Infrastructure\Licensing\TenantLicenseValidator;
use MultiPOS\Infrastructure\Notifications\WhatsAppDeepLinkFormatter;
use MultiPOS\Infrastructure\Persistence\Pdo\PdoTransactionManager;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoAnalyticsRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoAuditLogRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoCreditAccountRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoCustomerRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoExchangeRateRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoMasterProductRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoSaleRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoStockMovementRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoTenantProductRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoTenantRepository;
use MultiPOS\Infrastructure\Persistence\Pdo\Repository\PdoUserRepository;
use MultiPOS\Infrastructure\Pwa\TenantManifestBuilder;
use MultiPOS\Infrastructure\Security\Argon2PasswordHasher;
use MultiPOS\Infrastructure\Security\JwtTokenService;
use MultiPOS\Infrastructure\System\SystemClock;
use MultiPOS\Infrastructure\System\UuidV4Generator;
use MultiPOS\Interfaces\Http\Controller\AlertController;
use MultiPOS\Interfaces\Http\Controller\AnalyticsController;
use MultiPOS\Interfaces\Http\Controller\AuthController;
use MultiPOS\Interfaces\Http\Controller\CatalogImportController;
use MultiPOS\Interfaces\Http\Controller\ExchangeRateController;
use MultiPOS\Interfaces\Http\Controller\InventoryController;
use MultiPOS\Interfaces\Http\Controller\MasterCatalogController;
use MultiPOS\Interfaces\Http\Controller\PlatformController;
use MultiPOS\Interfaces\Http\Controller\PwaController;
use MultiPOS\Interfaces\Http\Controller\ReceivablesController;
use MultiPOS\Interfaces\Http\Controller\SaleController;
use MultiPOS\Interfaces\Http\Controller\TenantController;
use MultiPOS\Interfaces\Http\Controller\UserController;
use MultiPOS\Interfaces\Http\Middleware\AuthMiddleware;
use MultiPOS\Interfaces\Http\Middleware\CorsMiddleware;
use MultiPOS\Interfaces\Http\Middleware\LicenseValidationMiddleware;
use MultiPOS\Interfaces\Http\Middleware\RoleAuthorizationMiddleware;
use MultiPOS\Interfaces\Http\Middleware\TenantResolutionMiddleware;
use PDO;

final readonly class ApplicationKernel
{
    private Router $router;

    public function __construct(
        PDO $pdo,
        string $jwtSecret = 'multipos2-dev-secret-change-in-production',
        ?ClockInterface $clock = null,
        ?BcvRateProviderInterface $bcvRateProvider = null,
    ) {
        $effectiveClock = $clock ?? new SystemClock();
        $uuidGenerator = new UuidV4Generator();
        $tx = new PdoTransactionManager($pdo);
        $hasher = new Argon2PasswordHasher();
        $jwtService = new JwtTokenService($jwtSecret, $effectiveClock);
        $bcvProvider = $bcvRateProvider ?? new HttpBcvRateProvider();

        // Repositorios PDO
        $tenantRepo = new PdoTenantRepository($pdo);
        $userRepo = new PdoUserRepository($pdo);
        $rateRepo = new PdoExchangeRateRepository($pdo);
        $masterProductRepo = new PdoMasterProductRepository($pdo);
        $tenantProductRepo = new PdoTenantProductRepository($pdo);
        $stockMovementRepo = new PdoStockMovementRepository($pdo);
        $saleRepo = new PdoSaleRepository($pdo);
        $customerRepo = new PdoCustomerRepository($pdo);
        $creditRepo = new PdoCreditAccountRepository($pdo);
        $analyticsRepo = new PdoAnalyticsRepository($pdo);
        $auditRepo = new PdoAuditLogRepository($pdo);

        // Servicios de Infraestructura
        $licenseValidator = new TenantLicenseValidator($tenantRepo, $effectiveClock);
        $whatsAppFormatter = new WhatsAppDeepLinkFormatter();
        $manifestBuilder = new TenantManifestBuilder();
        $ticketRenderer = new ThermalTicketRenderer();
        $csvExporter = new CsvReportExporter();
        $spreadsheetReader = new NativeSpreadsheetReader();
        $spreadsheetWriter = new NativeSpreadsheetWriter();

        // Casos de Uso
        $getEffectiveRate = new GetEffectiveExchangeRateUseCase($rateRepo, $tenantRepo);
        $syncBcvRate = new SyncBcvRateUseCase($bcvProvider, $rateRepo, $auditRepo, $uuidGenerator, $effectiveClock);
        $setManualRate = new SetManualExchangeRateUseCase($tenantRepo, $rateRepo, $auditRepo, $tx, $uuidGenerator, $effectiveClock);
        $setGlobalBcvRate = new SetGlobalBcvRateUseCase($rateRepo, $auditRepo, $uuidGenerator, $effectiveClock);

        $authenticate = new AuthenticateUserUseCase($userRepo, $tenantRepo, $hasher, $jwtService, $effectiveClock);
        $registerTenant = new RegisterTenantUseCase($tenantRepo, $userRepo, $hasher, $auditRepo, $tx, $uuidGenerator, $effectiveClock);
        $createTenantUser = new CreateTenantUserUseCase($userRepo, $hasher, $uuidGenerator, $effectiveClock);
        $listUsers = new ListUsersUseCase($userRepo, $tenantRepo);
        $createUser = new CreateUserUseCase($userRepo, $tenantRepo, $hasher, $auditRepo, $uuidGenerator, $effectiveClock);
        $updateUser = new UpdateUserUseCase($userRepo, $hasher, $auditRepo, $uuidGenerator, $effectiveClock);
        $toggleUserStatus = new ToggleUserStatusUseCase($userRepo, $auditRepo, $uuidGenerator, $effectiveClock);
        $deleteUser = new DeleteUserUseCase($userRepo, $auditRepo, $uuidGenerator, $effectiveClock);
        $updateTenantSettings = new UpdateTenantSettingsUseCase($tenantRepo, $auditRepo, $uuidGenerator, $effectiveClock);
        $renewLicense = new RenewTenantLicenseUseCase($tenantRepo, $auditRepo, $uuidGenerator, $effectiveClock);
        $changeTenantStatus = new ChangeTenantStatusUseCase($tenantRepo, $auditRepo, $uuidGenerator, $effectiveClock);
        $updateTenantBySuperAdmin = new UpdateTenantBySuperAdminUseCase($tenantRepo, $auditRepo, $uuidGenerator, $effectiveClock);

        $searchMaster = new SearchMasterCatalogUseCase($masterProductRepo, $tenantRepo);
        $proposeMaster = new ProposeMasterProductUseCase($masterProductRepo, $uuidGenerator, $effectiveClock);
        $curateMaster = new CurateMasterProductUseCase($masterProductRepo, $auditRepo, $uuidGenerator, $effectiveClock);
        $updateMaster = new UpdateMasterProductUseCase($masterProductRepo, $auditRepo, $uuidGenerator, $effectiveClock);

        $platformOverview = new GetPlatformOverviewUseCase($tenantRepo, $masterProductRepo, $rateRepo, $auditRepo, $effectiveClock);
        $platformAuditLogs = new ListPlatformAuditLogsUseCase($auditRepo);

        $scanBarcode = new ScanOrLookupProductUseCase($tenantProductRepo, $masterProductRepo, $getEffectiveRate);
        $adoptMaster = new AdoptMasterProductUseCase($masterProductRepo, $tenantProductRepo, $stockMovementRepo, $getEffectiveRate, $tx, $uuidGenerator, $effectiveClock);
        $createCustomProduct = new CreateCustomTenantProductUseCase($tenantProductRepo, $stockMovementRepo, $getEffectiveRate, $tx, $uuidGenerator, $effectiveClock);
        $updateTenantProduct = new UpdateTenantProductUseCase($tenantProductRepo, $masterProductRepo, $stockMovementRepo, $auditRepo, $getEffectiveRate, $tx, $uuidGenerator, $effectiveClock);
        $listInventory = new ListTenantInventoryUseCase($tenantProductRepo, $masterProductRepo, $getEffectiveRate);
        $listInventoryWithAudit = new ListInventoryWithAuditUseCase($tenantProductRepo, $masterProductRepo, $stockMovementRepo, $userRepo, $saleRepo, $getEffectiveRate);
        $listProductMovements = new ListProductStockMovementsUseCase($tenantProductRepo, $masterProductRepo, $stockMovementRepo, $userRepo, $saleRepo, $getEffectiveRate);
        $previewTenantImport = new PreviewTenantCatalogImportUseCase($spreadsheetReader, $tenantProductRepo, $masterProductRepo, $getEffectiveRate);
        $commitTenantImport = new CommitTenantCatalogImportUseCase($tenantProductRepo, $masterProductRepo, $stockMovementRepo, $auditRepo, $tx, $uuidGenerator, $effectiveClock);
        $previewMasterImport = new PreviewMasterCatalogImportUseCase($spreadsheetReader, $masterProductRepo);
        $commitMasterImport = new CommitMasterCatalogImportUseCase($masterProductRepo, $auditRepo, $tx, $uuidGenerator, $effectiveClock);

        $posCatalog = new GetPosCatalogUseCase($tenantProductRepo, $masterProductRepo, $saleRepo, $getEffectiveRate);
        $recordSale = new RecordSaleUseCase($tenantProductRepo, $masterProductRepo, $stockMovementRepo, $saleRepo, $customerRepo, $creditRepo, $auditRepo, $getEffectiveRate, $tx, $uuidGenerator, $effectiveClock);
        $voidSale = new VoidSaleUseCase($saleRepo, $tenantProductRepo, $stockMovementRepo, $creditRepo, $auditRepo, $tx, $uuidGenerator, $effectiveClock);
        $listSales = new ListSalesUseCase($saleRepo, $customerRepo, $creditRepo, $effectiveClock);
        $saleDetail = new GetSaleDetailUseCase($saleRepo, $customerRepo, $creditRepo, $effectiveClock);
        $generateTicket = new GenerateSaleTicketUseCase($tenantRepo, $saleRepo, $customerRepo, $ticketRenderer);

        $saveCustomer = new SaveCustomerUseCase($customerRepo, $uuidGenerator, $effectiveClock);
        $listCustomers = new ListCustomersUseCase($customerRepo, $creditRepo, $getEffectiveRate, $effectiveClock);
        $customerDetail = new GetCustomerDetailUseCase($customerRepo, $creditRepo, $saleRepo, $getEffectiveRate, $effectiveClock);
        $deactivateCustomer = new DeactivateCustomerUseCase($customerRepo, $creditRepo, $auditRepo, $uuidGenerator, $effectiveClock);
        $customerWhatsAppStatement = new GenerateCustomerWhatsAppStatementUseCase($tenantRepo, $customerRepo, $creditRepo, $saleRepo, $getEffectiveRate, $whatsAppFormatter, $effectiveClock);
        $listCredits = new ListCreditAccountsUseCase($creditRepo, $customerRepo, $saleRepo, $getEffectiveRate, $effectiveClock);
        $recordCreditPayment = new RecordCreditPaymentUseCase($creditRepo, $getEffectiveRate, $auditRepo, $tx, $uuidGenerator, $effectiveClock);
        $whatsAppReminder = new GenerateWhatsAppReminderUseCase($tenantRepo, $creditRepo, $customerRepo, $saleRepo, $getEffectiveRate, $whatsAppFormatter);

        $dashboardMetrics = new GetDashboardMetricsUseCase($analyticsRepo, $getEffectiveRate, $effectiveClock);
        $cashFlowReport = new GetCashFlowReportUseCase($analyticsRepo, $getEffectiveRate);
        $inventoryValuation = new GetInventoryValuationUseCase($analyticsRepo, $getEffectiveRate);
        $listAuditLogs = new ListAuditLogsUseCase($auditRepo);
        $exportReport = new ExportAdminReportUseCase($saleRepo, $analyticsRepo, $listInventory, $creditRepo, $customerRepo, $getEffectiveRate, $csvExporter, $effectiveClock);
        $getTenantAlerts = new GetTenantAlertsUseCase($tenantProductRepo, $masterProductRepo, $stockMovementRepo, $creditRepo, $customerRepo, $saleRepo, $userRepo, $getEffectiveRate, $effectiveClock);
        $getPlatformAlerts = new GetPlatformAlertsUseCase($masterProductRepo, $tenantRepo, $rateRepo, $effectiveClock);

        // Controladores
        $authController = new AuthController($authenticate, $userRepo, $tenantRepo, $effectiveClock);
        $tenantController = new TenantController($registerTenant, $updateTenantSettings, $renewLicense, $changeTenantStatus, $updateTenantBySuperAdmin, $createTenantUser, $tenantRepo, $userRepo, $effectiveClock);
        $userController = new UserController($listUsers, $createUser, $updateUser, $toggleUserStatus, $deleteUser, $tenantRepo);
        $rateController = new ExchangeRateController($getEffectiveRate, $syncBcvRate, $setManualRate, $setGlobalBcvRate, $rateRepo);
        $masterController = new MasterCatalogController($searchMaster, $proposeMaster, $curateMaster, $updateMaster, $tenantRepo);
        $platformController = new PlatformController($platformOverview, $platformAuditLogs);
        $inventoryController = new InventoryController($listInventory, $listInventoryWithAudit, $listProductMovements, $scanBarcode, $adoptMaster, $createCustomProduct, $updateTenantProduct);
        $importController = new CatalogImportController($spreadsheetWriter, $previewTenantImport, $commitTenantImport, $previewMasterImport, $commitMasterImport);
        $saleController = new SaleController($posCatalog, $recordSale, $voidSale, $listSales, $saleDetail, $generateTicket, $getEffectiveRate, $effectiveClock);
        $receivablesController = new ReceivablesController($saveCustomer, $listCustomers, $customerDetail, $deactivateCustomer, $customerWhatsAppStatement, $listCredits, $recordCreditPayment, $whatsAppReminder, $getEffectiveRate, $effectiveClock);
        $analyticsController = new AnalyticsController($dashboardMetrics, $cashFlowReport, $inventoryValuation, $listAuditLogs, $exportReport, $effectiveClock);
        $alertController = new AlertController($getTenantAlerts, $getPlatformAlerts, $getEffectiveRate, $spreadsheetWriter);
        $pwaController = new PwaController($tenantRepo, $manifestBuilder);

        // Middlewares reutilizables
        $cors = new CorsMiddleware();
        $auth = new AuthMiddleware($jwtService, $userRepo);
        $tenantIsolation = new TenantResolutionMiddleware();
        $licenseCheck = new LicenseValidationMiddleware($licenseValidator);

        $superAdminOnly = [$cors, $auth, new RoleAuthorizationMiddleware([UserRole::SUPER_ADMIN])];
        $anyAuth = [$cors, $auth, $tenantIsolation, $licenseCheck];
        $tenantAdminOnly = [$cors, $auth, $tenantIsolation, $licenseCheck, new RoleAuthorizationMiddleware([UserRole::TENANT_ADMIN])];
        $storeOperators = [$cors, $auth, $tenantIsolation, $licenseCheck, new RoleAuthorizationMiddleware([UserRole::TENANT_ADMIN, UserRole::SELLER])];

        $router = new Router();

        // Salud y PWA
        $router->add('GET', '/api/v1/health', static fn(): Response => JsonResponder::ok(['status' => 'ok', 'service' => 'MultiPOS2']), [$cors]);
        $router->add('GET', '/api/v1/pwa/manifest', $pwaController->manifest(...), [$cors]);
        $router->add('GET', '/api/v1/public/import-templates/{scope}', $importController->publicTemplate(...), [$cors]);

        // Autenticacion
        $router->add('POST', '/api/v1/auth/login', $authController->login(...), [$cors]);
        $router->add('GET', '/api/v1/auth/me', $authController->me(...), [$cors, $auth, $tenantIsolation]);

        // Gestion SaaS (SuperAdmin) y configuracion de comercio (TenantAdmin)
        $router->add('GET', '/api/v1/platform/overview', $platformController->overview(...), $superAdminOnly);
        $router->add('GET', '/api/v1/platform/audit-logs', $platformController->auditLogs(...), $superAdminOnly);
        $router->add('GET', '/api/v1/tenants', $tenantController->listAll(...), $superAdminOnly);
        $router->add('POST', '/api/v1/tenants', $tenantController->register(...), $superAdminOnly);
        $router->add('GET', '/api/v1/tenants/{id}', $tenantController->show(...), $superAdminOnly);
        $router->add('PUT', '/api/v1/tenants/{id}', $tenantController->updateBySuperAdmin(...), $superAdminOnly);
        $router->add('PATCH', '/api/v1/tenants/{id}/status', $tenantController->changeStatus(...), $superAdminOnly);
        $router->add('PUT', '/api/v1/tenants/{id}/license', $tenantController->renewLicense(...), $superAdminOnly);
        $router->add('GET', '/api/v1/tenant/settings', $tenantController->getSettings(...), $storeOperators);
        $router->add('PUT', '/api/v1/tenant/settings', $tenantController->updateSettings(...), $tenantAdminOnly);
        $router->add('GET', '/api/v1/tenant/users', $userController->list(...), $tenantAdminOnly);
        $router->add('POST', '/api/v1/tenant/users', $userController->create(...), $tenantAdminOnly);
        $router->add('PUT', '/api/v1/tenant/users/{id}', $userController->update(...), $tenantAdminOnly);
        $router->add('PATCH', '/api/v1/tenant/users/{id}/status', $userController->toggleStatus(...), $tenantAdminOnly);
        $router->add('DELETE', '/api/v1/tenant/users/{id}', $userController->delete(...), $tenantAdminOnly);
        $router->add('GET', '/api/v1/platform/users', $userController->list(...), $superAdminOnly);
        $router->add('POST', '/api/v1/platform/users', $userController->create(...), $superAdminOnly);
        $router->add('PUT', '/api/v1/platform/users/{id}', $userController->update(...), $superAdminOnly);
        $router->add('PATCH', '/api/v1/platform/users/{id}/status', $userController->toggleStatus(...), $superAdminOnly);
        $router->add('DELETE', '/api/v1/platform/users/{id}', $userController->delete(...), $superAdminOnly);

        // Esquema Bimonetario & Tasa BCV
        $router->add('GET', '/api/v1/exchange-rate/current', $rateController->current(...), $anyAuth);
        $router->add('GET', '/api/v1/exchange-rate/history', $rateController->history(...), $anyAuth);
        $router->add('POST', '/api/v1/exchange-rate/sync-bcv', $rateController->syncBcv(...), [$cors, $auth, $tenantIsolation, $licenseCheck, new RoleAuthorizationMiddleware([UserRole::SUPER_ADMIN, UserRole::TENANT_ADMIN])]);
        $router->add('POST', '/api/v1/exchange-rate/global-manual', $rateController->setGlobalManual(...), $superAdminOnly);
        $router->add('PUT', '/api/v1/exchange-rate/manual', $rateController->setManual(...), $tenantAdminOnly);

        // Catalogo Maestro Global
        $router->add('GET', '/api/v1/master-catalog', $masterController->search(...), $anyAuth);
        $router->add('GET', '/api/v1/master-catalog/import/template', $importController->masterTemplate(...), $superAdminOnly);
        $router->add('POST', '/api/v1/master-catalog/import/preview', $importController->previewMaster(...), $superAdminOnly);
        $router->add('POST', '/api/v1/master-catalog/import/commit', $importController->commitMaster(...), $superAdminOnly);
        $router->add('POST', '/api/v1/master-catalog', $masterController->propose(...), [$cors, $auth, $tenantIsolation, $licenseCheck, new RoleAuthorizationMiddleware([UserRole::SUPER_ADMIN, UserRole::TENANT_ADMIN])]);
        $router->add('PUT', '/api/v1/master-catalog/{id}', $masterController->update(...), $superAdminOnly);
        $router->add('PATCH', '/api/v1/master-catalog/{id}/curate', $masterController->curate(...), $superAdminOnly);

        // Inventario Local por Tenant
        $router->add('GET', '/api/v1/inventory', $inventoryController->list(...), $storeOperators);
        $router->add('GET', '/api/v1/inventory/low-stock', $inventoryController->lowStock(...), $storeOperators);
        $router->add('GET', '/api/v1/inventory/import/template', $importController->tenantTemplate(...), $tenantAdminOnly);
        $router->add('POST', '/api/v1/inventory/import/preview', $importController->previewTenant(...), $tenantAdminOnly);
        $router->add('POST', '/api/v1/inventory/import/commit', $importController->commitTenant(...), $tenantAdminOnly);
        $router->add('POST', '/api/v1/import/error-report', $importController->errorReport(...), [$cors, $auth, $tenantIsolation, $licenseCheck, new RoleAuthorizationMiddleware([UserRole::SUPER_ADMIN, UserRole::TENANT_ADMIN])]);
        $router->add('GET', '/api/v1/inventory/scan/{barcode}', $inventoryController->scanBarcode(...), $storeOperators);
        $router->add('GET', '/api/v1/inventory/{id}/movements', $inventoryController->movements(...), $storeOperators);
        $router->add('POST', '/api/v1/inventory/adopt', $inventoryController->adoptFromMaster(...), $tenantAdminOnly);
        $router->add('POST', '/api/v1/inventory/custom', $inventoryController->createCustom(...), $tenantAdminOnly);
        $router->add('PUT', '/api/v1/inventory/{id}', $inventoryController->update(...), $tenantAdminOnly);

        // Ventas POS
        $router->add('GET', '/api/v1/sales/pos-catalog', $saleController->posCatalog(...), $storeOperators);
        $router->add('POST', '/api/v1/sales', $saleController->record(...), $storeOperators);
        $router->add('GET', '/api/v1/sales', $saleController->list(...), $storeOperators);
        $router->add('GET', '/api/v1/sales/{id}', $saleController->show(...), $storeOperators);
        $router->add('POST', '/api/v1/sales/{id}/void', $saleController->void(...), $tenantAdminOnly);
        $router->add('GET', '/api/v1/sales/{id}/ticket', $saleController->ticket(...), $storeOperators);

        // Clientes y Cuentas por Cobrar / WhatsApp
        $router->add('GET', '/api/v1/customers', $receivablesController->listCustomers(...), $storeOperators);
        $router->add('POST', '/api/v1/customers', $receivablesController->createCustomer(...), $storeOperators);
        $router->add('GET', '/api/v1/customers/{id}', $receivablesController->showCustomer(...), $storeOperators);
        $router->add('PUT', '/api/v1/customers/{id}', $receivablesController->updateCustomer(...), $storeOperators);
        $router->add('DELETE', '/api/v1/customers/{id}', $receivablesController->deactivateCustomer(...), $tenantAdminOnly);
        $router->add('GET', '/api/v1/customers/{id}/whatsapp-statement', $receivablesController->customerWhatsAppStatement(...), $storeOperators);
        $router->add('GET', '/api/v1/credits', $receivablesController->listCredits(...), $storeOperators);
        $router->add('POST', '/api/v1/credits/{id}/payments', $receivablesController->recordCreditPayment(...), $storeOperators);
        $router->add('GET', '/api/v1/credits/{id}/whatsapp-reminder', $receivablesController->whatsAppReminder(...), $storeOperators);

        // Analitica y Auditoria
        $router->add('GET', '/api/v1/analytics/dashboard', $analyticsController->dashboard(...), $storeOperators);
        $router->add('GET', '/api/v1/analytics/cash-flow', $analyticsController->cashFlow(...), $tenantAdminOnly);
        $router->add('GET', '/api/v1/analytics/inventory-valuation', $analyticsController->inventoryValuation(...), $tenantAdminOnly);
        $router->add('GET', '/api/v1/analytics/audit-logs', $analyticsController->auditLogs(...), $tenantAdminOnly);
        $router->add('GET', '/api/v1/analytics/export/{type}', $analyticsController->exportReport(...), $tenantAdminOnly);

        // Zona Critica / Centro de Alertas (Comercio + SuperAdmin)
        $router->add('GET', '/api/v1/alerts', $alertController->tenantAlerts(...), $storeOperators);
        $router->add('GET', '/api/v1/alerts/restock-list', $alertController->restockList(...), $tenantAdminOnly);
        $router->add('GET', '/api/v1/platform/alerts', $alertController->platformAlerts(...), $superAdminOnly);

        $this->router = $router;
    }

    public function handle(Request $request): Response
    {
        return $this->router->dispatch($request);
    }
}
