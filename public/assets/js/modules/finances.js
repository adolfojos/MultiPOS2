import { escapeHtml, formatRateVe, formatUsdCents, formatUsdDecimal, formatVesCents, formatVesDecimal, store } from '../store.js';
import { confirmAction, toastError, toastSuccess, toastWarning } from '../ui/alerts.js';
import { closeModal, openFormModal, openViewModal } from '../ui/modal.js';

function creditStatusBadge(credit) {
    if (credit.status === 'PAID') return '<span class="badge badge-ok">Pagada</span>';
    if (credit.status === 'OVERDUE') {
        return `<span class="badge badge-danger">Vencida${credit.overdue_days > 0 ? ` (${credit.overdue_days}d)` : ''}</span>`;
    }
    if (credit.status === 'PARTIAL') return '<span class="badge badge-warn">Parcial</span>';
    return '<span class="badge badge-warn">Pendiente</span>';
}

export async function renderFinances(container, api) {
    const isAdmin = store.user?.role === 'TENANT_ADMIN';

    let filters = {
        status: 'all',
        q: '',
        cashFlowDays: 30,
    };

    let credits = [];
    let summary = {
        total_count: 0,
        pending_count: 0,
        paid_count: 0,
        overdue_count: 0,
        pending_total: { usd_cents: 0, ves_cents: 0, usd: '0.00', ves: '0.00' },
    };
    let currentRateStr = store.rateStr || '0.0000';
    let cashFlow = null;

    async function load() {
        container.innerHTML = '<div class="muted">Cargando finanzas, cuentas por cobrar y flujo de caja...</div>';

        const params = new URLSearchParams();
        if (filters.status && filters.status !== 'all') params.set('status', filters.status);
        if (filters.q) params.set('q', filters.q);
        const creditSuffix = params.toString() ? `?${params.toString()}` : '';

        const requests = [api.request('GET', `/api/v1/credits${creditSuffix}`)];
        if (isAdmin) {
            requests.push(api.request('GET', `/api/v1/analytics/cash-flow?days=${filters.cashFlowDays}`));
        }

        const [creditsRes, cashFlowRes] = await Promise.all(requests);
        credits = creditsRes.data || [];
        summary = creditsRes.meta?.summary || summary;
        currentRateStr = creditsRes.meta?.current_rate || store.rateStr || '0.0000';
        cashFlow = cashFlowRes?.data || null;
        render();
    }

    function openCreditPaymentsDetailModal(credit) {
        const custName = credit.customer?.full_name || 'Cliente';
        const custDoc = credit.customer?.document_id || '';
        const invLabel = credit.invoice_number || credit.sale_id;
        const isPaid = credit.status === 'PAID';
        const payments = credit.payments || [];

        openViewModal({
            title: `Detalle de cuenta — ${invLabel}`,
            subtitle: `${custName}${custDoc ? ` (${custDoc})` : ''} · Emisión: ${credit.sale_applied_rate ? formatRateVe(credit.sale_applied_rate) : 'Tasa histórica'}`,
            size: 'lg',
            bodyHtml: `
                <div class="grid-3" style="margin-bottom:14px;">
                    <div class="kpi-card">
                        <div class="kpi-label">Monto original</div>
                        <div class="kpi-value currency-num" style="font-size:1.15rem;">${formatUsdDecimal(credit.original_usd)}</div>
                        <div class="muted small">Vencimiento: ${escapeHtml(credit.due_date.slice(0, 10))}</div>
                    </div>
                    <div class="kpi-card">
                        <div class="kpi-label">Saldo pendiente</div>
                        <div class="kpi-value currency-num" style="font-size:1.15rem;color:${isPaid ? 'var(--accent-text)' : 'var(--text-primary)'};">${formatUsdCents(credit.balance.usd_cents)}</div>
                        <div class="muted small currency-num">${isPaid ? 'Cuenta saldada' : `${formatVesCents(credit.balance.ves_cents)} (hoy)`}</div>
                    </div>
                    <div class="kpi-card">
                        <div class="kpi-label">Estado</div>
                        <div style="margin-top:6px;">${creditStatusBadge(credit)}</div>
                        <div class="muted small" style="margin-top:6px;">${payments.length} abono(s) registrado(s)</div>
                    </div>
                </div>

                <div class="alert" style="margin-bottom:12px;">
                    <strong>Regla bimonetaria:</strong> La deuda se pacta anclada en <strong>USD</strong>. Los abonos en bolívares (Bs.) se acreditan convirtiendo a la tasa <strong>${escapeHtml(store.rateSource)}</strong> vigente del día del pago y suman a <strong>Entradas de caja</strong>.
                </div>

                <h3 style="margin:0 0 8px;">Historial de abonos (${payments.length})</h3>
                ${payments.length === 0
                    ? '<p class="muted small">Esta cuenta aún no tiene abonos registrados.</p>'
                    : `<div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Fecha</th>
                                    <th>Método</th>
                                    <th>Monto pagado</th>
                                    <th>Tasa aplicada</th>
                                    <th>Acreditado USD</th>
                                    <th>Referencia</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${payments.map((p) => `
                                    <tr>
                                        <td class="muted small">${escapeHtml(p.paid_at.slice(0, 16).replace('T', ' '))}</td>
                                        <td><strong>${escapeHtml(p.method_label || p.method)}</strong></td>
                                        <td class="currency-num">${p.currency === 'VES' ? formatVesDecimal(p.amount_paid) : formatUsdDecimal(p.amount_paid)}</td>
                                        <td class="muted small currency-num">${escapeHtml(formatRateVe(p.applied_rate))}</td>
                                        <td><strong class="currency-num">${formatUsdDecimal(p.applied_usd)}</strong></td>
                                        <td class="muted small">${escapeHtml(p.reference || '—')}</td>
                                    </tr>
                                `).join('')}
                            </tbody>
                        </table>
                    </div>`
                }
            `,
            footerHtml: `
                <button type="button" class="btn btn-secondary" id="fin-det-ticket">Imprimir Ticket ${escapeHtml(credit.invoice_number || '')}</button>
                ${!isPaid ? '<button type="button" class="btn btn-primary" id="fin-det-pay">Registrar abono</button>' : ''}
            `,
            onMount: (backdrop) => {
                backdrop.querySelector('#fin-det-ticket')?.addEventListener('click', () => {
                    api.openTicket(credit.sale_id, 'html');
                });
                backdrop.querySelector('#fin-det-pay')?.addEventListener('click', () => {
                    closeModal();
                    openCreditPaymentModal(credit);
                });
            },
        });
    }

    function openCreditPaymentModal(credit) {
        if (credit.status === 'PAID' || credit.balance.usd_cents <= 0) {
            toastWarning('Esta cuenta por cobrar ya se encuentra saldada.');
            return;
        }

        const custName = credit.customer?.full_name || 'Cliente';
        const custDoc = credit.customer?.document_id || '';
        const invLabel = credit.invoice_number || credit.sale_id;
        const rateFloat = parseFloat(String(currentRateStr).replace(',', '.')) || 0;
        const balanceUsdCents = Number(credit.balance.usd_cents || 0);

        openFormModal({
            title: `Registrar abono — ${invLabel}`,
            subtitle: `${custName}${custDoc ? ` (${custDoc})` : ''} · Saldo: ${formatUsdCents(balanceUsdCents)} (${formatVesCents(credit.balance.ves_cents)})`,
            size: 'md',
            submitText: 'Confirmar y registrar abono',
            bodyHtml: `
                <div class="alert" style="margin-bottom:12px;">
                    <div class="small">
                        <strong>Transparencia bimonetaria:</strong> Deuda anclada en <strong>USD</strong>${credit.sale_applied_rate ? ` (factura emitida a ${escapeHtml(formatRateVe(credit.sale_applied_rate))})` : ''}.
                        Los pagos en bolívares se convierten con la <strong>tasa vigente de hoy (${escapeHtml(formatRateVe(currentRateStr))} ${escapeHtml(store.rateSource)})</strong> y se suman automáticamente a <strong>Entradas de caja</strong>.
                    </div>
                </div>

                <div class="form-grid">
                    <div class="field span-2">
                        <label for="cpay-method">Método de pago</label>
                        <select id="cpay-method" class="input">
                            <option value="CASH_USD">Efectivo USD</option>
                            <option value="PAGO_MOVIL">Pago Móvil (Bs.)</option>
                            <option value="CASH_VES">Efectivo Bs.</option>
                            <option value="POS_CARD">Punto de Venta (Bs.)</option>
                            <option value="BANK_TRANSFER">Transferencia Bancaria (Bs.)</option>
                        </select>
                    </div>
                    <div class="field span-2">
                        <div class="row-between">
                            <label for="cpay-amount" id="cpay-amount-label">Monto a abonar (USD)</label>
                            <button type="button" id="cpay-fill-full" class="link-btn small">Usar saldo completo</button>
                        </div>
                        <input type="text" id="cpay-amount" class="input" required value="${escapeHtml(credit.balance.usd)}" placeholder="Ej. 5.00">
                    </div>
                    <div class="field span-2">
                        <label for="cpay-ref">Referencia bancaria / recibo (opcional)</label>
                        <input type="text" id="cpay-ref" class="input" placeholder="Ej. PM-998877">
                    </div>
                </div>

                <div id="cpay-preview-box" class="credit-preview-box mt"></div>
            `,
            onMount: (backdrop) => {
                const methodSel = backdrop.querySelector('#cpay-method');
                const amountLabel = backdrop.querySelector('#cpay-amount-label');
                const amountInput = backdrop.querySelector('#cpay-amount');
                const fillBtn = backdrop.querySelector('#cpay-fill-full');
                const previewBox = backdrop.querySelector('#cpay-preview-box');

                const updatePreview = () => {
                    const isUsd = methodSel.value === 'CASH_USD';
                    const rawVal = parseFloat(String(amountInput.value).replace(',', '.'));
                    if (!Number.isFinite(rawVal) || rawVal <= 0) {
                        previewBox.innerHTML = '<div class="muted small">Ingresa un monto positivo para previsualizar el impacto en la deuda y en caja.</div>';
                        return;
                    }

                    const appliedUsdCents = isUsd
                        ? Math.round(rawVal * 100)
                        : (rateFloat > 0 ? Math.round((rawVal / rateFloat) * 100) : 0);
                    const exceeds = appliedUsdCents > balanceUsdCents;
                    const remainingCents = Math.max(0, balanceUsdCents - appliedUsdCents);
                    const nextStatus = remainingCents === 0 ? 'Pagada (PAID)' : 'Parcial (PARTIAL)';

                    previewBox.innerHTML = `
                        <div class="row-between small">
                            <span class="muted">Crédito a descontar (USD):</span>
                            <strong class="currency-num ${exceeds ? 'text-danger' : ''}">${formatUsdCents(appliedUsdCents)}</strong>
                        </div>
                        <div class="row-between small" style="margin-top:4px;">
                            <span class="muted">Saldo restante proyectado:</span>
                            <strong class="currency-num" style="color:${remainingCents === 0 && !exceeds ? 'var(--accent-text)' : 'var(--text-primary)'};">
                                ${exceeds ? 'Excede saldo pendiente' : `${formatUsdCents(remainingCents)} · ${nextStatus}`}
                            </strong>
                        </div>
                        <div class="row-between small" style="margin-top:4px;">
                            <span class="muted">Impacto en Flujo de Caja:</span>
                            <span class="currency-num">+${isUsd ? formatUsdCents(Math.round(rawVal * 100)) : formatVesCents(Math.round(rawVal * 100))} en Entradas de caja</span>
                        </div>
                    `;
                };

                methodSel.addEventListener('change', () => {
                    const isUsd = methodSel.value === 'CASH_USD';
                    amountLabel.textContent = isUsd ? 'Monto a abonar (USD)' : 'Monto a abonar en Bolívares (VES)';
                    amountInput.value = isUsd ? credit.balance.usd : credit.balance.ves;
                    updatePreview();
                });

                fillBtn?.addEventListener('click', () => {
                    const isUsd = methodSel.value === 'CASH_USD';
                    amountInput.value = isUsd ? credit.balance.usd : credit.balance.ves;
                    updatePreview();
                });

                amountInput.addEventListener('input', updatePreview);
                updatePreview();
            },
            onSubmit: async (form) => {
                const method = form.querySelector('#cpay-method').value;
                const isUsd = method === 'CASH_USD';
                const currency = isUsd ? 'USD' : 'VES';
                const amountClean = form.querySelector('#cpay-amount').value.trim().replace(',', '.');
                const numericVal = parseFloat(amountClean);

                if (!Number.isFinite(numericVal) || numericVal <= 0) {
                    throw new Error('Ingresa un monto de abono válido mayor a cero.');
                }

                const appliedUsdCents = isUsd
                    ? Math.round(numericVal * 100)
                    : (rateFloat > 0 ? Math.round((numericVal / rateFloat) * 100) : 0);

                if (appliedUsdCents > balanceUsdCents) {
                    throw new Error(
                        `El abono (${formatUsdCents(appliedUsdCents)}) supera el saldo pendiente (${formatUsdCents(balanceUsdCents)}). Usa "Saldo completo" o ajusta el monto.`,
                    );
                }

                const remainingCents = Math.max(0, balanceUsdCents - appliedUsdCents);
                const confirmed = await confirmAction({
                    title: '¿Confirmar registro de abono?',
                    text: `Se registrará ${isUsd ? formatUsdCents(Math.round(numericVal * 100)) : formatVesCents(Math.round(numericVal * 100))} (acreditando ${formatUsdCents(appliedUsdCents)} a tasa ${formatRateVe(currentRateStr)}). Saldo restante: ${formatUsdCents(remainingCents)}.`,
                    confirmText: 'Sí, registrar abono',
                    variant: 'primary',
                });

                if (!confirmed) {
                    return false;
                }

                await api.request('POST', `/api/v1/credits/${credit.id}/payments`, {
                    method,
                    currency,
                    amount: numericVal.toFixed(2),
                    reference: form.querySelector('#cpay-ref').value.trim() || null,
                });
                toastSuccess(remainingCents === 0
                    ? `Cuenta ${invLabel} saldada por completo y registrada en caja.`
                    : `Abono registrado correctamente en ${invLabel}.`);
                await load();
                return true;
            },
        });
    }

    async function openWhatsAppReminderModal(credit) {
        if (credit.status === 'PAID') {
            toastWarning('Esta cuenta ya está pagada; no aplica recordatorio de cobro.');
            return;
        }
        try {
            const rem = await api.request('GET', `/api/v1/credits/${credit.id}/whatsapp-reminder`);
            const d = rem.data;
            const custName = credit.customer?.full_name || 'Cliente';

            openViewModal({
                title: `Recordatorio WhatsApp — ${custName}`,
                subtitle: `Destino: ${d.phone_number} · Comprobante ${credit.invoice_number || ''}`,
                size: 'md',
                bodyHtml: `
                    <div class="stack">
                        <div class="field">
                            <label for="fin-wa-msg">Mensaje del recordatorio (editable antes de enviar)</label>
                            <textarea id="fin-wa-msg" class="input" rows="8" style="height:auto;padding:10px;resize:vertical;">${escapeHtml(d.message)}</textarea>
                        </div>
                        <span class="muted small">Incluye los datos bancarios configurados en Ajustes y la referencia en USD y Bs. a tasa vigente.</span>
                    </div>
                `,
                footerHtml: `
                    <button type="button" class="btn btn-secondary" id="fin-wa-copy">Copiar texto</button>
                    <button type="button" class="btn btn-primary" id="fin-wa-send">Abrir en WhatsApp</button>
                `,
                onMount: (backdrop) => {
                    const txt = backdrop.querySelector('#fin-wa-msg');
                    backdrop.querySelector('#fin-wa-copy')?.addEventListener('click', async () => {
                        try {
                            await navigator.clipboard.writeText(txt.value);
                            toastSuccess('Mensaje copiado al portapapeles.');
                        } catch {
                            toastWarning('No se pudo copiar automáticamente.');
                        }
                    });
                    backdrop.querySelector('#fin-wa-send')?.addEventListener('click', () => {
                        const url = `https://wa.me/${encodeURIComponent(d.whatsapp_digits)}?text=${encodeURIComponent(txt.value)}`;
                        window.open(url, '_blank', 'noopener');
                        closeModal();
                    });
                },
            });
        } catch (err) {
            toastError(err.message);
        }
    }

    function renderCashFlowSection() {
        if (!cashFlow) return '';
        const periodLabel = filters.cashFlowDays === 1
            ? 'Hoy'
            : `Últimos ${filters.cashFlowDays} días`;
        const methods = cashFlow.by_payment_method || [];
        const totalUsdCents = Math.max(1, cashFlow.total_inflow.usd_cents || 0);

        return `
            <div class="row-between wrap" style="margin-bottom:10px;gap:8px;">
                <div>
                    <h3 style="margin:0;">Flujo de Caja (${periodLabel})</h3>
                    <span class="muted small">Conversión de referencia a tasa vigente ${escapeHtml(formatRateVe(currentRateStr))} ${escapeHtml(store.rateSource)}</span>
                </div>
                <div class="row" style="gap:6px;">
                    ${[
                        [1, 'Hoy'],
                        [7, '7 días'],
                        [30, '30 días'],
                    ].map(([days, label]) => `
                        <button type="button" class="btn ${filters.cashFlowDays === days ? 'btn-primary' : 'btn-secondary'} btn-sm" data-cf-days="${days}">${label}</button>
                    `).join('')}
                </div>
            </div>

            <div class="grid-4" style="margin-bottom:14px;">
                <div class="kpi-card">
                    <div class="kpi-label">Entradas de caja (${periodLabel})</div>
                    <div class="kpi-value currency-num" style="color:var(--accent-text);">${formatUsdCents(cashFlow.total_inflow.usd_cents)}</div>
                    <div class="muted small currency-num">${formatVesCents(cashFlow.total_inflow.ves_cents)}</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Ventas de contado</div>
                    <div class="kpi-value currency-num">${cashFlow.cash_sales_inflow ? formatUsdCents(cashFlow.cash_sales_inflow.usd_cents) : formatUsdCents(0)}</div>
                    <div class="muted small">${cashFlow.cash_sales_count || 0} pago(s) directos en caja</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Abonos cobrados (crédito)</div>
                    <div class="kpi-value currency-num">${cashFlow.credit_collections_inflow ? formatUsdCents(cashFlow.credit_collections_inflow.usd_cents) : formatUsdCents(0)}</div>
                    <div class="muted small">${cashFlow.credit_collections_count || 0} abono(s) a cartera</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Saldo pendiente por cobrar</div>
                    <div class="kpi-value currency-num">${formatUsdCents(cashFlow.total_credit_pending.usd_cents)}</div>
                    <div class="muted small currency-num">${formatVesCents(cashFlow.total_credit_pending.ves_cents)} · ${summary.overdue_count} vencida(s)</div>
                </div>
            </div>

            <div class="card" style="margin-bottom:14px;">
                <div class="row-between" style="margin-bottom:10px;">
                    <h3 style="margin:0;">Desglose de entradas por método de pago</h3>
                    <span class="muted small">${methods.length} canal(es) activos</span>
                </div>
                ${methods.length === 0
                    ? '<p class="muted small" style="margin:6px 0;">Sin entradas de caja registradas en el período seleccionado.</p>'
                    : `<div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Método</th>
                                    <th>Moneda</th>
                                    <th>Transacciones</th>
                                    <th>Total nativo</th>
                                    <th>Equivalente USD</th>
                                    <th style="width:160px;">Participación</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${methods.map((m) => {
                                    const eqCents = Math.round(parseFloat(m.total_equivalent_usd) * 100);
                                    const pct = cashFlow.total_inflow.usd_cents > 0
                                        ? Math.min(100, Math.round((eqCents / totalUsdCents) * 100))
                                        : 0;
                                    const nativeFormatted = m.currency === 'VES'
                                        ? formatVesDecimal(m.total_native)
                                        : formatUsdDecimal(m.total_native);
                                    return `
                                        <tr>
                                            <td><strong>${escapeHtml(m.method_label)}</strong></td>
                                            <td><span class="badge">${escapeHtml(m.currency)}</span></td>
                                            <td class="muted">${m.transactions_count}</td>
                                            <td class="currency-num">${nativeFormatted}</td>
                                            <td><strong class="currency-num">${formatUsdDecimal(m.total_equivalent_usd)}</strong></td>
                                            <td>
                                                <div class="cf-bar-wrap">
                                                    <div class="cf-bar-track"><div class="cf-bar-fill" style="width:${pct}%;"></div></div>
                                                    <span class="muted small currency-num">${pct}%</span>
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
    }

    function render() {
        const hasFilters = Boolean(filters.q || filters.status !== 'all');

        container.innerHTML = `
            <div class="module-header">
                <div>
                    <h2>Finanzas</h2>
                    <p class="module-subtitle">Cuentas por cobrar bimonetarias, abonos USD/VES, recordatorios WhatsApp y flujo de caja.</p>
                </div>
                <div class="row">
                    ${hasFilters ? '<button type="button" id="fin-clear-filters" class="btn btn-ghost">Limpiar filtros</button>' : ''}
                    <button type="button" id="reload-finances-btn" class="btn btn-secondary">Actualizar</button>
                </div>
            </div>

            ${renderCashFlowSection()}

            <div class="card">
                <div class="row-between wrap" style="margin-bottom:12px;gap:10px;">
                    <div>
                        <h3 style="margin:0;">Cuentas por cobrar (${credits.length})</h3>
                        <span class="muted small">Saldo pendiente total: <strong class="currency-num">${formatUsdCents(summary.pending_total.usd_cents)}</strong> (${formatVesCents(summary.pending_total.ves_cents)})</span>
                    </div>
                    <form id="fin-search-form" class="row" style="gap:6px;min-width:260px;">
                        <input type="search" id="fin-search-input" class="input" placeholder="Cliente, cédula/RIF o FAC-..." value="${escapeHtml(filters.q)}">
                        <button type="submit" class="btn btn-secondary">Buscar</button>
                    </form>
                </div>

                <div class="row wrap" style="gap:6px;margin-bottom:14px;">
                    ${[
                        ['all', `Todas (${summary.total_count})`],
                        ['pending', `Pendientes (${summary.pending_count})`],
                        ['overdue', `Vencidas (${summary.overdue_count})`],
                        ['paid', `Pagadas (${summary.paid_count})`],
                    ].map(([st, label]) => `
                        <button type="button" class="btn ${filters.status === st ? 'btn-primary' : 'btn-secondary'} btn-sm" data-c-status="${st}">${label}</button>
                    `).join('')}
                </div>

                ${credits.length === 0
                    ? `
                        <div class="empty-state-box">
                            <h3>${hasFilters ? 'No hay cuentas que coincidan con el filtro' : 'No hay cuentas por cobrar registradas'}</h3>
                            <p class="muted small">${hasFilters
                                ? 'Prueba cambiando el filtro de estado o limpiando el texto de búsqueda.'
                                : 'Cuando registres una venta a crédito desde Ventas > Vender aparecerá aquí automáticamente.'
                            }</p>
                            ${hasFilters ? '<button type="button" id="fin-empty-clear" class="btn btn-secondary">Limpiar filtros</button>' : ''}
                        </div>
                    `
                    : `<div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Cliente</th>
                                    <th>Comprobante</th>
                                    <th>Estado / Vencimiento</th>
                                    <th>Original USD</th>
                                    <th>Saldo USD / Bs.</th>
                                    <th>Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${credits.map((c) => {
                                    const isPaid = c.status === 'PAID' || c.balance.usd_cents === 0;
                                    const hasWa = Boolean(c.customer?.whatsapp_phone);
                                    const payCount = (c.payments || []).length;
                                    return `
                                        <tr class="${isPaid ? 'row-inactive' : ''}">
                                            <td>
                                                <strong>${escapeHtml(c.customer?.full_name || 'Cliente no disponible')}</strong>
                                                <div class="muted small">${escapeHtml(c.customer?.document_id || '—')}${hasWa ? ` · ${escapeHtml(c.customer.whatsapp_phone)}` : ''}</div>
                                            </td>
                                            <td>
                                                <button type="button" class="link-btn" data-detail="${escapeHtml(c.id)}">${escapeHtml(c.invoice_number || c.sale_id.slice(0, 8))}</button>
                                                ${c.sale_applied_rate ? `<div class="muted small">Emitida: ${escapeHtml(formatRateVe(c.sale_applied_rate))}</div>` : ''}
                                            </td>
                                            <td>
                                                ${creditStatusBadge(c)}
                                                <div class="muted small" style="margin-top:3px;">Vence: ${escapeHtml(c.due_date.slice(0, 10))}</div>
                                            </td>
                                            <td class="muted currency-num">${formatUsdDecimal(c.original_usd)}</td>
                                            <td>
                                                <strong class="currency-num" style="color:${isPaid ? 'var(--accent-text)' : 'var(--text-primary)'};">${formatUsdCents(c.balance.usd_cents)}</strong>
                                                <div class="muted small currency-num">${isPaid ? 'Saldada' : formatVesCents(c.balance.ves_cents)}</div>
                                            </td>
                                            <td>
                                                <div class="row wrap">
                                                    ${isPaid
                                                        ? `<button type="button" class="btn btn-secondary btn-sm" data-detail="${escapeHtml(c.id)}">Ver abonos (${payCount})</button>`
                                                        : `
                                                            <button type="button" class="btn btn-primary btn-sm" data-pay="${escapeHtml(c.id)}">Abonar</button>
                                                            ${payCount > 0 ? `<button type="button" class="btn btn-ghost btn-sm" data-detail="${escapeHtml(c.id)}">Abonos (${payCount})</button>` : ''}
                                                        `
                                                    }
                                                    <button type="button" class="btn btn-secondary btn-sm" data-wa="${escapeHtml(c.id)}" ${isPaid || !hasWa ? 'disabled' : ''} title="${isPaid ? 'Cuenta saldada: no aplica recordatorio de cobro' : (!hasWa ? 'El cliente no tiene WhatsApp registrado' : 'Enviar recordatorio de pago por WhatsApp')}">
                                                        WhatsApp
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

        document.getElementById('reload-finances-btn')?.addEventListener('click', load);

        const clearFilters = () => {
            filters.status = 'all';
            filters.q = '';
            load();
        };
        document.getElementById('fin-clear-filters')?.addEventListener('click', clearFilters);
        document.getElementById('fin-empty-clear')?.addEventListener('click', clearFilters);

        document.getElementById('fin-search-form')?.addEventListener('submit', (e) => {
            e.preventDefault();
            filters.q = document.getElementById('fin-search-input').value.trim();
            load();
        });

        container.querySelectorAll('[data-c-status]').forEach((btn) => {
            btn.addEventListener('click', () => {
                filters.status = btn.dataset.cStatus;
                load();
            });
        });

        container.querySelectorAll('[data-cf-days]').forEach((btn) => {
            btn.addEventListener('click', () => {
                filters.cashFlowDays = Number(btn.dataset.cfDays);
                load();
            });
        });

        container.querySelectorAll('[data-detail]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const credit = credits.find((c) => c.id === btn.dataset.detail);
                if (credit) openCreditPaymentsDetailModal(credit);
            });
        });

        container.querySelectorAll('[data-pay]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const credit = credits.find((c) => c.id === btn.dataset.pay);
                if (credit) openCreditPaymentModal(credit);
            });
        });

        container.querySelectorAll('[data-wa]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const credit = credits.find((c) => c.id === btn.dataset.wa);
                if (credit) openWhatsAppReminderModal(credit);
            });
        });
    }

    await load();
}
