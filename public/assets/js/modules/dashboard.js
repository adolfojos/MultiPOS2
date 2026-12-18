import { escapeHtml, formatUsdCents, formatVesCents, store } from '../store.js';

export async function renderDashboard(container, api, navigate) {
    if (!store.tenant) {
        container.innerHTML = `
            <div class="module-header">
                <div>
                    <h2>Panel de Plataforma (SuperAdmin)</h2>
                    <p class="module-subtitle">Sesión administrativa global de MultiPos2 SaaS.</p>
                </div>
            </div>
            <div class="card">
                <h3>Acceso de Plataforma</h3>
                <p class="muted">Usa la API de gestión de comercios y curación del Catálogo Maestro o sincroniza la tasa oficial BCV desde la barra superior.</p>
            </div>
        `;
        return;
    }

    container.innerHTML = '<div class="muted">Cargando resumen del comercio...</div>';
    const [dashRes, lowStockRes] = await Promise.all([
        api.request('GET', '/api/v1/analytics/dashboard?days=7'),
        api.request('GET', '/api/v1/inventory/low-stock'),
    ]);

    const d = dashRes.data;
    const lowStock = lowStockRes.data || [];

    container.innerHTML = `
        <div class="module-header">
            <div>
                <h2>Inicio</h2>
                <p class="module-subtitle">Resumen operativo de ${escapeHtml(store.tenant.business_name)}</p>
            </div>
            <div class="row">
                <button type="button" class="btn btn-secondary" data-go="/catalogo">Ir a Catálogo</button>
                <button type="button" class="btn btn-primary" data-go="/ventas/vender">+ Ir a Vender</button>
            </div>
        </div>

        <div class="grid-4">
            <div class="kpi-card">
                <div class="kpi-label">Ventas de hoy</div>
                <div class="kpi-value">${formatUsdCents(d.today.gross_sales.usd_cents)}</div>
                <div class="muted small">${formatVesCents(d.today.gross_sales.ves_cents)} · ${d.today.completed_sales_count} ventas</div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Rentabilidad neta hoy</div>
                <div class="kpi-value">${formatUsdCents(d.today.net_profit.usd_cents)}</div>
                <div class="muted small">${formatVesCents(d.today.net_profit.ves_cents)}</div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Capital invertido</div>
                <div class="kpi-value">${formatUsdCents(d.inventory_valuation.invested_capital_cost.usd_cents)}</div>
                <div class="muted small">${formatVesCents(d.inventory_valuation.invested_capital_cost.ves_cents)}</div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Alertas de stock bajo</div>
                <div class="kpi-value">${d.inventory_valuation.low_stock_products_count}</div>
                <div class="muted small">${d.inventory_valuation.active_products_count} productos activos</div>
            </div>
        </div>

        <div class="grid-2 mt">
            <div class="card">
                <div class="row-between" style="margin-bottom:10px;">
                    <h3 style="margin:0;">Productos con stock mínimo</h3>
                    <button type="button" class="btn btn-ghost btn-sm" data-go="/inventario">Ver inventario</button>
                </div>
                ${lowStock.length === 0
                    ? '<p class="muted small">Todo tu inventario tiene niveles óptimos de stock.</p>'
                    : `<div class="table-wrap"><table><thead><tr><th>SKU</th><th>Producto</th><th>Stock</th><th>Mín.</th></tr></thead><tbody>${lowStock.slice(0, 6).map((p) => `<tr><td>${escapeHtml(p.local_sku)}</td><td>${escapeHtml(p.name)}</td><td><span class="badge badge-warn">${p.stock_quantity}</span></td><td>${p.min_stock_quantity}</td></tr>`).join('')}</tbody></table></div>`
                }
            </div>

            <div class="card">
                <h3>Accesos rápidos</h3>
                <div class="stack">
                    <button type="button" class="btn btn-secondary btn-full" data-go="/ventas/vender">Abrir caja y registrar venta</button>
                    <button type="button" class="btn btn-secondary btn-full" data-go="/catalogo">Adoptar producto del Catálogo Maestro</button>
                    <button type="button" class="btn btn-secondary btn-full" data-go="/finanzas">Gestionar créditos y recordatorios WhatsApp</button>
                    <button type="button" class="btn btn-secondary btn-full" data-go="/informes">Ver informes y descargar CSV</button>
                </div>
            </div>
        </div>
    `;

    container.querySelectorAll('[data-go]').forEach((btn) => {
        btn.addEventListener('click', () => navigate(btn.dataset.go));
    });
}
