import { escapeHtml, store } from '../../store.js';
import { confirmAction, toastError, toastSuccess } from '../../ui/alerts.js';
import { closeModal, openFormModal, openViewModal } from '../../ui/modal.js';

export async function renderSuperAdminTenants(container, api, navigate) {
    let statusFilter = 'ALL';
    let searchQuery = '';
    let tenantsCache = [];

    async function load() {
        container.innerHTML = '<div class="muted">Cargando comercios registrados...</div>';
        const res = await api.request('GET', '/api/v1/tenants');
        tenantsCache = res.data || [];
        render();
    }

    function statusBadge(status) {
        if (status === 'ACTIVE') return '<span class="badge badge-ok">Activo</span>';
        if (status === 'TRIAL') return '<span class="badge badge-warn">En prueba</span>';
        return '<span class="badge badge-danger">Suspendido</span>';
    }

    function openCreateTenantModal() {
        const nextYear = new Date(Date.now() + 365 * 86400000).toISOString().slice(0, 10);
        openFormModal({
            title: 'Nuevo comercio y administrador inicial',
            subtitle: 'Crea el tenant, asigna su licencia y genera su cuenta de Administrador en un solo paso.',
            size: 'lg',
            submitText: 'Crear comercio',
            bodyHtml: `
                <div class="form-grid">
                    <div class="field"><label for="nt-bname">Nombre comercial</label><input type="text" id="nt-bname" class="input" required placeholder="Ej. Bodegón del Este"></div>
                    <div class="field"><label for="nt-legal">Razón social</label><input type="text" id="nt-legal" class="input" required placeholder="Ej. Inversiones del Este C.A."></div>
                    <div class="field"><label for="nt-rif">RIF venezolano</label><input type="text" id="nt-rif" class="input" required placeholder="J-40111222-3"></div>
                    <div class="field"><label for="nt-phone">Teléfono</label><input type="text" id="nt-phone" class="input" required placeholder="04141234567"></div>
                    <div class="field span-2"><label for="nt-addr">Dirección fiscal</label><input type="text" id="nt-addr" class="input" required placeholder="Av. Principal, Caracas"></div>
                    <div class="field">
                        <label for="nt-plan">Plan de licencia</label>
                        <select id="nt-plan" class="input">
                            <option value="PRO_ANNUAL">PRO_ANNUAL</option>
                            <option value="PRO_MONTHLY">PRO_MONTHLY</option>
                            <option value="TRIAL_15D">TRIAL_15D</option>
                        </select>
                    </div>
                    <div class="field"><label for="nt-exp">Vencimiento de licencia</label><input type="date" id="nt-exp" class="input" value="${nextYear}" required></div>
                    <div class="field"><label for="nt-admin-name">Nombre del Admin</label><input type="text" id="nt-admin-name" class="input" required placeholder="Nombre completo"></div>
                    <div class="field"><label for="nt-admin-email">Correo del Admin</label><input type="email" id="nt-admin-email" class="input" required placeholder="admin@comercio.ve"></div>
                    <div class="field span-2"><label for="nt-admin-pass">Contraseña inicial del Admin</label><input type="password" id="nt-admin-pass" class="input" required minlength="6" placeholder="Mínimo 6 caracteres"></div>
                </div>
            `,
            onSubmit: async (form) => {
                await api.request('POST', '/api/v1/tenants', {
                    business_name: form.querySelector('#nt-bname').value.trim(),
                    legal_name: form.querySelector('#nt-legal').value.trim(),
                    rif: form.querySelector('#nt-rif').value.trim(),
                    phone: form.querySelector('#nt-phone').value.trim(),
                    fiscal_address: form.querySelector('#nt-addr').value.trim(),
                    license_plan_code: form.querySelector('#nt-plan').value,
                    license_expires_at: `${form.querySelector('#nt-exp').value}T23:59:59+00:00`,
                    admin_full_name: form.querySelector('#nt-admin-name').value.trim(),
                    admin_email: form.querySelector('#nt-admin-email').value.trim(),
                    admin_password: form.querySelector('#nt-admin-pass').value,
                });
                toastSuccess('Comercio y administrador inicial creados.');
                await load();
            },
        });
    }

    function openEditTenantModal(tenant) {
        openFormModal({
            title: `Editar comercio — ${tenant.business_name}`,
            subtitle: `ID: ${tenant.id}`,
            size: 'md',
            submitText: 'Guardar cambios',
            bodyHtml: `
                <div class="form-grid">
                    <div class="field span-2"><label for="et-bname">Nombre comercial</label><input type="text" id="et-bname" class="input" required value="${escapeHtml(tenant.business_name)}"></div>
                    <div class="field span-2"><label for="et-legal">Razón social</label><input type="text" id="et-legal" class="input" required value="${escapeHtml(tenant.fiscal_data.legal_name)}"></div>
                    <div class="field"><label for="et-rif">RIF</label><input type="text" id="et-rif" class="input" required value="${escapeHtml(tenant.fiscal_data.rif)}"></div>
                    <div class="field"><label for="et-phone">Teléfono</label><input type="text" id="et-phone" class="input" required value="${escapeHtml(tenant.fiscal_data.phone)}"></div>
                    <div class="field span-2"><label for="et-addr">Dirección fiscal</label><input type="text" id="et-addr" class="input" required value="${escapeHtml(tenant.fiscal_data.fiscal_address)}"></div>
                </div>
            `,
            onSubmit: async (form) => {
                await api.request('PUT', `/api/v1/tenants/${tenant.id}`, {
                    business_name: form.querySelector('#et-bname').value.trim(),
                    legal_name: form.querySelector('#et-legal').value.trim(),
                    rif: form.querySelector('#et-rif').value.trim(),
                    phone: form.querySelector('#et-phone').value.trim(),
                    fiscal_address: form.querySelector('#et-addr').value.trim(),
                });
                toastSuccess('Datos del comercio actualizados.');
                await load();
            },
        });
    }

    async function openTenantDetailModal(tenantId) {
        try {
            const res = await api.request('GET', `/api/v1/tenants/${tenantId}`);
            const { tenant, users } = res.data;
            openViewModal({
                title: tenant.business_name,
                subtitle: `${tenant.fiscal_data.legal_name} · RIF ${tenant.fiscal_data.rif}`,
                size: 'lg',
                bodyHtml: `
                    <div class="grid-2" style="margin-bottom:14px;">
                        <div class="card">
                            <div class="muted small">Estado y Licencia</div>
                            <div class="row" style="margin-top:6px;">
                                ${statusBadge(tenant.status)}
                                <span class="badge">${escapeHtml(tenant.license.plan_code)} · ${escapeHtml(tenant.license.status)}</span>
                            </div>
                            <div class="muted small" style="margin-top:6px;">Vencimiento: ${escapeHtml(tenant.license.expires_at.slice(0, 10))}</div>
                        </div>
                        <div class="card">
                            <div class="muted small">Contacto fiscal</div>
                            <div style="margin-top:6px;">${escapeHtml(tenant.fiscal_data.fiscal_address)}</div>
                            <div class="muted small" style="margin-top:4px;">Tel: ${escapeHtml(tenant.fiscal_data.phone)}</div>
                        </div>
                    </div>
                    <h3 style="margin:0 0 8px;">Usuarios registrados (${users.length})</h3>
                    <div class="table-wrap">
                        <table>
                            <thead><tr><th>Nombre</th><th>Correo</th><th>Rol</th><th>Estado</th></tr></thead>
                            <tbody>
                                ${users.map((u) => `
                                    <tr>
                                        <td><strong>${escapeHtml(u.full_name)}</strong></td>
                                        <td class="muted">${escapeHtml(u.email)}</td>
                                        <td><span class="badge">${escapeHtml(u.role)}</span></td>
                                        <td><span class="badge ${u.active ? 'badge-ok' : 'badge-danger'}">${u.active ? 'Activo' : 'Inactivo'}</span></td>
                                    </tr>
                                `).join('')}
                            </tbody>
                        </table>
                    </div>
                `,
                footerHtml: `
                    <button type="button" class="btn btn-secondary" id="modal-go-users">Gestionar usuarios</button>
                    <button type="button" class="btn btn-primary" id="modal-go-licenses">Ir a Licencias</button>
                `,
                onMount: (backdrop) => {
                    backdrop.querySelector('#modal-go-users')?.addEventListener('click', () => {
                        store.pendingUsersTenantFilter = tenant.id;
                        closeModal();
                        navigate('/superadmin/usuarios');
                    });
                    backdrop.querySelector('#modal-go-licenses')?.addEventListener('click', () => {
                        closeModal();
                        navigate('/superadmin/licencias');
                    });
                },
            });
        } catch (err) {
            toastError(err.message);
        }
    }

    function render() {
        const filtered = tenantsCache.filter((t) => {
            if (statusFilter !== 'ALL' && t.status !== statusFilter) return false;
            if (searchQuery) {
                const hay = `${t.business_name} ${t.fiscal_data.rif} ${t.fiscal_data.legal_name}`.toLowerCase();
                if (!hay.includes(searchQuery.toLowerCase())) return false;
            }
            return true;
        });

        container.innerHTML = `
            <div class="module-header">
                <div>
                    <h2>Comercios / Tenants</h2>
                    <p class="module-subtitle">Administración global de comercios, alta de administradores iniciales y control de estado operativo.</p>
                </div>
                <button type="button" id="sa-open-new-tenant" class="btn btn-primary">+ Nuevo comercio</button>
            </div>

            <div class="card">
                <div class="row-between" style="margin-bottom:12px;">
                    <input type="search" id="sa-tenant-search" class="input" style="max-width:300px;" placeholder="Buscar por nombre comercial o RIF..." value="${escapeHtml(searchQuery)}">
                    <div class="row wrap">
                        ${['ALL', 'ACTIVE', 'TRIAL', 'SUSPENDED'].map((st) => `
                            <button type="button" class="btn ${statusFilter === st ? 'btn-primary' : 'btn-secondary'} btn-sm" data-filter-st="${st}">
                                ${st === 'ALL' ? 'Todos' : (st === 'ACTIVE' ? 'Activos' : (st === 'TRIAL' ? 'En prueba' : 'Suspendidos'))}
                            </button>
                        `).join('')}
                    </div>
                </div>

                ${filtered.length === 0
                    ? '<p class="muted small" style="padding:18px 0;text-align:center;">No hay comercios que coincidan con el filtro actual.</p>'
                    : `<div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Comercio</th>
                                    <th>RIF</th>
                                    <th>Estado</th>
                                    <th>Licencia</th>
                                    <th>Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${filtered.map((t) => `
                                    <tr>
                                        <td>
                                            <strong>${escapeHtml(t.business_name)}</strong>
                                            <div class="muted small">${escapeHtml(t.fiscal_data.legal_name)}</div>
                                        </td>
                                        <td>${escapeHtml(t.fiscal_data.rif)}</td>
                                        <td>${statusBadge(t.status)}</td>
                                        <td>
                                            <span class="badge ${t.license.status === 'ACTIVE' ? 'badge-ok' : (t.license.status === 'GRACE_PERIOD' ? 'badge-warn' : 'badge-danger')}">${escapeHtml(t.license.plan_code)} · ${escapeHtml(t.license.status)}</span>
                                            <div class="muted small">Vence: ${escapeHtml(t.license.expires_at.slice(0, 10))}</div>
                                        </td>
                                        <td>
                                            <div class="row wrap">
                                                <button type="button" class="btn btn-secondary btn-sm" data-detail="${escapeHtml(t.id)}">Detalle</button>
                                                <button type="button" class="btn btn-ghost btn-sm" data-edit="${escapeHtml(t.id)}">Editar</button>
                                                ${t.status !== 'ACTIVE' ? `<button type="button" class="btn btn-primary btn-sm" data-set-st="${escapeHtml(t.id)}" data-st="ACTIVE">Activar</button>` : ''}
                                                ${t.status !== 'TRIAL' ? `<button type="button" class="btn btn-secondary btn-sm" data-set-st="${escapeHtml(t.id)}" data-st="TRIAL">Prueba</button>` : ''}
                                                ${t.status !== 'SUSPENDED' ? `<button type="button" class="btn btn-danger btn-sm" data-set-st="${escapeHtml(t.id)}" data-st="SUSPENDED">Suspender</button>` : ''}
                                            </div>
                                        </td>
                                    </tr>
                                `).join('')}
                            </tbody>
                        </table>
                    </div>`
                }
            </div>
        `;

        document.getElementById('sa-open-new-tenant')?.addEventListener('click', openCreateTenantModal);

        document.getElementById('sa-tenant-search')?.addEventListener('input', (e) => {
            searchQuery = e.target.value;
            render();
        });

        container.querySelectorAll('[data-filter-st]').forEach((btn) => {
            btn.addEventListener('click', () => {
                statusFilter = btn.dataset.filterSt;
                render();
            });
        });

        container.querySelectorAll('[data-set-st]').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const tenant = tenantsCache.find((item) => item.id === btn.dataset.setSt);
                const targetStatus = btn.dataset.st;
                if (!tenant) return;

                if (targetStatus === 'SUSPENDED') {
                    const ok = await confirmAction({
                        title: `¿Suspender "${tenant.business_name}"?`,
                        text: 'Sus usuarios no podrán operar el POS ni acceder al inventario mientras permanezca suspendido.',
                        confirmText: 'Sí, suspender',
                        variant: 'danger',
                    });
                    if (!ok) return;
                }

                try {
                    await api.request('PATCH', `/api/v1/tenants/${tenant.id}/status`, {
                        status: targetStatus,
                        reason: `Cambio a ${targetStatus} desde Panel SuperAdmin`,
                    });
                    toastSuccess(`Estado de "${tenant.business_name}" actualizado a ${targetStatus}.`);
                    await load();
                } catch (err) {
                    toastError(err.message);
                }
            });
        });

        container.querySelectorAll('[data-edit]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const t = tenantsCache.find((item) => item.id === btn.dataset.edit);
                if (t) openEditTenantModal(t);
            });
        });

        container.querySelectorAll('[data-detail]').forEach((btn) => {
            btn.addEventListener('click', () => openTenantDetailModal(btn.dataset.detail));
        });
    }

    await load();
}
