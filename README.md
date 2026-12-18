# MultiPOS2 — Sistema POS, Inventario y Gestión Comercial Multitenant (SaaS) Bimonetario USD/VES + PWA

Sistema web profesional en **PHP 8.3+** construido bajo **Clean Architecture pura**, **aislamiento multitenant estricto**, **esquema bimonetario USD/VES con tasa oficial del BCV**, **modelo híbrido Catálogo Maestro Global / Inventario Local por Tenant**, **Cuentas por Cobrar con recordatorios por WhatsApp**, **tickets térmicos 58mm/80mm**, **reportes CSV exportables** y **soporte PWA (escritorio y móvil con modo oscuro)**.

---

## Arquitectura

- `src/Domain`: Entidades puras, Value Objects financieros sin punto flotante (`Money`, `ExchangeRate`, `BimonetaryAmount`, `Percentage`, `Rif`, `Barcode` GS1, `Sku`, `PhoneNumber`, `DateRange`), excepciones y contratos de repositorios con `TenantId` obligatorio.
- `src/Application`: Casos de uso transaccionales y DTOs `readonly` inmutables.
- `src/Infrastructure`: Persistencia PDO (compatible con MySQL/MariaDB y SQLite), cliente BCV (`HttpBcvRateProvider`), seguridad JWT HS256 + Argon2, validador de licencias, deep-links de WhatsApp, renderizador de tickets térmicos (`ThermalTicketRenderer`), exportador CSV (`CsvReportExporter`) y generador de manifest PWA por comercio.
- `src/Interfaces/Http`: Kernel HTTP, Router, Middlewares (`Cors`, `Auth`, `TenantResolution`, `LicenseValidation`, `RoleAuthorization`), validadores y controladores REST `/api/v1/*`.
- `public/`: Front Controller (`index.php`), interfaz PWA responsive con modo oscuro (`app/index.html`, `assets/`), Service Worker (`sw.js`), `manifest.webmanifest` y `offline.html`.

---

## Puesta en Marcha Rápida (XAMPP)

1. Instala dependencias:
   ```bash
   composer install
   ```
2. Configura `.env` (puedes copiar `.env.example`; soporta `DB_DRIVER=mysql` para XAMPP o `DB_DRIVER=sqlite` para arranque instantáneo sin configurar MySQL).
3. Ejecuta las migraciones y siembra los datos demo:
   ```bash
   php bin/setup-demo.php
   ```
4. Abre la PWA en el navegador:
   - `http://localhost/MultiPOS2/public/app/`

### Credenciales Demo
- **SuperAdmin Plataforma:** `superadmin@multipos.ve` / `SuperAdmin123!`
- **Administrador de Tienda:** `admin@demo.multipos.ve` / `Admin123!`
- **Vendedor POS:** `caja@demo.multipos.ve` / `Caja123!`

---

## Puertas de Calidad (Obligatorias)

```bash
composer format        # Formatear con Laravel Pint (PER / PSR-12 estricto)
composer format:check  # Auditar estilo sin modificar archivos
composer analyse       # PHPStan nivel max (0 errores)
composer test          # Suite PHPUnit (Unit + Integration + Feature HTTP)
composer qa            # Ejecuta format:check + analyse + test
```
