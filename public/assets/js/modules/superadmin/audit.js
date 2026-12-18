import { escapeHtml } from '../../store.js';

export async function renderSuperAdminAudit(container, api) {
    let filterText = '';
    let logs = [];

    async function load() {
        container.innerHTML = '<div class="muted">Cargando bitácora global de auditoría...</div>';
        const res = await api.request('GET', '/api/v1/platform/audit-logs?limit=150');
        logs = res.data || [];
        render();
    }

    function render() {
        const filtered = logs.filter((l) => {
            if (!filterText) return true;
            const hay = `${l.action} ${l.entity_type} ${l.entity_id || ''} ${l.tenant_id || ''}`.toLowerCase();
            return hay.includes(filterText.toLowerCase());
        });

        container.innerHTML = `
            <div class="module-header">
                <div>
                    <h2>Auditoría y Seguridad</h2>
                    <p class="module-subtitle">Trazabilidad global de acciones críticas y matriz de aislamiento RBAC.</p>
                </div>
                <button type="button" id="sa-reload-audit" class="btn btn-secondary">Actualizar</button>
            </div>

            <div class="card" style="margin-bottom:14px;">
                <h3>Matriz de seguridad RBAC activa</h3>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Recurso / Nivel</th><th>SUPER_ADMIN</th><th>TENANT_ADMIN</th><th>SELLER</th></tr></thead>
                        <tbody>
                            <tr><td>Gestión global de comercios y licencias (<code>/api/v1/tenants*</code>, <code>/platform/*</code>)</td><td><span class="badge badge-ok">Total</span></td><td><span class="badge badge-danger">403 Bloqueado</span></td><td><span class="badge badge-danger">403 Bloqueado</span></td></tr>
                            <tr><td>Curación y edición del Catálogo Maestro Global</td><td><span class="badge badge-ok">Total</span></td><td><span class="badge">Lectura / Proponer</span></td><td><span class="badge">Solo lectura</span></td></tr>
                            <tr><td>Operación POS, Inventario y Finanzas aisladas por <code>tenant_id</code></td><td><span class="badge">Aislado (sin tenant)</span></td><td><span class="badge badge-ok">Solo su comercio</span></td><td><span class="badge badge-ok">Caja / Clientes</span></td></tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card">
                <div class="row-between" style="margin-bottom:12px;">
                    <h3 style="margin:0;">Bitácora global de eventos (${filtered.length})</h3>
                    <input type="search" id="sa-audit-filter" class="input" style="max-width:300px;" placeholder="Filtrar acción, entidad o ID..." value="${escapeHtml(filterText)}">
                </div>

                ${filtered.length === 0
                    ? '<p class="muted small">No se encontraron registros de auditoría.</p>'
                    : `<div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Fecha</th>
                                    <th>Acción</th>
                                    <th>Entidad</th>
                                    <th>Ámbito</th>
                                    <th>Detalle</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${filtered.map((l) => `
                                    <tr>
                                        <td class="muted small">${escapeHtml(l.occurred_at.slice(0, 19).replace('T', ' '))}</td>
                                        <td><span class="badge">${escapeHtml(l.action)}</span></td>
                                        <td>${escapeHtml(l.entity_type)}</td>
                                        <td class="muted small">${l.tenant_id ? `Tenant ${escapeHtml(l.tenant_id.slice(0, 8))}…` : '<span class="badge badge-ok">Plataforma</span>'}</td>
                                        <td class="muted small"><code>${escapeHtml(JSON.stringify(l.metadata))}</code></td>
                                    </tr>
                                `).join('')}
                            </tbody>
                        </table>
                    </div>`
                }
            </div>
        `;

        document.getElementById('sa-reload-audit')?.addEventListener('click', load);
        document.getElementById('sa-audit-filter')?.addEventListener('input', (e) => {
            filterText = e.target.value;
            render();
        });
    }

    await load();
}
