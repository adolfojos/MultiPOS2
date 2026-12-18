import { escapeHtml, store } from '../store.js';
import { confirmAction, toastError, toastSuccess, toastWarning } from '../ui/alerts.js';
import { openFormModal } from '../ui/modal.js';

function formatDateTime(iso) {
    if (!iso) return 'Nunca';
    return iso.slice(0, 16).replace('T', ' ');
}

function validatePasswordClient(pwd, isRequired) {
    if (!pwd && !isRequired) return null;
    if (pwd.length < 8) return 'La contraseña debe tener al menos 8 caracteres.';
    if (!/[A-Za-z]/.test(pwd) || !/\d/.test(pwd)) {
        return 'La contraseña debe incluir al menos una letra y un número.';
    }
    return null;
}

export async function renderUsers(container, api, { scope = 'tenant' } = {}) {
    const isPlatform = scope === 'platform';
    const baseEndpoint = isPlatform ? '/api/v1/platform/users' : '/api/v1/tenant/users';
    const currentUserId = store.user?.id || '';

    let filters = {
        q: '',
        role: '',
        status: 'all',
        tenant_id: isPlatform && store.pendingUsersTenantFilter ? store.pendingUsersTenantFilter : '',
    };
    if (isPlatform && store.pendingUsersTenantFilter) {
        store.pendingUsersTenantFilter = null;
    }

    let users = [];
    let tenants = [];
    let summary = {
        total: 0,
        active: 0,
        inactive: 0,
        super_admins: 0,
        tenant_admins: 0,
        sellers: 0,
    };

    if (isPlatform) {
        try {
            const tRes = await api.request('GET', '/api/v1/tenants');
            tenants = tRes.data || [];
        } catch {
            tenants = [];
        }
    }

    async function load() {
        container.innerHTML = '<div class="muted">Cargando usuarios...</div>';
        const params = new URLSearchParams();
        if (filters.q) params.set('q', filters.q);
        if (filters.role) params.set('role', filters.role);
        if (filters.status && filters.status !== 'all') params.set('status', filters.status);
        if (isPlatform && filters.tenant_id) params.set('tenant_id', filters.tenant_id);

        const suffix = params.toString() ? `?${params.toString()}` : '';
        const res = await api.request('GET', `${baseEndpoint}${suffix}`);
        users = res.data || [];
        summary = res.meta?.summary || summary;
        render();
    }

    function roleBadge(role, label) {
        const text = label || role;
        if (role === 'SUPER_ADMIN') return `<span class="badge badge-role-super">${escapeHtml(text)}</span>`;
        if (role === 'TENANT_ADMIN') return `<span class="badge badge-role-admin">${escapeHtml(text)}</span>`;
        return `<span class="badge">${escapeHtml(text)}</span>`;
    }

    function openUserModal(existing = null) {
        const isEdit = Boolean(existing);
        const isSelf = isEdit && existing.id === currentUserId;
        const availableRoles = isPlatform
            ? (isEdit
                ? (existing.tenant_id
                    ? [
                        { value: 'TENANT_ADMIN', label: 'Administrador de comercio' },
                        { value: 'SELLER', label: 'Vendedor / Cajero' },
                    ]
                    : [{ value: 'SUPER_ADMIN', label: 'Super Administrador' }])
                : [
                    { value: 'TENANT_ADMIN', label: 'Administrador de comercio' },
                    { value: 'SELLER', label: 'Vendedor / Cajero' },
                    { value: 'SUPER_ADMIN', label: 'Super Administrador (Plataforma)' },
                ])
            : [
                { value: 'SELLER', label: 'Vendedor / Cajero' },
                { value: 'TENANT_ADMIN', label: 'Administrador de comercio' },
            ];

        const initialRole = existing ? existing.role : availableRoles[0].value;

        openFormModal({
            title: isEdit ? `Editar usuario — ${existing.full_name}` : 'Nuevo usuario',
            subtitle: isEdit
                ? (isSelf
                    ? 'Editando tu propia cuenta (rol y estado protegidos por seguridad).'
                    : 'Actualiza datos, rol, estado o restablece la contraseña de acceso.')
                : (isPlatform
                    ? 'Crea cuentas de plataforma (SuperAdmin) o de cualquier comercio registrado.'
                    : 'Registra un Administrador o Vendedor con acceso exclusivo a este comercio.'),
            size: 'md',
            submitText: isEdit ? 'Guardar cambios' : 'Crear usuario',
            bodyHtml: `
                <div class="form-grid">
                    <div class="field span-2">
                        <label for="usr-name">Nombre completo</label>
                        <input type="text" id="usr-name" class="input" required maxlength="150" value="${escapeHtml(existing?.full_name || '')}" placeholder="Ej. María Fernanda Gómez">
                    </div>
                    <div class="field span-2">
                        <label for="usr-email">Correo electrónico (usuario de acceso)</label>
                        <input type="email" id="usr-email" class="input" required maxlength="180" value="${escapeHtml(existing?.email || '')}" placeholder="usuario@comercio.ve">
                    </div>
                    <div class="field ${isPlatform && !isEdit ? '' : 'span-2'}">
                        <label for="usr-role">Rol y permisos</label>
                        <select id="usr-role" class="input" ${isSelf ? 'disabled' : ''}>
                            ${availableRoles.map((r) => `<option value="${r.value}" ${initialRole === r.value ? 'selected' : ''}>${escapeHtml(r.label)}</option>`).join('')}
                        </select>
                    </div>
                    ${isPlatform && !isEdit ? `
                        <div class="field" id="usr-tenant-field">
                            <label for="usr-tenant">Comercio asignado</label>
                            <select id="usr-tenant" class="input">
                                <option value="">Seleccione un comercio...</option>
                                ${tenants.map((t) => `<option value="${escapeHtml(t.id)}" ${filters.tenant_id === t.id ? 'selected' : ''}>${escapeHtml(t.business_name)}</option>`).join('')}
                            </select>
                        </div>
                    ` : ''}
                    <div class="field span-2">
                        <label for="usr-password">${isEdit ? 'Nueva contraseña (opcional — dejar vacía para mantener la actual)' : 'Contraseña de acceso'}</label>
                        <input type="password" id="usr-password" class="input" ${isEdit ? '' : 'required'} minlength="8" autocomplete="new-password" placeholder="${isEdit ? 'Dejar vacío para no cambiar' : 'Mínimo 8 caracteres, letras y números'}">
                        <span class="muted small">Requisitos: mínimo 8 caracteres, al menos 1 letra y 1 número.</span>
                    </div>
                    ${isEdit && !isSelf ? `
                        <div class="field span-2">
                            <label class="row" style="gap:8px;cursor:pointer;">
                                <input type="checkbox" id="usr-active" ${existing.active ? 'checked' : ''}>
                                <span>Usuario activo (puede iniciar sesión y operar en el sistema)</span>
                            </label>
                        </div>
                    ` : ''}
                </div>
            `,
            onMount: (backdrop) => {
                if (isPlatform && !isEdit) {
                    const roleSel = backdrop.querySelector('#usr-role');
                    const tenantField = backdrop.querySelector('#usr-tenant-field');
                    const tenantSel = backdrop.querySelector('#usr-tenant');
                    const syncTenantVisibility = () => {
                        const isSuper = roleSel.value === 'SUPER_ADMIN';
                        tenantField.classList.toggle('hidden', isSuper);
                        tenantSel.required = !isSuper;
                    };
                    roleSel.addEventListener('change', syncTenantVisibility);
                    syncTenantVisibility();
                }
            },
            onSubmit: async (form) => {
                const fullName = form.querySelector('#usr-name').value.trim();
                const email = form.querySelector('#usr-email').value.trim();
                const role = isSelf ? existing.role : form.querySelector('#usr-role').value;
                const password = form.querySelector('#usr-password').value;

                const pwdErr = validatePasswordClient(password, !isEdit);
                if (pwdErr) {
                    throw new Error(pwdErr);
                }

                if (isEdit) {
                    const activeBox = form.querySelector('#usr-active');
                    const payload = {
                        full_name: fullName,
                        email,
                        role,
                    };
                    if (activeBox) {
                        payload.active = activeBox.checked;
                    }
                    if (password) {
                        payload.password = password;
                    }
                    const updated = await api.request('PUT', `${baseEndpoint}/${existing.id}`, payload);
                    if (isSelf && updated.data?.full_name) {
                        store.user = { ...store.user, full_name: updated.data.full_name, email: updated.data.email };
                        const nameLabel = document.getElementById('user-name-label');
                        if (nameLabel) nameLabel.textContent = updated.data.full_name;
                    }
                    toastSuccess(`Usuario "${fullName}" actualizado.`);
                } else {
                    const payload = {
                        full_name: fullName,
                        email,
                        role,
                        password,
                    };
                    if (isPlatform && role !== 'SUPER_ADMIN') {
                        const tenantId = form.querySelector('#usr-tenant')?.value || '';
                        if (!tenantId) {
                            throw new Error('Debes seleccionar un comercio para este usuario.');
                        }
                        payload.tenant_id = tenantId;
                    }
                    await api.request('POST', baseEndpoint, payload);
                    toastSuccess(`Usuario "${fullName}" creado correctamente.`);
                }

                await load();
            },
        });
    }

    async function handleToggleStatus(user, btnEl) {
        const nextActive = !user.active;
        const confirmed = await confirmAction({
            title: nextActive ? `¿Activar a ${user.full_name}?` : `¿Desactivar a ${user.full_name}?`,
            text: nextActive
                ? 'El usuario podrá iniciar sesión nuevamente con sus credenciales.'
                : 'Se revocará su acceso de inmediato y cualquier sesión activa será rechazada.',
            confirmText: nextActive ? 'Sí, activar' : 'Sí, desactivar',
            variant: nextActive ? 'primary' : 'warning',
        });
        if (!confirmed) return;

        const prevText = btnEl.textContent;
        btnEl.disabled = true;
        btnEl.textContent = 'Procesando...';
        try {
            await api.request('PATCH', `${baseEndpoint}/${user.id}/status`, { active: nextActive });
            toastSuccess(nextActive ? `Usuario "${user.full_name}" activado.` : `Usuario "${user.full_name}" desactivado.`);
            await load();
        } catch (err) {
            btnEl.disabled = false;
            btnEl.textContent = prevText;
            toastError(err.message);
        }
    }

    async function handleDeleteUser(user, btnEl) {
        const confirmed = await confirmAction({
            title: `¿Dar de baja a ${user.full_name}?`,
            text: 'Si el usuario no tiene historial de ventas o auditoría será eliminado permanentemente; si tiene operaciones registradas, quedará desactivado para conservar la integridad contable.',
            confirmText: 'Sí, dar de baja',
            variant: 'danger',
        });
        if (!confirmed) return;

        const prevText = btnEl.textContent;
        btnEl.disabled = true;
        btnEl.textContent = 'Procesando...';
        try {
            const res = await api.request('DELETE', `${baseEndpoint}/${user.id}`);
            if (res.data?.mode === 'DEACTIVATED') {
                toastWarning(res.data.message);
            } else {
                toastSuccess(res.data?.message || `Usuario "${user.full_name}" eliminado.`);
            }
            await load();
        } catch (err) {
            btnEl.disabled = false;
            btnEl.textContent = prevText;
            toastError(err.message);
        }
    }

    function render() {
        const hasFilters = Boolean(filters.q || filters.role || filters.status !== 'all' || (isPlatform && filters.tenant_id));

        const roleFilterOptions = isPlatform
            ? [
                ['', 'Todos los roles'],
                ['SUPER_ADMIN', 'Super Admin'],
                ['TENANT_ADMIN', 'Administradores'],
                ['SELLER', 'Vendedores'],
            ]
            : [
                ['', 'Todos los roles'],
                ['TENANT_ADMIN', 'Administradores'],
                ['SELLER', 'Vendedores'],
            ];

        container.innerHTML = `
            <div class="module-header">
                <div>
                    <h2>${isPlatform ? 'Usuarios de la Plataforma' : 'Usuarios del Comercio'}</h2>
                    <p class="module-subtitle">${isPlatform
                        ? 'Control global de cuentas Super Administrador, Administradores de tienda y Vendedores con revocación inmediata de sesión.'
                        : 'Administra los accesos de administradores y vendedores de tu comercio con aislamiento estricto.'
                    }</p>
                </div>
                <div class="row">
                    ${hasFilters ? '<button type="button" id="usr-clear-filters" class="btn btn-ghost">Limpiar filtros</button>' : ''}
                    <button type="button" id="usr-refresh-btn" class="btn btn-secondary">Actualizar</button>
                    <button type="button" id="usr-new-btn" class="btn btn-primary">+ Nuevo usuario</button>
                </div>
            </div>

            <!-- KPIs resumen -->
            <div class="grid-4" style="margin-bottom:14px;">
                <div class="kpi-card">
                    <div class="kpi-label">Total usuarios</div>
                    <div class="kpi-value">${summary.total}</div>
                    <div class="muted small">${isPlatform ? `${summary.super_admins} SuperAdmin` : 'Registrados en tienda'}</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Activos</div>
                    <div class="kpi-value" style="color:var(--accent-text);">${summary.active}</div>
                    <div class="muted small">Con acceso habilitado</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Inactivos</div>
                    <div class="kpi-value">${summary.inactive}</div>
                    <div class="muted small">Sesión revocada</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Distribución de roles</div>
                    <div class="kpi-value">${summary.tenant_admins} / ${summary.sellers}</div>
                    <div class="muted small">Admins / Vendedores</div>
                </div>
            </div>

            <!-- Barra de busqueda y filtros -->
            <div class="card" style="margin-bottom:14px;">
                <form id="usr-filter-form" class="user-filter-grid ${isPlatform ? 'has-tenant' : ''}">
                    <div class="field">
                        <label for="uf-q">Buscar usuario</label>
                        <input type="search" id="uf-q" class="input" placeholder="Nombre, correo o rol..." value="${escapeHtml(filters.q)}">
                    </div>
                    ${isPlatform ? `
                        <div class="field">
                            <label for="uf-tenant">Comercio / Alcance</label>
                            <select id="uf-tenant" class="input">
                                <option value="">Todos los alcances</option>
                                <option value="platform" ${filters.tenant_id === 'platform' ? 'selected' : ''}>Plataforma (SuperAdmin)</option>
                                ${tenants.map((t) => `<option value="${escapeHtml(t.id)}" ${filters.tenant_id === t.id ? 'selected' : ''}>${escapeHtml(t.business_name)}</option>`).join('')}
                            </select>
                        </div>
                    ` : ''}
                    <button type="submit" class="btn btn-primary">Buscar</button>
                </form>

                <div class="row-between wrap mt" style="gap:10px;margin-top:10px;">
                    <div class="row wrap" style="gap:6px;">
                        ${roleFilterOptions.map(([val, label]) => `
                            <button type="button" class="btn ${filters.role === val ? 'btn-primary' : 'btn-secondary'} btn-sm" data-u-role="${val}">${label}</button>
                        `).join('')}
                    </div>
                    <div class="row wrap" style="gap:6px;">
                        ${[
                            ['all', 'Todos'],
                            ['active', 'Activos'],
                            ['inactive', 'Inactivos'],
                        ].map(([st, label]) => `
                            <button type="button" class="btn ${filters.status === st ? 'btn-primary' : 'btn-secondary'} btn-sm" data-u-status="${st}">${label}</button>
                        `).join('')}
                    </div>
                </div>
            </div>

            <!-- Listado -->
            <div class="card">
                ${users.length === 0
                    ? `
                        <div class="empty-state-box">
                            <div class="empty-tag-icon" aria-hidden="true">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                            </div>
                            <h3>${hasFilters ? 'No se encontraron usuarios' : 'Aún no hay usuarios registrados'}</h3>
                            <p class="muted small">${hasFilters
                                ? 'Prueba ajustando el texto de búsqueda o limpiando los filtros de rol y estado.'
                                : 'Crea tu primer usuario administrador o vendedor para operar en caja.'
                            }</p>
                            ${hasFilters
                                ? '<button type="button" id="usr-empty-clear" class="btn btn-secondary">Limpiar filtros</button>'
                                : '<button type="button" id="usr-empty-create" class="btn btn-primary">+ Nuevo usuario</button>'
                            }
                        </div>
                    `
                    : `<div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Usuario</th>
                                    <th>Rol</th>
                                    ${isPlatform ? '<th>Comercio / Alcance</th>' : ''}
                                    <th>Estado</th>
                                    <th>Última actividad / Alta</th>
                                    <th>Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${users.map((u) => {
                                    const isSelf = u.id === currentUserId;
                                    const scopeLabel = u.tenant_id ? (u.tenant_name || u.tenant_id) : 'Plataforma Global';
                                    return `
                                        <tr class="${u.active ? '' : 'row-inactive'}">
                                            <td>
                                                <div class="row" style="gap:6px;">
                                                    <strong>${escapeHtml(u.full_name)}</strong>
                                                    ${isSelf ? '<span class="badge badge-ok">Tú</span>' : ''}
                                                </div>
                                                <div class="muted small">${escapeHtml(u.email)}</div>
                                            </td>
                                            <td>${roleBadge(u.role, u.role_label)}</td>
                                            ${isPlatform ? `<td class="muted">${escapeHtml(scopeLabel)}</td>` : ''}
                                            <td>
                                                <span class="badge ${u.active ? 'badge-ok' : 'badge-danger'}">${u.active ? 'Activo' : 'Inactivo'}</span>
                                            </td>
                                            <td>
                                                <div class="small">${escapeHtml(formatDateTime(u.last_login_at))}</div>
                                                <div class="muted small">Alta: ${escapeHtml((u.created_at || '').slice(0, 10))}</div>
                                            </td>
                                            <td>
                                                <div class="row wrap">
                                                    <button type="button" class="btn btn-secondary btn-sm" data-u-edit="${escapeHtml(u.id)}">Editar</button>
                                                    <button type="button" class="btn ${u.active ? 'btn-ghost' : 'btn-primary'} btn-sm" data-u-toggle="${escapeHtml(u.id)}" ${isSelf ? 'disabled title="No puedes desactivar tu propia cuenta"' : ''}>
                                                        ${u.active ? 'Desactivar' : 'Activar'}
                                                    </button>
                                                    <button type="button" class="btn btn-danger btn-sm" data-u-delete="${escapeHtml(u.id)}" ${isSelf ? 'disabled title="No puedes eliminar tu propia cuenta"' : ''}>
                                                        Eliminar
                                                    </button>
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

        document.getElementById('usr-refresh-btn')?.addEventListener('click', load);
        document.getElementById('usr-new-btn')?.addEventListener('click', () => openUserModal(null));
        document.getElementById('usr-empty-create')?.addEventListener('click', () => openUserModal(null));

        const resetFilters = () => {
            filters = { q: '', role: '', status: 'all', tenant_id: '' };
            load();
        };
        document.getElementById('usr-clear-filters')?.addEventListener('click', resetFilters);
        document.getElementById('usr-empty-clear')?.addEventListener('click', resetFilters);

        document.getElementById('usr-filter-form')?.addEventListener('submit', (e) => {
            e.preventDefault();
            filters.q = document.getElementById('uf-q').value.trim();
            if (isPlatform) {
                filters.tenant_id = document.getElementById('uf-tenant')?.value || '';
            }
            load();
        });

        document.getElementById('uf-tenant')?.addEventListener('change', (e) => {
            filters.tenant_id = e.target.value;
            load();
        });

        container.querySelectorAll('[data-u-role]').forEach((btn) => {
            btn.addEventListener('click', () => {
                filters.role = btn.dataset.uRole;
                load();
            });
        });

        container.querySelectorAll('[data-u-status]').forEach((btn) => {
            btn.addEventListener('click', () => {
                filters.status = btn.dataset.uStatus;
                load();
            });
        });

        container.querySelectorAll('[data-u-edit]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const u = users.find((item) => item.id === btn.dataset.uEdit);
                if (u) openUserModal(u);
            });
        });

        container.querySelectorAll('[data-u-toggle]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const u = users.find((item) => item.id === btn.dataset.uToggle);
                if (u) handleToggleStatus(u, btn);
            });
        });

        container.querySelectorAll('[data-u-delete]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const u = users.find((item) => item.id === btn.dataset.uDelete);
                if (u) handleDeleteUser(u, btn);
            });
        });
    }

    await load();
}
