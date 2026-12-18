import { escapeHtml, formatUsdCents, formatVesCents, store } from '../store.js';
import { toastError, toastSuccess } from '../ui/alerts.js';

export async function renderReports(container, api) {
    container.innerHTML = '<div class="muted">Cargando informes y métricas...</div>';
    const isAdmin = store.user?.role === 'TENANT_ADMIN';

    const requests = [api.request('GET', '/api/v1/analytics/dashboard?days=7')];
    if (isAdmin) {
        requests.push(api.request('GET', '/api/v1/analytics/audit-logs'));
    }

    const [dashRes, auditRes] = await Promise.all(requests);
    const d = dashRes.data;
    const logs = auditRes?.data || [];
    const maxVal = Math.max(1, ...d.daily_series.map((s) => Number(s.gross_sales.usd)));

    container.innerHTML = `
        <div class="module-header">
            <div>
                <h2>Informes</h2>
                <p class="module-subtitle">Rendimiento bimonetario, capital invertido, exportación CSV y auditoría operativa.</p>
            </div>
        </div>

        <div class="grid-4">
            <div class="kpi-card">
                <div class="kpi-label">Ventas de hoy</div>
                <div class="kpi-value">${formatUsdCents(d.today.gross_sales.usd_cents)}</div>
                <div class="muted small">${formatVesCents(d.today.gross_sales.ves_cents)}</div>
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
                <div class="kpi-label">Utilidad proyectada</div>
                <div class="kpi-value">${formatUsdCents(d.inventory_valuation.projected_net_profit.usd_cents)}</div>
                <div class="muted small">${d.inventory_valuation.total_units_in_stock} unidades en stock</div>
            </div>
        </div>

        <div class="grid-2 mt">
            <div class="card">
                <h3>Ventas diarias (últimos 7 días — USD)</h3>
                <div class="bar-chart">
                    ${d.daily_series.map((s) => {
                        const pct = Math.round((Number(s.gross_sales.usd) / maxVal) * 100);
                        return `
                            <div class="bar-col" title="${s.date}: USD ${s.gross_sales.usd} / Bs. ${s.gross_sales.ves}">
                                <span class="muted small">${escapeHtml(s.gross_sales.usd)}</span>
                                <div class="bar-fill" style="height:${Math.max(4, pct)}%"></div>
                                <span class="muted small">${escapeHtml(s.date.slice(5))}</span>
                            </div>
                        `;
                    }).join('')}
                </div>
            </div>

            <div class="card">
                <h3>Exportar reportes administrativos (CSV Excel)</h3>
                ${isAdmin
                    ? `<div class="stack">
                        <button type="button" class="btn btn-secondary btn-full" data-export="sales">Descargar Libro de Ventas (CSV)</button>
                        <button type="button" class="btn btn-secondary btn-full" data-export="cash-flow">Descargar Flujo de Caja (CSV)</button>
                        <button type="button" class="btn btn-secondary btn-full" data-export="inventory-valuation">Descargar Valoración de Inventario (CSV)</button>
                        <button type="button" class="btn btn-secondary btn-full" data-export="receivables">Descargar Cuentas por Cobrar (CSV)</button>
                    </div>`
                    : '<p class="muted small">Las exportaciones administrativas están restringidas al Administrador de tienda.</p>'
                }
            </div>
        </div>

        ${isAdmin ? `
            <div class="card mt">
                <h3>Bitácora de auditoría reciente</h3>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Fecha</th><th>Acción</th><th>Entidad</th><th>ID</th></tr></thead>
                        <tbody>
                            ${logs.slice(0, 12).map((l) => `
                                <tr>
                                    <td class="muted">${escapeHtml(l.occurred_at.slice(0, 16).replace('T', ' '))}</td>
                                    <td><span class="badge">${escapeHtml(l.action)}</span></td>
                                    <td>${escapeHtml(l.entity_type)}</td>
                                    <td class="muted small">${escapeHtml(l.entity_id || '—')}</td>
                                </tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>
            </div>
        ` : ''}
    `;

    container.querySelectorAll('[data-export]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const type = btn.dataset.export;
            try {
                await api.downloadFile(`/api/v1/analytics/export/${type}`, `multipos2_${type}.csv`);
                toastSuccess(`Reporte ${type}.csv descargado.`);
            } catch (err) {
                toastError(err.message);
            }
        });
    });
}
