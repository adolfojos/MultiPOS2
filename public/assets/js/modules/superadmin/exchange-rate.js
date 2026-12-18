import { escapeHtml, formatRateVe } from '../../store.js';
import { toastError, toastSuccess } from '../../ui/alerts.js';

export async function renderSuperAdminExchangeRate(container, api, callbacks) {
    container.innerHTML = '<div class="muted">Cargando tasa oficial BCV e historial...</div>';

    let current = null;
    try {
        current = (await api.request('GET', '/api/v1/exchange-rate/current')).data;
    } catch {
        current = null;
    }
    const history = (await api.request('GET', '/api/v1/exchange-rate/history')).data || [];

    container.innerHTML = `
        <div class="module-header">
            <div>
                <h2>Tasa BCV y Configuración Global</h2>
                <p class="module-subtitle">Supervisión de la tasa oficial USD/VES utilizada por defecto en todos los comercios de MultiPos2.</p>
            </div>
            <button type="button" id="sa-sync-bcv-btn" class="btn btn-primary">Sincronizar con BCV ahora</button>
        </div>

        <div class="grid-2">
            <div class="card">
                <h3>Tasa oficial global vigente</h3>
                <div class="kpi-value" style="font-size:2rem;margin:8px 0;">${current ? escapeHtml(formatRateVe(current.rate)) : 'Sin tasa'}</div>
                <p class="muted small">Origen: <strong>${escapeHtml(current?.source || '—')}</strong> · Última actualización: ${escapeHtml(current ? current.effective_at.slice(0, 19).replace('T', ' ') : '—')}</p>
                <p class="muted small">Los comercios que no hayan fijado un ajuste manual propio convierten automáticamente todos sus precios y reportes con esta tasa.</p>
            </div>

            <div class="card">
                <h3>Registro manual global de respaldo</h3>
                <p class="muted small">Úsalo únicamente si el portal del BCV no responde temporalmente y necesitas publicar la tasa oficial del día.</p>
                <form id="sa-global-manual-rate-form" class="stack">
                    <div class="field">
                        <label>Tasa oficial Bs / USD (hasta 4 decimales)</label>
                        <input type="text" id="sa-manual-rate-input" class="input" required placeholder="Ej. 937.3539" value="${escapeHtml(current?.rate || '')}">
                    </div>
                    <div class="field">
                        <label>Motivo / nota de auditoría</label>
                        <input type="text" id="sa-manual-rate-notes" class="input" placeholder="Ej. Tasa oficial BCV publicada manualmente">
                    </div>
                    <button type="submit" class="btn btn-secondary">Guardar tasa global</button>
                </form>
            </div>
        </div>

        <div class="card mt">
            <h3>Historial global de tasas registradas (${history.length})</h3>
            ${history.length === 0
                ? '<p class="muted small">Aún no hay registros históricos de tasa cambiaria.</p>'
                : `<div class="table-wrap">
                    <table>
                        <thead><tr><th>Fecha</th><th>Tasa Bs / USD</th><th>Origen</th><th>Notas</th></tr></thead>
                        <tbody>
                            ${history.map((r) => `
                                <tr>
                                    <td class="muted">${escapeHtml(r.effective_at.slice(0, 19).replace('T', ' '))}</td>
                                    <td><strong>${escapeHtml(formatRateVe(r.rate))}</strong></td>
                                    <td><span class="badge ${r.source === 'BCV_AUTO' ? 'badge-ok' : 'badge-warn'}">${escapeHtml(r.source)}</span></td>
                                    <td class="muted small">${escapeHtml(r.notes || '—')}</td>
                                </tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>`
            }
        </div>
    `;

    document.getElementById('sa-sync-bcv-btn')?.addEventListener('click', async () => {
        const btn = document.getElementById('sa-sync-bcv-btn');
        btn.disabled = true;
        btn.textContent = 'Consultando BCV...';
        try {
            await api.request('POST', '/api/v1/exchange-rate/sync-bcv');
            await callbacks.refreshRate();
            toastSuccess('Tasa oficial BCV actualizada desde bcv.org.ve.');
            await renderSuperAdminExchangeRate(container, api, callbacks);
        } catch (err) {
            toastError(err.message);
            btn.disabled = false;
            btn.textContent = 'Sincronizar con BCV ahora';
        }
    });

    document.getElementById('sa-global-manual-rate-form')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        try {
            await api.request('POST', '/api/v1/exchange-rate/global-manual', {
                rate: document.getElementById('sa-manual-rate-input').value.trim(),
                notes: document.getElementById('sa-manual-rate-notes').value.trim() || null,
            });
            await callbacks.refreshRate();
            toastSuccess('Tasa global registrada y auditada.');
            await renderSuperAdminExchangeRate(container, api, callbacks);
        } catch (err) {
            toastError(err.message);
        }
    });
}
