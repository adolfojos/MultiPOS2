import { ApiClient } from './api-client.js';
import { escapeHtml, formatRateVe, store } from './store.js';
import { toastError, toastInfo, toastSuccess } from './ui/alerts.js';
import { openFormModal } from './ui/modal.js';
import { createPosModule } from './modules/pos.js';
import { renderDashboard } from './modules/dashboard.js';
import { renderHistory } from './modules/history.js';
import { renderCatalog } from './modules/catalog.js';
import { renderInventory } from './modules/inventory.js';
import { renderContacts } from './modules/contacts.js';
import { renderFinances } from './modules/finances.js';
import { renderReports } from './modules/reports.js';
import { renderSettings } from './modules/settings.js';
import { renderUsers } from './modules/users.js';
import { renderSuperAdminOverview } from './modules/superadmin/overview.js';
import { renderSuperAdminTenants } from './modules/superadmin/tenants.js';
import { renderSuperAdminLicenses } from './modules/superadmin/licenses.js';
import { renderSuperAdminMasterCatalog } from './modules/superadmin/master-catalog.js';
import { renderSuperAdminExchangeRate } from './modules/superadmin/exchange-rate.js';
import { renderSuperAdminAudit } from './modules/superadmin/audit.js';

const api = new ApiClient();

const els = {
    loginView: document.getElementById('login-view'),
    appShell: document.getElementById('app-shell'),
    loginForm: document.getElementById('login-form'),
    loginError: document.getElementById('login-error'),
    tenantTitle: document.getElementById('tenant-title'),
    ratePillBtn: document.getElementById('rate-pill-btn'),
    rateValueText: document.getElementById('rate-value-text'),
    rateSourceTag: document.getElementById('rate-source-tag'),
    notifBtn: document.getElementById('notif-btn'),
    notifDot: document.getElementById('notif-dot'),
    notifPopover: document.getElementById('notif-popover'),
    feedbackBtn: document.getElementById('feedback-btn'),
    userProfileBtn: document.getElementById('user-profile-btn'),
    userNameLabel: document.getElementById('user-name-label'),
    sidebar: document.getElementById('sidebar'),
    tenantNav: document.getElementById('tenant-nav'),
    navTenantUsers: document.getElementById('nav-tenant-users'),
    superAdminNav: document.getElementById('superadmin-nav'),
    sidebarSettingsBtn: document.getElementById('sidebar-settings-btn'),
    mobileMenuBtn: document.getElementById('mobile-menu-btn'),
    ventasGroupBtn: document.getElementById('ventas-group-btn'),
    ventasSubmenu: document.getElementById('ventas-submenu'),
    workspaceGrid: document.getElementById('workspace-grid'),
    viewPos: document.getElementById('view-pos'),
    viewDynamic: document.getElementById('view-dynamic'),
    dynamicContent: document.getElementById('dynamic-view-content'),
    accountPanel: document.getElementById('account-panel'),
    posSettingsBtn: document.getElementById('pos-settings-btn'),
    posSettingsPopover: document.getElementById('pos-settings-popover'),
    logoutBtn: document.getElementById('logout-btn'),
};

function applyTheme(dark) {
    document.documentElement.setAttribute('data-theme', dark ? 'dark' : 'light');
    localStorage.setItem('multipos2_dark', dark ? '1' : '0');
    const metaTheme = document.querySelector('meta[name="theme-color"]');
    if (metaTheme) {
        metaTheme.setAttribute('content', dark ? '#111111' : '#efefef');
    }
}

function toggleTheme() {
    const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
    applyTheme(!isDark);
    toastInfo(!isDark ? 'Modo oscuro neutro activado' : 'Modo claro activado');
}

applyTheme(localStorage.getItem('multipos2_dark') !== '0');

let posModule = null;

async function refreshRate() {
    try {
        const res = await api.request('GET', '/api/v1/exchange-rate/current');
        store.rateStr = res.data.rate;
        store.rateSource = res.data.is_tenant_manual_override ? 'MANUAL' : 'BCV';
        els.rateValueText.textContent = formatRateVe(res.data.rate);
        els.rateSourceTag.textContent = store.rateSource;
    } catch {
        els.rateValueText.textContent = 'Bs --,----';
        els.rateSourceTag.textContent = 'BCV';
    }
}

async function refreshNotifications() {
    if (store.user?.role === 'SUPER_ADMIN') {
        try {
            const ov = (await api.request('GET', '/api/v1/platform/overview')).data;
            const items = [];
            if (ov.licenses.expired_or_revoked > 0) {
                items.push({ type: 'danger', title: `${ov.licenses.expired_or_revoked} licencia(s) vencida(s)/revocada(s)`, detail: 'Requiere revisión en Licencias', route: '/superadmin/licencias' });
            }
            if (ov.licenses.expiring_soon > 0) {
                items.push({ type: 'warn', title: `${ov.licenses.expiring_soon} licencia(s) por vencer`, detail: 'Próximos 15 días o período de gracia', route: '/superadmin/licencias' });
            }
            if (ov.master_catalog.pending > 0) {
                items.push({ type: 'warn', title: `${ov.master_catalog.pending} producto(s) pendiente(s) de curación`, detail: 'Revisar en Catálogo Maestro Global', route: '/superadmin/catalogo-maestro' });
            }
            store.notifications = items;
            els.notifDot.classList.toggle('hidden', items.length === 0);
        } catch {
            store.notifications = [];
        }
        return;
    }

    if (!store.tenant) return;
    try {
        const [lowRes, overdueRes] = await Promise.all([
            api.request('GET', '/api/v1/inventory/low-stock'),
            api.request('GET', '/api/v1/credits?status=OVERDUE'),
        ]);
        const items = [];
        for (const p of (lowRes.data || [])) {
            items.push({ type: 'warn', title: `Stock bajo: ${p.name}`, detail: `Quedan ${p.stock_quantity} (mín. ${p.min_stock_quantity})`, route: '/inventario' });
        }
        for (const c of (overdueRes.data || [])) {
            items.push({ type: 'danger', title: 'Crédito vencido', detail: `Saldo pendiente USD ${c.balance.usd}`, route: '/finanzas' });
        }
        store.notifications = items;
        els.notifDot.classList.toggle('hidden', items.length === 0);
    } catch {
        store.notifications = [];
    }
}

function renderNotifPopover() {
    if (store.notifications.length === 0) {
        els.notifPopover.innerHTML = '<strong>Notificaciones</strong><p class="muted small" style="margin:8px 0 0;">Sin alertas pendientes por ahora.</p>';
        return;
    }
    els.notifPopover.innerHTML = `
        <div class="row-between" style="margin-bottom:8px;">
            <strong>Alertas (${store.notifications.length})</strong>
        </div>
        <div class="stack">
            ${store.notifications.map((n) => `
                <button type="button" class="btn btn-secondary btn-full" style="height:auto;padding:8px 10px;justify-content:flex-start;text-align:left;" data-notif-route="${n.route}">
                    <div>
                        <div style="font-weight:600;">${escapeHtml(n.title)}</div>
                        <div class="muted small">${escapeHtml(n.detail)}</div>
                    </div>
                </button>
            `).join('')}
        </div>
    `;
    els.notifPopover.querySelectorAll('[data-notif-route]').forEach((b) => {
        b.addEventListener('click', () => {
            els.notifPopover.classList.add('hidden');
            navigate(b.dataset.notifRoute);
        });
    });
}

async function navigate(route, updateHash = true) {
    const isSuperAdmin = store.user?.role === 'SUPER_ADMIN';
    const isTenantAdmin = store.user?.role === 'TENANT_ADMIN';
    const superRoutes = [
        '/superadmin/resumen',
        '/superadmin/comercios',
        '/superadmin/usuarios',
        '/superadmin/licencias',
        '/superadmin/catalogo-maestro',
        '/superadmin/tasa-bcv',
        '/superadmin/auditoria',
    ];
    const tenantRoutes = [
        '/inicio',
        '/ventas/vender',
        '/ventas/historial',
        '/catalogo',
        '/inventario',
        '/contactos',
        '/finanzas',
        '/informes',
        '/ajustes',
        ...(isTenantAdmin ? ['/usuarios'] : []),
    ];

    const allowedRoutes = isSuperAdmin ? superRoutes : tenantRoutes;
    const fallbackRoute = isSuperAdmin ? '/superadmin/resumen' : '/ventas/vender';
    const target = allowedRoutes.includes(route) ? route : fallbackRoute;
    store.activeRoute = target;

    if (updateHash && window.location.hash !== `#${target}`) {
        window.location.hash = `#${target}`;
    }

    // Cerrar menu movil y popovers
    els.sidebar.classList.remove('mobile-open');
    els.notifPopover.classList.add('hidden');
    els.posSettingsPopover.classList.add('hidden');

    // Actualizar estado activo en el sidebar
    document.querySelectorAll('[data-route]').forEach((item) => {
        item.classList.toggle('active', item.dataset.route === target);
    });

    if (target.startsWith('/ventas/')) {
        els.ventasGroupBtn.classList.add('open');
        els.ventasGroupBtn.setAttribute('aria-expanded', 'true');
        els.ventasSubmenu.classList.remove('collapsed');
    }

    // Layout 3 columnas solo en Ventas > Vender; 2 columnas en el resto
    const isPos = !isSuperAdmin && target === '/ventas/vender';
    els.viewPos.classList.toggle('hidden', !isPos);
    els.viewDynamic.classList.toggle('hidden', isPos);
    els.accountPanel.classList.toggle('hidden', !isPos);
    els.workspaceGrid.classList.toggle('no-right-panel', !isPos);
    if (!isPos) {
        els.workspaceGrid.classList.remove('pos-mode-active');
    } else {
        posModule?.applyPosModeUi();
    }

    try {
        if (isSuperAdmin) {
            if (target === '/superadmin/resumen') {
                await renderSuperAdminOverview(els.dynamicContent, api, navigate, { refreshRate });
            } else if (target === '/superadmin/comercios') {
                await renderSuperAdminTenants(els.dynamicContent, api, navigate);
            } else if (target === '/superadmin/usuarios') {
                await renderUsers(els.dynamicContent, api, { scope: 'platform' });
            } else if (target === '/superadmin/licencias') {
                await renderSuperAdminLicenses(els.dynamicContent, api);
            } else if (target === '/superadmin/catalogo-maestro') {
                await renderSuperAdminMasterCatalog(els.dynamicContent, api);
            } else if (target === '/superadmin/tasa-bcv') {
                await renderSuperAdminExchangeRate(els.dynamicContent, api, { refreshRate });
            } else if (target === '/superadmin/auditoria') {
                await renderSuperAdminAudit(els.dynamicContent, api);
            }
            return;
        }

        if (isPos) {
            await posModule.mount();
        } else if (target === '/inicio') {
            await renderDashboard(els.dynamicContent, api, navigate);
        } else if (target === '/ventas/historial') {
            await renderHistory(els.dynamicContent, api, navigate);
        } else if (target === '/catalogo') {
            await renderCatalog(els.dynamicContent, api);
        } else if (target === '/inventario') {
            await renderInventory(els.dynamicContent, api);
        } else if (target === '/contactos') {
            await renderContacts(els.dynamicContent, api, navigate);
        } else if (target === '/finanzas') {
            await renderFinances(els.dynamicContent, api);
        } else if (target === '/informes') {
            await renderReports(els.dynamicContent, api);
        } else if (target === '/usuarios') {
            await renderUsers(els.dynamicContent, api, { scope: 'tenant' });
        } else if (target === '/ajustes') {
            await renderSettings(els.dynamicContent, api, { toggleTheme, refreshRate, navigate });
        }
    } catch (err) {
        els.dynamicContent.innerHTML = `<div class="alert alert-danger">${escapeHtml(err.message)}</div>`;
    }
}

async function bootstrapSession(user, tenant) {
    store.user = user;
    store.tenant = tenant;
    const isSuperAdmin = user.role === 'SUPER_ADMIN';

    els.loginView.classList.add('hidden');
    els.appShell.classList.remove('hidden');

    els.tenantNav.classList.toggle('hidden', isSuperAdmin);
    els.navTenantUsers?.classList.toggle('hidden', user.role !== 'TENANT_ADMIN');
    els.superAdminNav.classList.toggle('hidden', !isSuperAdmin);
    els.sidebarSettingsBtn.classList.toggle('hidden', isSuperAdmin);

    els.tenantTitle.textContent = isSuperAdmin
        ? 'Panel Super Administrador'
        : (tenant ? tenant.business_name : 'Comercio');
    els.userNameLabel.textContent = user.full_name;

    if (tenant) {
        const manifestLink = document.getElementById('pwa-manifest-link');
        if (manifestLink) {
            manifestLink.href = `${api.baseUrl}/api/v1/pwa/manifest?tenant_id=${encodeURIComponent(tenant.id)}`;
        }
    }

    if (!isSuperAdmin && !posModule) {
        posModule = createPosModule(api, navigate);
    }

    await Promise.all([refreshRate(), refreshNotifications()]);

    const initialHash = window.location.hash.replace(/^#/, '');
    const defaultRoute = isSuperAdmin ? '/superadmin/resumen' : '/ventas/vender';
    await navigate(initialHash || defaultRoute, true);
}

// Eventos globales de UI
els.loginForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    els.loginError.classList.add('hidden');
    try {
        const res = await api.request('POST', '/api/v1/auth/login', {
            email: document.getElementById('login-email').value,
            password: document.getElementById('login-password').value,
        });
        api.setToken(res.data.token);
        await bootstrapSession(res.data.user, res.data.tenant);
    } catch (err) {
        els.loginError.textContent = err.message;
        els.loginError.classList.remove('hidden');
    }
});

els.ventasGroupBtn.addEventListener('click', () => {
    const isOpen = els.ventasGroupBtn.classList.toggle('open');
    els.ventasGroupBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    els.ventasSubmenu.classList.toggle('collapsed', !isOpen);
});

document.querySelectorAll('[data-route]').forEach((btn) => {
    btn.addEventListener('click', () => navigate(btn.dataset.route));
});

els.mobileMenuBtn.addEventListener('click', () => {
    els.sidebar.classList.toggle('mobile-open');
});

els.userProfileBtn.addEventListener('click', () => {
    navigate(store.user?.role === 'SUPER_ADMIN' ? '/superadmin/auditoria' : '/ajustes');
});

els.logoutBtn.addEventListener('click', () => {
    api.setToken('');
    window.location.hash = '';
    window.location.reload();
});

els.ratePillBtn.addEventListener('click', async () => {
    const prevText = els.rateValueText.textContent;
    els.rateValueText.textContent = 'Sincronizando...';
    try {
        await api.request('POST', '/api/v1/exchange-rate/sync-bcv');
        await refreshRate();
        if (store.activeRoute === '/ventas/vender') {
            await posModule?.refreshCatalog();
        }
        toastSuccess(`Tasa oficial BCV actualizada: ${formatRateVe(store.rateStr)}`);
    } catch (err) {
        els.rateValueText.textContent = prevText;
        toastError(err.message);
    }
});

els.notifBtn.addEventListener('click', () => {
    els.posSettingsPopover.classList.add('hidden');
    renderNotifPopover();
    els.notifPopover.classList.toggle('hidden');
});

els.posSettingsBtn.addEventListener('click', () => {
    els.notifPopover.classList.add('hidden');
    els.posSettingsPopover.classList.toggle('hidden');
});

document.getElementById('close-pos-settings')?.addEventListener('click', () => {
    els.posSettingsPopover.classList.add('hidden');
});

document.getElementById('quick-theme-btn')?.addEventListener('click', toggleTheme);

// Modal reutilizable "Ayúdanos a mejorar"
els.feedbackBtn.addEventListener('click', () => {
    openFormModal({
        title: 'Ayúdanos a mejorar MultiPos2',
        subtitle: 'Cuéntanos qué función o mejora facilitaría el día a día en tu comercio.',
        size: 'sm',
        submitText: 'Enviar sugerencia',
        bodyHtml: `
            <div class="field">
                <label for="mp-feedback-text">Tu sugerencia</label>
                <textarea id="mp-feedback-text" class="input" rows="4" required placeholder="Escribe tu comentario aquí..."></textarea>
            </div>
        `,
        onSubmit: async () => {
            toastSuccess('¡Gracias! Tu sugerencia fue registrada.');
        },
    });
});

window.addEventListener('hashchange', () => {
    if (!store.user) return;
    const nextRoute = window.location.hash.replace(/^#/, '');
    if (nextRoute && nextRoute !== store.activeRoute) {
        navigate(nextRoute, false);
    }
});

// Restaurar sesion existente
if (api.token) {
    api.request('GET', '/api/v1/auth/me')
        .then((res) => bootstrapSession(res.data.user, res.data.tenant))
        .catch(() => api.setToken(''));
}
