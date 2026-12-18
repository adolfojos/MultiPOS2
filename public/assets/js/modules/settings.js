import { escapeHtml, store } from '../store.js';
import { toastError, toastSuccess } from '../ui/alerts.js';

export async function renderSettings(container, api, callbacks) {
    container.innerHTML = '<div class="muted">Cargando configuración del comercio...</div>';
    const isAdmin = store.user?.role === 'TENANT_ADMIN';

    if (!store.tenant) {
        container.innerHTML = '<div class="card"><h3>Ajustes de Plataforma</h3><p class="muted">Sesión SuperAdmin activa.</p></div>';
        return;
    }

    const res = await api.request('GET', '/api/v1/tenant/settings');
    const t = res.data;
    store.tenant = t;

    const firstBank = t.bank_accounts?.[0] || {
        bank_name: '',
        channel: 'Pago Movil',
        holder_name: t.fiscal_data.legal_name,
        holder_document: t.fiscal_data.rif,
        account_or_phone: '',
    };

    container.innerHTML = `
        <div class="module-header">
            <div>
                <h2>Ajustes</h2>
                <p class="module-subtitle">Datos fiscales, comprobante térmico, tasa cambiaria (BCV / Manual), cuentas bancarias y apariencia.</p>
            </div>
            <button type="button" id="settings-theme-toggle" class="btn btn-secondary">Alternar Modo Claro / Oscuro</button>
        </div>

        <div class="grid-2">
            <div class="card">
                <h3>Datos fiscales y comprobante</h3>
                <form id="tenant-settings-form" class="form-grid">
                    <div class="field span-2">
                        <label>Nombre comercial</label>
                        <input type="text" id="set-bname" class="input" value="${escapeHtml(t.business_name)}" ${isAdmin ? '' : 'disabled'} required>
                    </div>
                    <div class="field">
                        <label>Razón social</label>
                        <input type="text" id="set-legal" class="input" value="${escapeHtml(t.fiscal_data.legal_name)}" ${isAdmin ? '' : 'disabled'} required>
                    </div>
                    <div class="field">
                        <label>RIF</label>
                        <input type="text" id="set-rif" class="input" value="${escapeHtml(t.fiscal_data.rif)}" ${isAdmin ? '' : 'disabled'} required>
                    </div>
                    <div class="field span-2">
                        <label>Dirección fiscal</label>
                        <input type="text" id="set-addr" class="input" value="${escapeHtml(t.fiscal_data.fiscal_address)}" ${isAdmin ? '' : 'disabled'} required>
                    </div>
                    <div class="field">
                        <label>Teléfono</label>
                        <input type="text" id="set-phone" class="input" value="${escapeHtml(t.fiscal_data.phone)}" ${isAdmin ? '' : 'disabled'} required>
                    </div>
                    <div class="field">
                        <label>Ancho de ticket térmico</label>
                        <select id="set-width" class="input" ${isAdmin ? '' : 'disabled'}>
                            <option value="80" ${t.ticket_config.paper_width_mm === 80 ? 'selected' : ''}>80 mm (48 columnas)</option>
                            <option value="58" ${t.ticket_config.paper_width_mm === 58 ? 'selected' : ''}>58 mm (32 columnas)</option>
                        </select>
                    </div>
                    <div class="field span-2">
                        <label>Pie de ticket</label>
                        <input type="text" id="set-footer" class="input" value="${escapeHtml(t.ticket_config.footer_text)}" ${isAdmin ? '' : 'disabled'}>
                    </div>
                    <div class="field">
                        <label>Banco (para WhatsApp)</label>
                        <input type="text" id="set-bank" class="input" value="${escapeHtml(firstBank.bank_name)}" ${isAdmin ? '' : 'disabled'}>
                    </div>
                    <div class="field">
                        <label>Teléfono / Cuenta Pago Móvil</label>
                        <input type="text" id="set-bank-acc" class="input" value="${escapeHtml(firstBank.account_or_phone)}" ${isAdmin ? '' : 'disabled'}>
                    </div>
                    ${isAdmin ? '<button type="submit" class="btn btn-primary span-2">Guardar configuración</button>' : ''}
                </form>
            </div>

            <div class="stack">
                <div class="card">
                    <h3>Tasa de cambio (BCV oficial vs. Manual)</h3>
                    <p class="muted small">Actualmente usando: <strong>${escapeHtml(store.rateSource)}</strong> (Bs. ${escapeHtml(store.rateStr)})</p>
                    ${isAdmin ? `
                        <form id="manual-rate-form" class="stack">
                            <div class="field">
                                <label>Tasa manual personalizada (Bs / USD)</label>
                                <input type="text" id="set-manual-rate" class="input" value="${escapeHtml(store.rateStr)}" placeholder="937.3539">
                            </div>
                            <div class="row">
                                <button type="submit" class="btn btn-primary">Activar tasa manual</button>
                                <button type="button" id="use-bcv-auto-btn" class="btn btn-secondary">Volver a BCV oficial</button>
                            </div>
                        </form>
                    ` : '<p class="muted small">Solo el Administrador de tienda puede ajustar la tasa manual.</p>'}
                </div>

                <div class="card">
                    <h3>Licencia del comercio</h3>
                    <div class="stack">
                        <div class="row-between"><span class="muted">Plan:</span><strong>${escapeHtml(t.license.plan_code)}</strong></div>
                        <div class="row-between"><span class="muted">Estado:</span><span class="badge badge-ok">${escapeHtml(t.license.status)}</span></div>
                        <div class="row-between"><span class="muted">Vigencia hasta:</span><strong>${escapeHtml(t.license.expires_at.slice(0, 10))}</strong></div>
                    </div>
                </div>

                ${isAdmin ? `
                    <div class="card">
                        <h3>Equipo y usuarios</h3>
                        <p class="muted small" style="margin-top:0;">Administra cuentas de vendedores y administradores, permisos y accesos de tu comercio.</p>
                        <button type="button" id="settings-go-users" class="btn btn-secondary">Gestionar usuarios</button>
                    </div>
                ` : ''}
            </div>
        </div>
    `;

    document.getElementById('settings-theme-toggle')?.addEventListener('click', callbacks.toggleTheme);
    document.getElementById('settings-go-users')?.addEventListener('click', () => callbacks.navigate?.('/usuarios'));

    document.getElementById('tenant-settings-form')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const bankName = document.getElementById('set-bank').value.trim();
        const bankAcc = document.getElementById('set-bank-acc').value.trim();
        const bankAccounts = bankName && bankAcc ? [{
            bank_name: bankName,
            channel: 'Pago Movil',
            holder_name: document.getElementById('set-legal').value.trim(),
            holder_document: document.getElementById('set-rif').value.trim(),
            account_or_phone: bankAcc,
        }] : [];

        try {
            const updated = await api.request('PUT', '/api/v1/tenant/settings', {
                business_name: document.getElementById('set-bname').value.trim(),
                legal_name: document.getElementById('set-legal').value.trim(),
                rif: document.getElementById('set-rif').value.trim(),
                fiscal_address: document.getElementById('set-addr').value.trim(),
                phone: document.getElementById('set-phone').value.trim(),
                ticket_footer_text: document.getElementById('set-footer').value.trim(),
                ticket_paper_width_mm: Number(document.getElementById('set-width').value),
                dark_mode_enabled: document.documentElement.getAttribute('data-theme') === 'dark',
                use_manual_exchange_rate: t.use_manual_exchange_rate,
                bank_accounts: bankAccounts,
            });
            store.tenant = updated.data;
            document.getElementById('tenant-title').textContent = updated.data.business_name;
            toastSuccess('Configuración del comercio guardada.');
        } catch (err) {
            toastError(err.message);
        }
    });

    document.getElementById('manual-rate-form')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        try {
            await api.request('PUT', '/api/v1/exchange-rate/manual', {
                enable_manual: true,
                rate: document.getElementById('set-manual-rate').value.trim(),
            });
            await callbacks.refreshRate();
            toastSuccess('Tasa manual activada para el comercio.');
            await renderSettings(container, api, callbacks);
        } catch (err) {
            toastError(err.message);
        }
    });

    document.getElementById('use-bcv-auto-btn')?.addEventListener('click', async () => {
        try {
            await api.request('PUT', '/api/v1/exchange-rate/manual', { enable_manual: false });
            await callbacks.refreshRate();
            toastSuccess('Tasa oficial BCV restaurada.');
            await renderSettings(container, api, callbacks);
        } catch (err) {
            toastError(err.message);
        }
    });
}
