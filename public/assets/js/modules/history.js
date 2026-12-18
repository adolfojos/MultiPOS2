import { escapeHtml, formatRateVe, formatUsdCents, formatUsdDecimal, formatVesCents, formatVesDecimal, store } from '../store.js';
import { confirmWithInput, toastError, toastSuccess } from '../ui/alerts.js';
import { closeModal, openViewModal } from '../ui/modal.js';

export async function renderHistory(container, api, navigate) {
    let filters = {
        q: '',
        from: '',
        to: '',
        status: 'all',
        payment_method: '',
        min_usd: '',
        max_usd: '',
        page: 1,
        per_page: 15,
    };

    let sales = [];
    let meta = {
        page: 1,
        per_page: 15,
        total: 0,
        total_pages: 1,
        summary: {
            total_count: 0,
            completed_count: 0,
            voided_count: 0,
            credit_count: 0,
            cash_count: 0,
            completed_total_usd: '0.00',
            completed_total_usd_cents: 0,
            completed_total_ves: '0.00',
            completed_total_ves_cents: 0,
            voided_total_usd: '0.00',
            voided_total_ves: '0.00',
            credit_total_usd: '0.00',
        },
    };

    const canVoid = store.user?.role === 'TENANT_ADMIN';

    async function load() {
        container.innerHTML = '<div class="muted">Cargando historial de ventas...</div>';
        const params = new URLSearchParams({
            status: filters.status,
            page: String(filters.page),
            per_page: String(filters.per_page),
        });
        if (filters.q) params.set('q', filters.q);
        if (filters.from) params.set('from', filters.from);
        if (filters.to) params.set('to', filters.to);
        if (filters.payment_method) params.set('payment_method', filters.payment_method);
        if (filters.min_usd) params.set('min_usd', filters.min_usd);
        if (filters.max_usd) params.set('max_usd', filters.max_usd);

        const res = await api.request('GET', `/api/v1/sales?${params.toString()}`);
        sales = res.data || [];
        meta = res.meta || meta;
        render();
    }

    async function handleVoidSale(saleId, invoiceNumber, isCredit) {
        const reason = await confirmWithInput({
            title: `¿Anular comprobante ${invoiceNumber}?`,
            text: isCredit
                ? 'La venta quedará ANULADA, se repondrá el inventario local y se cerrará el crédito asociado (si no tiene abonos).'
                : 'La venta quedará marcada como ANULADA y se repondrá el inventario local automáticamente.',
            inputLabel: 'Motivo de anulación (opcional)',
            placeholder: 'Ej. Error de cobro o devolución del cliente (opcional)',
            confirmText: 'Sí, anular venta',
            variant: 'danger',
            required: false,
        });

        if (reason === null) return;

        try {
            await api.request('POST', `/api/v1/sales/${saleId}/void`, { reason: reason || null });
            toastSuccess(`Comprobante ${invoiceNumber} anulado y stock repuesto.`);
            await load();
        } catch (err) {
            toastError(err.message);
        }
    }

    async function openSaleDetailModal(saleId) {
        try {
            const res = await api.request('GET', `/api/v1/sales/${saleId}`);
            const s = res.data;
            const isVoided = s.status === 'VOIDED';
            const isCredit = s.sale_condition === 'CREDIT';

            openViewModal({
                title: `Comprobante ${s.invoice_number}`,
                subtitle: `${s.created_at.slice(0, 16).replace('T', ' ')} · Tasa histórica congelada: ${formatRateVe(s.applied_rate)} / USD`,
                size: 'lg',
                bodyHtml: `
                    ${isVoided ? `
                        <div class="alert alert-danger" style="margin-bottom:12px;">
                            <strong>VENTA ANULADA</strong>${s.voided_at ? ` el ${escapeHtml(s.voided_at.slice(0, 16).replace('T', ' '))}` : ''}${s.void_reason ? ` · Motivo: ${escapeHtml(s.void_reason)}` : ''}
                        </div>
                    ` : ''}

                    <div class="grid-2" style="margin-bottom:14px;">
                        <div class="card" style="padding:12px;">
                            <div class="muted small">Cliente y condición</div>
                            <div style="margin-top:4px;">
                                <strong>${escapeHtml(s.customer ? s.customer.full_name : 'Consumidor final')}</strong>
                                ${s.customer ? `<span class="muted small"> (${escapeHtml(s.customer.document_id)})</span>` : ''}
                            </div>
                            <div class="row wrap" style="margin-top:6px;">
                                <span class="badge ${isVoided ? 'badge-danger' : 'badge-ok'}">${isVoided ? 'Anulada' : 'Completada'}</span>
                                <span class="badge ${isCredit ? 'badge-warn' : ''}">${isCredit ? 'A crédito' : 'Contado'}</span>
                                ${s.credit_info ? `<span class="badge">Cartera: ${escapeHtml(s.credit_info.status)} (Saldo ${formatUsdDecimal(s.credit_info.balance_usd)})</span>` : ''}
                            </div>
                        </div>

                        <div class="card" style="padding:12px;">
                            <div class="muted small">Totales históricos congelados</div>
                            <div class="kpi-value ${isVoided ? 'amount-voided' : ''}" style="font-size:1.25rem;">${formatUsdDecimal(s.total_usd)}</div>
                            <div class="muted small ${isVoided ? 'amount-voided' : ''}">${formatVesDecimal(s.total_ves)} · Tasa aplicada: ${escapeHtml(formatRateVe(s.applied_rate))}</div>
                        </div>
                    </div>

                    <h3 style="margin:0 0 8px;">Ítems vendidos (${s.items.length})</h3>
                    <div class="table-wrap" style="margin-bottom:14px;">
                        <table>
                            <thead>
                                <tr>
                                    <th>SKU</th>
                                    <th>Producto</th>
                                    <th>Cant.</th>
                                    <th>P. Unit USD</th>
                                    <th>Subtotal USD</th>
                                    <th>Subtotal Bs.</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${s.items.map((item) => `
                                    <tr>
                                        <td class="muted small">${escapeHtml(item.sku)}</td>
                                        <td><strong>${escapeHtml(item.name)}</strong></td>
                                        <td>${item.quantity}</td>
                                        <td class="muted">${formatUsdDecimal(item.unit_price_usd)}</td>
                                        <td><strong>${formatUsdDecimal(item.line_total_usd)}</strong></td>
                                        <td class="muted">${formatVesDecimal(item.line_total_ves)}</td>
                                    </tr>
                                `).join('')}
                            </tbody>
                        </table>
                    </div>

                    <h3 style="margin:0 0 8px;">Desglose de pagos (${s.payments.length})</h3>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Método</th>
                                    <th>Moneda</th>
                                    <th>Monto pagado</th>
                                    <th>Equivalente USD</th>
                                    <th>Referencia</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${s.payments.map((p) => `
                                    <tr>
                                        <td><strong>${escapeHtml(p.method_label)}</strong></td>
                                        <td><span class="badge">${escapeHtml(p.currency)}</span></td>
                                        <td>${p.currency === 'VES' ? formatVesDecimal(p.amount) : formatUsdDecimal(p.amount)}</td>
                                        <td>${formatUsdDecimal(p.equivalent_usd)}</td>
                                        <td class="muted small">${escapeHtml(p.reference || '—')}</td>
                                    </tr>
                                `).join('')}
                            </tbody>
                        </table>
                    </div>
                    ${Number(s.change_usd) > 0 ? `<div class="muted small mt">Vuelto entregado: ${formatUsdDecimal(s.change_usd)}</div>` : ''}
                `,
                footerHtml: `
                    <button type="button" class="btn btn-secondary" id="det-sale-txt">Exportar TXT</button>
                    <button type="button" class="btn btn-primary" id="det-sale-html">Imprimir Ticket</button>
                    ${canVoid && !isVoided ? '<button type="button" class="btn btn-danger" id="det-sale-void">Anular venta</button>' : ''}
                `,
                onMount: (backdrop) => {
                    backdrop.querySelector('#det-sale-html')?.addEventListener('click', () => api.openTicket(s.id, 'html'));
                    backdrop.querySelector('#det-sale-txt')?.addEventListener('click', () => api.openTicket(s.id, 'text'));
                    backdrop.querySelector('#det-sale-void')?.addEventListener('click', () => {
                        closeModal();
                        handleVoidSale(s.id, s.invoice_number, isCredit);
                    });
                },
            });
        } catch (err) {
            toastError(err.message);
        }
    }

    function render() {
        const sum = meta.summary;
        const hasActiveFilters = Boolean(
            filters.q || filters.from || filters.to || filters.status !== 'all' || filters.payment_method || filters.min_usd || filters.max_usd
        );

        container.innerHTML = `
            <div class="module-header">
                <div>
                    <h2>Historial de ventas</h2>
                    <p class="module-subtitle">Tasa histórica congelada por comprobante, detalle previo a impresión y control de anulaciones.</p>
                </div>
                <div class="row">
                    ${hasActiveFilters ? '<button type="button" id="clear-sales-filters" class="btn btn-ghost">Limpiar filtros</button>' : ''}
                    <button type="button" id="refresh-sales-btn" class="btn btn-secondary">Actualizar</button>
                </div>
            </div>

            <!-- Resumen dinamico del periodo filtrado -->
            <div class="grid-4" style="margin-bottom:14px;">
                <div class="kpi-card">
                    <div class="kpi-label">Total vendido (USD)</div>
                    <div class="kpi-value">${formatUsdCents(sum.completed_total_usd_cents)}</div>
                    <div class="muted small">${sum.completed_count} completadas · ${sum.cash_count} contado</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Total histórico (Bs.)</div>
                    <div class="kpi-value">${formatVesCents(sum.completed_total_ves_cents)}</div>
                    <div class="muted small">Suma exacta a tasa de cada venta</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Ventas a crédito</div>
                    <div class="kpi-value">${formatUsdDecimal(sum.credit_total_usd)}</div>
                    <div class="muted small">${sum.credit_count} venta(s) con saldo a crédito</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Anuladas en filtro</div>
                    <div class="kpi-value">${sum.voided_count}</div>
                    <div class="muted small">Excluidas: ${formatUsdDecimal(sum.voided_total_usd)}</div>
                </div>
            </div>

            <!-- Barra de busqueda y filtros acumulables -->
            <div class="card" style="margin-bottom:14px;">
                <form id="sales-filter-form" class="filter-grid">
                    <div class="field">
                        <label for="sf-q">Buscar</label>
                        <input type="search" id="sf-q" class="input" placeholder="Comprobante, cliente o referencia..." value="${escapeHtml(filters.q)}">
                    </div>
                    <div class="field">
                        <label for="sf-from">Desde</label>
                        <input type="date" id="sf-from" class="input" value="${escapeHtml(filters.from)}">
                    </div>
                    <div class="field">
                        <label for="sf-to">Hasta</label>
                        <input type="date" id="sf-to" class="input" value="${escapeHtml(filters.to)}">
                    </div>
                    <div class="field">
                        <label for="sf-method">Método de pago</label>
                        <select id="sf-method" class="input">
                            <option value="">Todos</option>
                            <option value="CASH_USD" ${filters.payment_method === 'CASH_USD' ? 'selected' : ''}>Efectivo USD</option>
                            <option value="CASH_VES" ${filters.payment_method === 'CASH_VES' ? 'selected' : ''}>Efectivo Bs.</option>
                            <option value="PAGO_MOVIL" ${filters.payment_method === 'PAGO_MOVIL' ? 'selected' : ''}>Pago Móvil</option>
                            <option value="POS_CARD" ${filters.payment_method === 'POS_CARD' ? 'selected' : ''}>Punto de Venta</option>
                            <option value="BANK_TRANSFER" ${filters.payment_method === 'BANK_TRANSFER' ? 'selected' : ''}>Transferencia</option>
                            <option value="CREDIT" ${filters.payment_method === 'CREDIT' ? 'selected' : ''}>Crédito</option>
                        </select>
                    </div>
                    <div class="field">
                        <label for="sf-min">Monto USD (mín / máx)</label>
                        <div class="row" style="gap:4px;">
                            <input type="text" id="sf-min" class="input" placeholder="Mín" value="${escapeHtml(filters.min_usd)}">
                            <input type="text" id="sf-max" class="input" placeholder="Máx" value="${escapeHtml(filters.max_usd)}">
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary">Filtrar</button>
                </form>

                <div class="row wrap mt" style="margin-top:10px;">
                    ${[
                        ['all', 'Todas'],
                        ['completed', 'Completadas'],
                        ['voided', 'Anuladas'],
                        ['credit', 'A crédito'],
                        ['cash', 'Contado'],
                    ].map(([st, label]) => `
                        <button type="button" class="btn ${filters.status === st ? 'btn-primary' : 'btn-secondary'} btn-sm" data-s-status="${st}">${label}</button>
                    `).join('')}
                </div>
            </div>

            <!-- Tabla de resultados -->
            <div class="card">
                ${sales.length === 0
                    ? '<p class="muted small" style="padding:20px 0;text-align:center;">No se encontraron ventas para los filtros seleccionados.</p>'
                    : `<div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Comprobante</th>
                                    <th>Cliente</th>
                                    <th>Condición / Pago</th>
                                    <th>Tasa hist.</th>
                                    <th>Total USD / Bs.</th>
                                    <th>Estado</th>
                                    <th>Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${sales.map((s) => {
                                    const isVoided = s.status === 'VOIDED';
                                    const isCredit = s.sale_condition === 'CREDIT';
                                    return `
                                        <tr class="${isVoided ? 'row-voided' : ''}">
                                            <td>
                                                <button type="button" class="link-btn" data-sale-detail="${escapeHtml(s.id)}">${escapeHtml(s.invoice_number)}</button>
                                                <div class="muted small">${escapeHtml(s.created_at.slice(0, 16).replace('T', ' '))}</div>
                                            </td>
                                            <td>
                                                ${s.customer
                                                    ? `<button type="button" class="link-btn" data-go-contacts="1">${escapeHtml(s.customer.full_name)}</button><div class="muted small">${escapeHtml(s.customer.document_id)}</div>`
                                                    : '<span class="muted">Consumidor final</span>'
                                                }
                                            </td>
                                            <td>
                                                <span class="badge ${isCredit ? 'badge-warn' : ''}">${isCredit ? 'A crédito' : 'Contado'}</span>
                                                ${s.credit_info ? `<span class="badge" style="margin-left:4px;">${escapeHtml(s.credit_info.status)}</span>` : ''}
                                                <div class="muted small" style="margin-top:3px;">${escapeHtml(s.payment_summary)}</div>
                                            </td>
                                            <td class="muted small">${escapeHtml(formatRateVe(s.applied_rate))}</td>
                                            <td>
                                                <strong class="${isVoided ? 'amount-voided' : ''}">${formatUsdDecimal(s.total_usd)}</strong>
                                                <div class="muted small ${isVoided ? 'amount-voided' : ''}">${formatVesDecimal(s.total_ves)}</div>
                                            </td>
                                            <td>
                                                <span class="badge ${isVoided ? 'badge-danger' : 'badge-ok'}">${isVoided ? 'Anulada' : 'Completada'}</span>
                                                ${isVoided && s.void_reason ? `<div class="muted small" style="max-width:140px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="${escapeHtml(s.void_reason)}">${escapeHtml(s.void_reason)}</div>` : ''}
                                            </td>
                                            <td>
                                                <div class="row wrap">
                                                    <button type="button" class="btn btn-secondary btn-sm" data-sale-detail="${escapeHtml(s.id)}">Detalle</button>
                                                    <button type="button" class="btn btn-secondary btn-sm" data-ticket-html="${escapeHtml(s.id)}">Ticket</button>
                                                    <button type="button" class="btn btn-ghost btn-sm" data-ticket-txt="${escapeHtml(s.id)}">TXT</button>
                                                    ${canVoid
                                                        ? `<button type="button" class="btn btn-danger btn-sm" data-void="${escapeHtml(s.id)}" data-invoice="${escapeHtml(s.invoice_number)}" data-credit="${isCredit ? '1' : '0'}" ${isVoided ? 'disabled' : ''}>Anular</button>`
                                                        : ''
                                                    }
                                                </div>
                                            </td>
                                        </tr>
                                    `;
                                }).join('')}
                            </tbody>
                        </table>
                    </div>`
                }

                <div class="row-between mt">
                    <span class="muted small">Mostrando ${sales.length} de ${meta.total} comprobantes · Página ${meta.page} de ${meta.total_pages}</span>
                    <div class="row">
                        <button type="button" id="s-prev-page" class="btn btn-secondary btn-sm" ${meta.page <= 1 ? 'disabled' : ''}>Anterior</button>
                        <button type="button" id="s-next-page" class="btn btn-secondary btn-sm" ${meta.page >= meta.total_pages ? 'disabled' : ''}>Siguiente</button>
                    </div>
                </div>
            </div>
        `;

        document.getElementById('refresh-sales-btn')?.addEventListener('click', load);

        document.getElementById('clear-sales-filters')?.addEventListener('click', () => {
            filters = { q: '', from: '', to: '', status: 'all', payment_method: '', min_usd: '', max_usd: '', page: 1, per_page: 15 };
            load();
        });

        document.getElementById('sales-filter-form')?.addEventListener('submit', (e) => {
            e.preventDefault();
            filters.q = document.getElementById('sf-q').value.trim();
            filters.from = document.getElementById('sf-from').value;
            filters.to = document.getElementById('sf-to').value;
            filters.payment_method = document.getElementById('sf-method').value;
            filters.min_usd = document.getElementById('sf-min').value.trim();
            filters.max_usd = document.getElementById('sf-max').value.trim();
            filters.page = 1;
            load();
        });

        container.querySelectorAll('[data-s-status]').forEach((btn) => {
            btn.addEventListener('click', () => {
                filters.status = btn.dataset.sStatus;
                filters.page = 1;
                load();
            });
        });

        document.getElementById('s-prev-page')?.addEventListener('click', () => {
            if (filters.page > 1) {
                filters.page -= 1;
                load();
            }
        });

        document.getElementById('s-next-page')?.addEventListener('click', () => {
            if (filters.page < meta.total_pages) {
                filters.page += 1;
                load();
            }
        });

        container.querySelectorAll('[data-sale-detail]').forEach((btn) => {
            btn.addEventListener('click', () => openSaleDetailModal(btn.dataset.saleDetail));
        });

        container.querySelectorAll('[data-go-contacts]').forEach((btn) => {
            btn.addEventListener('click', () => navigate('/contactos'));
        });

        container.querySelectorAll('[data-ticket-html]').forEach((btn) => {
            btn.addEventListener('click', () => api.openTicket(btn.dataset.ticketHtml, 'html'));
        });

        container.querySelectorAll('[data-ticket-txt]').forEach((btn) => {
            btn.addEventListener('click', () => api.openTicket(btn.dataset.ticketTxt, 'text'));
        });

        container.querySelectorAll('[data-void]').forEach((btn) => {
            btn.addEventListener('click', () => handleVoidSale(btn.dataset.void, btn.dataset.invoice, btn.dataset.credit === '1'));
        });
    }

    await load();
}
