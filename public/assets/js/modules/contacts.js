import { escapeHtml, formatUsdCents, formatVesCents, store } from '../store.js';
import { confirmAction, toastError, toastInfo, toastSuccess, toastWarning } from '../ui/alerts.js';
import { closeModal, openFormModal, openViewModal } from '../ui/modal.js';

export async function renderContacts(container, api, navigate) {
    let searchQuery = '';
    let activeFilter = 'all';
    let currentPage = 1;
    const perPage = 12;
    let items = [];
    let meta = { page: 1, per_page: perPage, total: 0, total_pages: 1 };

    const isAdmin = store.user?.role === 'TENANT_ADMIN';

    async function load() {
        container.innerHTML = '<div class="muted">Cargando directorio de contactos y cartera...</div>';
        const params = new URLSearchParams({
            filter: activeFilter,
            page: String(currentPage),
            per_page: String(perPage),
        });
        if (searchQuery) params.set('q', searchQuery);

        const res = await api.request('GET', `/api/v1/customers?${params.toString()}`);
        items = res.data || [];
        meta = res.meta || { page: 1, per_page: perPage, total: items.length, total_pages: 1 };
        render();
    }

    function portfolioBadge(portfolio) {
        if (portfolio.status === 'OVERDUE') {
            return `<span class="badge badge-danger">En mora · ${portfolio.overdue_days}d</span>`;
        }
        if (portfolio.status === 'PENDING') {
            return '<span class="badge badge-warn">Pendiente</span>';
        }
        return '<span class="badge badge-ok">Al día</span>';
    }

    function openCustomerFormModal(existing = null) {
        const isEdit = existing !== null;
        openFormModal({
            title: isEdit ? `Editar contacto — ${existing.full_name}` : 'Nuevo contacto',
            subtitle: 'Normaliza automáticamente cédula/RIF (V-, E-, J-, G-) y WhatsApp (+58...).',
            size: 'md',
            submitText: isEdit ? 'Guardar cambios' : 'Crear contacto',
            bodyHtml: `
                <div class="form-grid">
                    <div class="field span-2">
                        <label for="ct-name">Nombre completo o razón social</label>
                        <input type="text" id="ct-name" class="input" required value="${escapeHtml(existing?.full_name || '')}" placeholder="Ej. María González">
                    </div>
                    <div class="field">
                        <label for="ct-doc">Cédula / RIF</label>
                        <input type="text" id="ct-doc" class="input" required value="${escapeHtml(existing?.document_id || '')}" placeholder="Ej. V-18123456 o J-40123456-7">
                    </div>
                    <div class="field">
                        <label for="ct-wa">WhatsApp (opcional)</label>
                        <input type="text" id="ct-wa" class="input" value="${escapeHtml(existing?.whatsapp_phone || '')}" placeholder="Ej. 04141234567 o +584141234567">
                    </div>
                    <div class="field">
                        <label for="ct-limit">Límite de crédito USD (opcional)</label>
                        <input type="text" id="ct-limit" class="input" value="${escapeHtml(existing?.credit_limit_usd || '')}" placeholder="Ej. 100.00 (vacío = sin tope)">
                    </div>
                    <div class="field">
                        <label for="ct-email">Correo electrónico (opcional)</label>
                        <input type="email" id="ct-email" class="input" value="${escapeHtml(existing?.email || '')}" placeholder="cliente@correo.com">
                    </div>
                </div>
            `,
            onSubmit: async (form) => {
                const payload = {
                    full_name: form.querySelector('#ct-name').value.trim(),
                    document_id: form.querySelector('#ct-doc').value.trim(),
                    whatsapp_phone: form.querySelector('#ct-wa').value.trim() || null,
                    credit_limit_usd: form.querySelector('#ct-limit').value.trim() || null,
                    email: form.querySelector('#ct-email').value.trim() || null,
                };
                if (isEdit) {
                    await api.request('PUT', `/api/v1/customers/${existing.id}`, payload);
                    toastSuccess('Contacto actualizado correctamente.');
                } else {
                    await api.request('POST', '/api/v1/customers', payload);
                    toastSuccess('Contacto creado correctamente.');
                }
                await load();
            },
        });
    }

    async function openWhatsAppModal(customer) {
        if (!customer.whatsapp_phone) {
            toastWarning('Este contacto no tiene número de WhatsApp registrado.');
            return;
        }
        try {
            const res = await api.request('GET', `/api/v1/customers/${customer.id}/whatsapp-statement`);
            const data = res.data;
            openFormModal({
                title: `Mensaje / Recordatorio WhatsApp — ${customer.full_name}`,
                subtitle: `Destino normalizado: ${data.phone_number} · Puedes editar el mensaje antes de enviar.`,
                size: 'md',
                submitText: 'Abrir en WhatsApp',
                cancelText: 'Cerrar',
                bodyHtml: `
                    <div class="stack">
                        <div class="field">
                            <label for="wa-msg-editor">Plantilla de estado de cuenta / mensaje</label>
                            <textarea id="wa-msg-editor" class="input" rows="10" required>${escapeHtml(data.message)}</textarea>
                        </div>
                        <div class="row-between">
                            <span class="muted small">Incluye conversión bimonetaria a tasa vigente y datos bancarios del comercio.</span>
                            <button type="button" id="wa-copy-btn" class="btn btn-secondary btn-sm">Copiar texto</button>
                        </div>
                    </div>
                `,
                onMount: (backdrop) => {
                    backdrop.querySelector('#wa-copy-btn')?.addEventListener('click', async () => {
                        const text = backdrop.querySelector('#wa-msg-editor').value;
                        try {
                            await navigator.clipboard.writeText(text);
                            toastInfo('Mensaje copiado al portapapeles.');
                        } catch {
                            toastWarning('No se pudo copiar automáticamente.');
                        }
                    });
                },
                onSubmit: async (form) => {
                    const customMessage = form.querySelector('#wa-msg-editor').value.trim();
                    const url = `https://wa.me/${encodeURIComponent(data.whatsapp_digits)}?text=${encodeURIComponent(customMessage)}`;
                    window.open(url, '_blank');
                    toastSuccess('Abriendo WhatsApp con el mensaje preparado.');
                },
            });
        } catch (err) {
            toastError(err.message);
        }
    }

    function openQuickPaymentModal(creditId, customerName, balanceUsd, balanceVes) {
        openFormModal({
            title: `Registrar abono — ${customerName}`,
            subtitle: `Saldo de la cuenta: USD ${balanceUsd} (Bs. ${balanceVes}) · Abonos en Bs. se convierten a tasa BCV vigente.`,
            size: 'sm',
            submitText: 'Registrar abono',
            bodyHtml: `
                <div class="stack">
                    <div class="field">
                        <label for="qp-method">Método de pago</label>
                        <select id="qp-method" class="input">
                            <option value="CASH_USD">Efectivo USD</option>
                            <option value="PAGO_MOVIL">Pago Móvil (Bs.)</option>
                            <option value="CASH_VES">Efectivo Bs.</option>
                            <option value="POS_CARD">Punto de Venta (Bs.)</option>
                            <option value="BANK_TRANSFER">Transferencia (Bs.)</option>
                        </select>
                    </div>
                    <div class="field">
                        <label for="qp-amount" id="qp-amount-label">Monto en USD</label>
                        <input type="text" id="qp-amount" class="input" required value="${escapeHtml(balanceUsd)}">
                    </div>
                    <div class="field">
                        <label for="qp-ref">Referencia (opcional)</label>
                        <input type="text" id="qp-ref" class="input" placeholder="Ej. PM-445566">
                    </div>
                </div>
            `,
            onMount: (backdrop) => {
                const methodSel = backdrop.querySelector('#qp-method');
                const label = backdrop.querySelector('#qp-amount-label');
                const input = backdrop.querySelector('#qp-amount');
                methodSel.addEventListener('change', () => {
                    const isUsd = methodSel.value === 'CASH_USD';
                    label.textContent = isUsd ? 'Monto en USD' : 'Monto en Bolívares (VES)';
                    input.value = isUsd ? balanceUsd : balanceVes;
                });
            },
            onSubmit: async (form) => {
                const method = form.querySelector('#qp-method').value;
                const currency = method === 'CASH_USD' ? 'USD' : 'VES';
                await api.request('POST', `/api/v1/credits/${creditId}/payments`, {
                    method,
                    currency,
                    amount: form.querySelector('#qp-amount').value.trim(),
                    reference: form.querySelector('#qp-ref').value.trim() || null,
                });
                toastSuccess('Abono aplicado correctamente.');
                await load();
            },
        });
    }

    async function openCustomerDetailModal(customerId) {
        try {
            const res = await api.request('GET', `/api/v1/customers/${customerId}`);
            const { customer, currency_policy: policy, credits } = res.data;
            const pf = customer.portfolio;

            openViewModal({
                title: customer.full_name,
                subtitle: `${customer.document_id}${customer.whatsapp_phone ? ` · ${customer.whatsapp_phone}` : ''}${customer.email ? ` · ${customer.email}` : ''}`,
                size: 'lg',
                bodyHtml: `
                    <div class="grid-2" style="margin-bottom:12px;">
                        <div class="card">
                            <div class="row-between">
                                <span class="muted small">Saldo pendiente total</span>
                                ${portfolioBadge(pf)}
                            </div>
                            <div class="kpi-value">${formatUsdCents(pf.balance.usd_cents)}</div>
                            <div class="muted small">${formatVesCents(pf.balance.ves_cents)} (Tasa vigente: Bs. ${escapeHtml(policy.current_rate)})</div>
                        </div>
                        <div class="card">
                            <div class="muted small">Límite de crédito y vencimiento</div>
                            <div class="kpi-value">${pf.credit_limit_usd ? `USD ${escapeHtml(pf.credit_limit_usd)}` : 'Sin tope'}</div>
                            <div class="muted small">
                                ${pf.available_credit_usd !== null ? `Disponible: USD ${escapeHtml(pf.available_credit_usd)}` : 'Sin restricción de cupo'}
                                ${pf.next_due_date ? ` · Próx. vence: ${escapeHtml(pf.next_due_date.slice(0, 10))}` : ''}
                            </div>
                        </div>
                    </div>

                    <div class="alert" style="margin-bottom:14px;">
                        <strong>Trazabilidad de moneda (${escapeHtml(policy.debt_base_currency)}):</strong> ${escapeHtml(policy.description)}
                    </div>

                    <h3 style="margin:0 0 8px;">Historial de compras a crédito y abonos (${credits.length})</h3>
                    ${credits.length === 0
                        ? '<p class="muted small">Este cliente no registra compras a crédito.</p>'
                        : `<div class="stack">
                            ${credits.map((c) => `
                                <div class="card" style="padding:12px;">
                                    <div class="row-between">
                                        <div>
                                            <strong>${escapeHtml(c.invoice_number)}</strong>
                                            <span class="badge ${c.status === 'PAID' ? 'badge-ok' : (c.status === 'OVERDUE' ? 'badge-danger' : 'badge-warn')}" style="margin-left:6px;">${escapeHtml(c.status)}${c.overdue_days > 0 ? ` · ${c.overdue_days}d` : ''}</span>
                                            <div class="muted small">Pactado: USD ${escapeHtml(c.original_usd)} ${c.sale_applied_rate ? `(Tasa factura: Bs. ${escapeHtml(c.sale_applied_rate)})` : ''} · Vence: ${escapeHtml(c.due_date.slice(0, 10))}</div>
                                        </div>
                                        <div style="text-align:right;">
                                            <strong>Saldo: ${formatUsdCents(c.balance.usd_cents)}</strong>
                                            <div class="muted small">${formatVesCents(c.balance.ves_cents)}</div>
                                            ${c.balance.usd_cents > 0 ? `<button type="button" class="btn btn-primary btn-sm mt" style="margin-top:6px;" data-det-pay="${escapeHtml(c.id)}" data-bal-usd="${escapeHtml(c.balance.usd)}" data-bal-ves="${escapeHtml(c.balance.ves)}">Abonar</button>` : ''}
                                        </div>
                                    </div>
                                    ${c.payments.length > 0 ? `
                                        <div class="table-wrap" style="margin-top:8px;">
                                            <table>
                                                <thead><tr><th>Fecha abono</th><th>Método</th><th>Pagado</th><th>Tasa BCV día</th><th>Acreditado USD</th><th>Ref.</th></tr></thead>
                                                <tbody>
                                                    ${c.payments.map((p) => `
                                                        <tr>
                                                            <td class="muted small">${escapeHtml(p.paid_at.slice(0, 16).replace('T', ' '))}</td>
                                                            <td class="small">${escapeHtml(p.method)}</td>
                                                            <td class="small">${escapeHtml(p.currency)} ${escapeHtml(p.amount_paid)}</td>
                                                            <td class="muted small">Bs. ${escapeHtml(p.applied_rate)}</td>
                                                            <td><strong>USD ${escapeHtml(p.applied_usd)}</strong></td>
                                                            <td class="muted small">${escapeHtml(p.reference || '—')}</td>
                                                        </tr>
                                                    `).join('')}
                                                </tbody>
                                            </table>
                                        </div>
                                    ` : '<div class="muted small" style="margin-top:6px;">Sin abonos aplicados aún.</div>'}
                                </div>
                            `).join('')}
                        </div>`
                    }
                `,
                footerHtml: `
                    ${customer.whatsapp_phone ? '<button type="button" class="btn btn-secondary" id="det-wa-btn">WhatsApp</button>' : ''}
                    <button type="button" class="btn btn-primary" id="det-sell-btn">Vender a este cliente</button>
                `,
                onMount: (backdrop) => {
                    backdrop.querySelector('#det-wa-btn')?.addEventListener('click', () => {
                        closeModal();
                        openWhatsAppModal(customer);
                    });
                    backdrop.querySelector('#det-sell-btn')?.addEventListener('click', () => {
                        closeModal();
                        store.pendingPosCustomerId = customer.id;
                        navigate('/ventas/vender');
                    });
                    backdrop.querySelectorAll('[data-det-pay]').forEach((btn) => {
                        btn.addEventListener('click', () => {
                            closeModal();
                            openQuickPaymentModal(btn.dataset.detPay, customer.full_name, btn.dataset.balUsd, btn.dataset.balVes);
                        });
                    });
                },
            });
        } catch (err) {
            toastError(err.message);
        }
    }

    function render() {
        container.innerHTML = `
            <div class="module-header">
                <div>
                    <h2>Contactos</h2>
                    <p class="module-subtitle">Clientes, estado de cartera bimonetaria (USD/Bs.), límites de crédito y recordatorios por WhatsApp.</p>
                </div>
                <button type="button" id="open-new-contact-modal" class="btn btn-primary">+ Nuevo contacto</button>
            </div>

            <div class="card">
                <div class="row-between" style="margin-bottom:12px;">
                    <form id="contacts-search-form" class="row" style="flex:1;max-width:360px;">
                        <input type="search" id="contacts-search-input" class="input" placeholder="Buscar nombre, cédula/RIF o WhatsApp..." value="${escapeHtml(searchQuery)}">
                        <button type="submit" class="btn btn-secondary">Buscar</button>
                    </form>
                    <div class="row wrap">
                        ${[
                            ['all', 'Todos'],
                            ['with_debt', 'Con deuda'],
                            ['overdue', 'En mora'],
                            ['up_to_date', 'Al día'],
                            ['with_whatsapp', 'Con WhatsApp'],
                        ].map(([key, label]) => `
                            <button type="button" class="btn ${activeFilter === key ? 'btn-primary' : 'btn-secondary'} btn-sm" data-c-filter="${key}">${label}</button>
                        `).join('')}
                    </div>
                </div>

                ${items.length === 0
                    ? '<p class="muted small" style="padding:22px 0;text-align:center;">No se encontraron contactos con los filtros aplicados.</p>'
                    : `<div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Cliente</th>
                                    <th>WhatsApp</th>
                                    <th>Estado cartera</th>
                                    <th>Saldo pendiente</th>
                                    <th>Límite / Vencimiento</th>
                                    <th>Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${items.map((c) => {
                                    const pf = c.portfolio;
                                    const hasDebt = pf.balance.usd_cents > 0;
                                    return `
                                        <tr>
                                            <td>
                                                <strong>${escapeHtml(c.full_name)}</strong>
                                                <div class="muted small">${escapeHtml(c.document_id)}</div>
                                            </td>
                                            <td>
                                                ${c.whatsapp_phone
                                                    ? `<button type="button" class="badge badge-ok" style="cursor:pointer;" data-wa-pill="${escapeHtml(c.id)}" title="Abrir mensaje o recordatorio WhatsApp">${escapeHtml(c.whatsapp_phone)}</button>`
                                                    : '<span class="muted small">Sin WhatsApp</span>'
                                                }
                                            </td>
                                            <td>${portfolioBadge(pf)}</td>
                                            <td>
                                                <strong>${formatUsdCents(pf.balance.usd_cents)}</strong>
                                                <div class="muted small">${hasDebt ? formatVesCents(pf.balance.ves_cents) : 'Sin deuda'}</div>
                                            </td>
                                            <td class="muted small">
                                                <div>Límite: ${pf.credit_limit_usd ? `USD ${escapeHtml(pf.credit_limit_usd)}` : 'Sin tope'}</div>
                                                <div>${pf.next_due_date ? `Vence: ${escapeHtml(pf.next_due_date.slice(0, 10))}` : '—'}</div>
                                            </td>
                                            <td>
                                                <div class="row wrap">
                                                    <button type="button" class="btn btn-secondary btn-sm" data-c-detail="${escapeHtml(c.id)}">Detalle</button>
                                                    <button type="button" class="btn btn-ghost btn-sm" data-c-edit="${escapeHtml(c.id)}">Editar</button>
                                                    ${hasDebt && pf.primary_credit_account_id ? `<button type="button" class="btn btn-primary btn-sm" data-c-pay="${escapeHtml(c.id)}">Abonar</button>` : ''}
                                                    <button type="button" class="btn btn-secondary btn-sm" data-c-sell="${escapeHtml(c.id)}">Vender</button>
                                                    ${isAdmin ? `<button type="button" class="btn btn-danger btn-sm" data-c-delete="${escapeHtml(c.id)}">Baja</button>` : ''}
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
                    <span class="muted small">Mostrando ${items.length} de ${meta.total} contactos · Página ${meta.page} de ${meta.total_pages}</span>
                    <div class="row">
                        <button type="button" id="c-prev-page" class="btn btn-secondary btn-sm" ${meta.page <= 1 ? 'disabled' : ''}>Anterior</button>
                        <button type="button" id="c-next-page" class="btn btn-secondary btn-sm" ${meta.page >= meta.total_pages ? 'disabled' : ''}>Siguiente</button>
                    </div>
                </div>
            </div>
        `;

        document.getElementById('open-new-contact-modal')?.addEventListener('click', () => openCustomerFormModal(null));

        document.getElementById('contacts-search-form')?.addEventListener('submit', (e) => {
            e.preventDefault();
            searchQuery = document.getElementById('contacts-search-input').value.trim();
            currentPage = 1;
            load();
        });

        container.querySelectorAll('[data-c-filter]').forEach((btn) => {
            btn.addEventListener('click', () => {
                activeFilter = btn.dataset.cFilter;
                currentPage = 1;
                load();
            });
        });

        document.getElementById('c-prev-page')?.addEventListener('click', () => {
            if (currentPage > 1) {
                currentPage -= 1;
                load();
            }
        });

        document.getElementById('c-next-page')?.addEventListener('click', () => {
            if (currentPage < meta.total_pages) {
                currentPage += 1;
                load();
            }
        });

        container.querySelectorAll('[data-wa-pill]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const c = items.find((item) => item.id === btn.dataset.waPill);
                if (c) openWhatsAppModal(c);
            });
        });

        container.querySelectorAll('[data-c-detail]').forEach((btn) => {
            btn.addEventListener('click', () => openCustomerDetailModal(btn.dataset.cDetail));
        });

        container.querySelectorAll('[data-c-edit]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const c = items.find((item) => item.id === btn.dataset.cEdit);
                if (c) openCustomerFormModal(c);
            });
        });

        container.querySelectorAll('[data-c-pay]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const c = items.find((item) => item.id === btn.dataset.cPay);
                if (!c || !c.portfolio.primary_credit_account_id) return;
                openQuickPaymentModal(
                    c.portfolio.primary_credit_account_id,
                    c.full_name,
                    c.portfolio.balance.usd,
                    c.portfolio.balance.ves,
                );
            });
        });

        container.querySelectorAll('[data-c-sell]').forEach((btn) => {
            btn.addEventListener('click', () => {
                store.pendingPosCustomerId = btn.dataset.cSell;
                navigate('/ventas/vender');
            });
        });

        container.querySelectorAll('[data-c-delete]').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const c = items.find((item) => item.id === btn.dataset.cDelete);
                if (!c) return;
                const ok = await confirmAction({
                    title: `¿Dar de baja a "${c.full_name}"?`,
                    text: 'El contacto dejará de aparecer en el directorio activo y en el selector de ventas (si tiene deuda abierta, la operación será bloqueada).',
                    confirmText: 'Sí, dar de baja',
                    variant: 'danger',
                });
                if (!ok) return;
                try {
                    await api.request('DELETE', `/api/v1/customers/${c.id}`);
                    toastSuccess(`Contacto "${c.full_name}" dado de baja.`);
                    await load();
                } catch (err) {
                    toastError(err.message);
                }
            });
        });
    }

    await load();
}
