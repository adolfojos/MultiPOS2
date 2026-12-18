import { escapeHtml, formatRateVe } from '../../store.js';
import { toastError, toastSuccess } from '../../ui/alerts.js';

export async function renderSuperAdminOverview(container, api, navigate, callbacks) {
    container.innerHTML = '<div class="muted">Cargando resumen global de la plataforma...</div>';
    const res = await api.request('GET', '/api/v1/platform/overview');
    const d = res.data;

    const rateText = d.latest_bcv_rate ? formatRateVe(d.latest_bcv_rate.rate) : 'Sin configurar';
    const rateUpdated = d.latest_bcv_rate ? d.latest_bcv_rate.effective_at.slice(0, 16).replace('T', ' ') : '—';

    container.innerHTML = `
        <div class="module-header">
            <div>
                <h2>Resumen Global de Plataforma</h2>
                <p class="module-subtitle">Supervisión multitenant de comercios, licencias SaaS, catálogo maestro y tasa BCV.</p>
            </div>
            <div class="row">
                <button type="button" id="sa-sync-bcv-now" class="btn btn-secondary">Sincronizar BCV</button>
                <button type="button" class="btn btn-primary" data-sa-go="/superadmin/comercios">+ Nuevo comercio</button>
            </div>
        </div>

        <div class="grid-4">
            <div class="kpi-card">
                <div class="kpi-label">Comercios registrados</div>
                <div class="kpi-value">${d.tenants.total}</div>
                <div class="muted small">${d.tenants.active} activos · ${d.tenants.trial} prueba · ${d.tenants.suspended} suspendidos</div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Licencias vigentes</div>
                <div class="kpi-value">${d.licenses.active}</div>
                <div class="muted small">${d.licenses.expiring_soon} por vencer · ${d.licenses.expired_or_revoked} vencidas/revocadas</div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Catálogo Maestro Global</div>
                <div class="kpi-value">${d.master_catalog.total}</div>
                <div class="muted small">${d.master_catalog.verified} verificados · ${d.master_catalog.pending} pendientes</div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Tasa oficial BCV</div>
                <div class="kpi-value">${escapeHtml(rateText)}</div>
                <div class="muted small">Actualizada: ${escapeHtml(rateUpdated)}</div>
            </div>
        </div>

        <div class="grid-2 mt">
            <div class="card">
                <div class="row-between" style="margin-bottom:10px;">
                    <h3 style="margin:0;">Acciones globales frecuentes</h3>
                </div>
                <div class="stack">
                    <button type="button" class="btn btn-secondary btn-full" data-sa-go="/superadmin/comercios">Administrar comercios y altas de tenants</button>
                    <button type="button" class="btn btn-secondary btn-full" data-sa-go="/superadmin/licencias">Renovar, extender o revocar licencias</button>
                    <button type="button" class="btn btn-secondary btn-full" data-sa-go="/superadmin/catalogo-maestro">Curar y editar Catálogo Maestro Global</button>
                    <button type="button" class="btn btn-secondary btn-full" data-sa-go="/superadmin/tasa-bcv">Supervisar tasa BCV e historial cambiario</button>
                    <button type="button" class="btn btn-secondary btn-full" data-sa-go="/superadmin/auditoria">Consultar bitácora global de auditoría</button>
                </div>
            </div>

            <div class="card">
                <div class="row-between" style="margin-bottom:10px;">
                    <h3 style="margin:0;">Últimos eventos críticos</h3>
                    <button type="button" class="btn btn-ghost btn-sm" data-sa-go="/superadmin/auditoria">Ver todo</button>
                </div>
                ${d.recent_audit_logs.length === 0
                    ? '<p class="muted small">Aún no hay eventos registrados en la bitácora global.</p>'
                    : `<div class="table-wrap">
                        <table>
                            <thead><tr><th>Fecha</th><th>Acción</th><th>Entidad</th></tr></thead>
                            <tbody>
                                ${d.recent_audit_logs.slice(0, 7).map((l) => `
                                    <tr>
                                        <td class="muted small">${escapeHtml(l.occurred_at.slice(0, 16).replace('T', ' '))}</td>
                                        <td><span class="badge">${escapeHtml(l.action)}</span></td>
                                        <td class="small">${escapeHtml(l.entity_type)}</td>
                                    </tr>
                                `).join('')}
                            </tbody>
                        </table>
                    </div>`
                }
            </div>
        </div>
    `;

    container.querySelectorAll('[data-sa-go]').forEach((btn) => {
        btn.addEventListener('click', () => navigate(btn.dataset.saGo));
    });

    document.getElementById('sa-sync-bcv-now')?.addEventListener('click', async () => {
        try {
            await api.request('POST', '/api/v1/exchange-rate/sync-bcv');
            await callbacks.refreshRate();
            toastSuccess('Tasa oficial BCV sincronizada.');
            await renderSuperAdminOverview(container, api, navigate, callbacks);
        } catch (err) {
            toastError(err.message);
        }
    });
}
