import { escapeHtml } from '../../store.js';
import { confirmAction, toastError, toastSuccess } from '../../ui/alerts.js';
import { openFormModal } from '../../ui/modal.js';

export async function renderSuperAdminLicenses(container, api) {
    container.innerHTML = '<div class="muted">Cargando licencias de comercios...</div>';
    const res = await api.request('GET', '/api/v1/tenants');
    const tenants = res.data || [];

    function daysUntil(isoDate) {
        const diffMs = new Date(isoDate).getTime() - Date.now();
        return Math.ceil(diffMs / 86400000);
    }

    function licBadge(status) {
        if (status === 'ACTIVE') return '<span class="badge badge-ok">Vigente</span>';
        if (status === 'GRACE_PERIOD') return '<span class="badge badge-warn">Gracia</span>';
        if (status === 'REVOKED') return '<span class="badge badge-danger">Revocada</span>';
        return '<span class="badge badge-danger">Vencida</span>';
    }

    async function updateLicense(tenant, planCode, expiresAtIso, graceDays, revoked) {
        await api.request('PUT', `/api/v1/tenants/${tenant.id}/license`, {
            plan_code: planCode,
            expires_at: expiresAtIso,
            grace_period_days: graceDays,
            revoked,
        });
        toastSuccess(`Licencia de "${tenant.business_name}" actualizada.`);
        await renderSuperAdminLicenses(container, api);
    }

    function openLicenseModal(tenant) {
        openFormModal({
            title: `Configurar licencia — ${tenant.business_name}`,
            subtitle: `Estado actual: ${tenant.license.status}`,
            size: 'sm',
            submitText: 'Guardar licencia',
            bodyHtml: `
                <div class="stack">
                    <div class="field">
                        <label for="lic-plan">Plan de suscripción</label>
                        <input type="text" id="lic-plan" class="input" required value="${escapeHtml(tenant.license.plan_code)}" placeholder="PRO_ANNUAL">
                    </div>
                    <div class="field">
                        <label for="lic-exp">Fecha de vencimiento</label>
                        <input type="date" id="lic-exp" class="input" required value="${escapeHtml(tenant.license.expires_at.slice(0, 10))}">
                    </div>
                    <div class="field">
                        <label for="lic-grace">Días de gracia</label>
                        <input type="number" id="lic-grace" class="input" required min="0" value="${tenant.license.grace_period_days}">
                    </div>
                </div>
            `,
            onSubmit: async (form) => {
                await updateLicense(
                    tenant,
                    form.querySelector('#lic-plan').value.trim(),
                    `${form.querySelector('#lic-exp').value}T23:59:59+00:00`,
                    Number(form.querySelector('#lic-grace').value),
                    false,
                );
            },
        });
    }

    container.innerHTML = `
        <div class="module-header">
            <div>
                <h2>Licencias y Suscripciones</h2>
                <p class="module-subtitle">Control de vigencia, planes, extensiones rápidas (+30d / +1 año) y revocación inmediata (HTTP 402).</p>
            </div>
            <button type="button" id="sa-reload-lic" class="btn btn-secondary">Actualizar</button>
        </div>

        <div class="card">
            ${tenants.length === 0
                ? '<p class="muted small">Aún no hay comercios registrados.</p>'
                : `<div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Comercio</th>
                                <th>Plan</th>
                                <th>Estado</th>
                                <th>Vencimiento</th>
                                <th>Días restantes</th>
                                <th>Acciones rápidas</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${tenants.map((t) => {
                                const days = daysUntil(t.license.expires_at);
                                const isRevoked = t.license.status === 'REVOKED';
                                return `
                                    <tr>
                                        <td>
                                            <strong>${escapeHtml(t.business_name)}</strong>
                                            <div class="muted small">${escapeHtml(t.fiscal_data.rif)}</div>
                                        </td>
                                        <td><span class="badge">${escapeHtml(t.license.plan_code)}</span></td>
                                        <td>${licBadge(t.license.status)}</td>
                                        <td class="muted">${escapeHtml(t.license.expires_at.slice(0, 10))}</td>
                                        <td><strong>${days > 0 ? `${days} d` : 'Expirada'}</strong></td>
                                        <td>
                                            <div class="row wrap">
                                                <button type="button" class="btn btn-primary btn-sm" data-extend="${escapeHtml(t.id)}" data-days="30">+30 días</button>
                                                <button type="button" class="btn btn-secondary btn-sm" data-extend="${escapeHtml(t.id)}" data-days="365">+1 año</button>
                                                <button type="button" class="btn btn-ghost btn-sm" data-custom-lic="${escapeHtml(t.id)}">Configurar</button>
                                                <button type="button" class="btn ${isRevoked ? 'btn-primary' : 'btn-danger'} btn-sm" data-toggle-revoke="${escapeHtml(t.id)}" data-revoked="${isRevoked ? '0' : '1'}">${isRevoked ? 'Reactivar' : 'Revocar'}</button>
                                            </div>
                                        </td>
                                    </tr>
                                `;
                            }).join('')}
                        </tbody>
                    </table>
                </div>`
            }
        </div>
    `;

    document.getElementById('sa-reload-lic')?.addEventListener('click', () => renderSuperAdminLicenses(container, api));

    container.querySelectorAll('[data-extend]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const tenant = tenants.find((t) => t.id === btn.dataset.extend);
            if (!tenant) return;
            const addDays = Number(btn.dataset.days);
            const baseMs = Math.max(Date.now(), new Date(tenant.license.expires_at).getTime());
            const nextIso = new Date(baseMs + addDays * 86400000).toISOString();
            try {
                await updateLicense(tenant, tenant.license.plan_code, nextIso, tenant.license.grace_period_days, false);
            } catch (err) {
                toastError(err.message);
            }
        });
    });

    container.querySelectorAll('[data-toggle-revoke]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const tenant = tenants.find((t) => t.id === btn.dataset.toggleRevoke);
            if (!tenant) return;
            const revoke = btn.dataset.revoked === '1';

            if (revoke) {
                const confirmed = await confirmAction({
                    title: `¿Revocar licencia de "${tenant.business_name}"?`,
                    text: 'El comercio será bloqueado inmediatamente (HTTP 402) hasta que reactives o renueves su licencia.',
                    confirmText: 'Sí, revocar licencia',
                    variant: 'danger',
                });
                if (!confirmed) return;
            }

            try {
                await updateLicense(tenant, tenant.license.plan_code, tenant.license.expires_at, tenant.license.grace_period_days, revoke);
            } catch (err) {
                toastError(err.message);
            }
        });
    });

    container.querySelectorAll('[data-custom-lic]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const tenant = tenants.find((t) => t.id === btn.dataset.customLic);
            if (tenant) openLicenseModal(tenant);
        });
    });
}
