import { escapeHtml, formatRateVe, formatUsdDecimal, formatVesDecimal, store } from '../store.js';
import { confirmAction, confirmWithInput, toastError, toastInfo, toastSuccess } from '../ui/alerts.js';
import { openFormModal, openViewModal } from '../ui/modal.js';

const CATEGORY_LABELS = {
    INVENTORY: 'Inventario',
    FINANCES: 'Finanzas',
    CATALOG: 'Catálogo',
    OPERATIONS: 'Operación',
    LICENSES: 'Licencias y Comercios',
    MASTER_CATALOG: 'Catálogo Maestro',
    EXCHANGE_RATE: 'Tasa BCV',
};

function formatDateTime(iso) {
    if (!iso) return '—';
    return String(iso).slice(0, 16).replace('T', ' ');
}

export async function renderAlertsCenter(container, api, navigate, { scope = 'tenant', onAlertsChanged = null, refreshRate = null } = {}) {
    const isPlatform = scope === 'platform';
    const isTenantAdmin = store.user?.role === 'TENANT_ADMIN';
    const endpoint = isPlatform ? '/api/v1/platform/alerts' : '/api/v1/alerts';

    let summary = null;
    let severityTab = 'ALL'; // 'ALL' | 'CRITICAL' | 'WARNING'
    let categoryFilter = 'ALL';
    let searchQuery = '';

    async function load() {
        container.innerHTML = '<div class="muted">Analizando alertas en tiempo real...</div>';
        const res = await api.request('GET', endpoint);
        summary = res.data;
        if (typeof onAlertsChanged === 'function') {
            onAlertsChanged(summary);
        }
        draw();
    }

    function openAdjustStockModal(item) {
        const p = item.action_payload || {};
        const currentStock = Number(p.stock_quantity ?? 0);
        const suggestedQty = Number(p.suggested_restock_qty ?? 5);

        openFormModal({
            title: `Ajustar stock — ${p.name || item.title}`,
            subtitle: `SKU ${p.local_sku || ''} · Stock actual: ${currentStock} ${p.unit_label || 'und'} (mín. ${p.min_stock_quantity ?? 0})`,
            size: 'md',
            submitText: 'Guardar ajuste auditado',
            bodyHtml: `
                <div class="form-grid">
                    <div class="field">
                        <label for="zc-adj-type">Tipo de movimiento</label>
                        <select id="zc-adj-type" class="input">
                            <option value="PURCHASE" selected>Entrada / Reposición (+)</option>
                            <option value="MANUAL_OUT">Salida / Merma (-)</option>
                            <option value="ADJUSTMENT">Ajuste directo (conteo físico)</option>
                        </select>
                    </div>
                    <div class="field">
                        <label id="zc-adj-qty-label" for="zc-adj-qty">Cantidad a ingresar</label>
                        <input id="zc-adj-qty" class="input" type="number" min="0" step="1" required value="${suggestedQty}">
                    </div>
                    <div class="field span-2">
                        <div id="zc-adj-preview" class="credit-preview-box small"></div>
                    </div>
                    <div class="field span-2">
                        <label for="zc-adj-notes">Motivo / observación (obligatorio)</label>
                        <textarea id="zc-adj-notes" class="input" rows="2" required placeholder="Ej. Reposición de mercancía desde Zona Crítica"></textarea>
                    </div>
                </div>
            `,
            onMount: (backdrop) => {
                const typeSel = backdrop.querySelector('#zc-adj-type');
                const qtyInp = backdrop.querySelector('#zc-adj-qty');
                const qtyLbl = backdrop.querySelector('#zc-adj-qty-label');
                const preview = backdrop.querySelector('#zc-adj-preview');

                const updatePreview = () => {
                    const mode = typeSel.value;
                    const val = parseInt(qtyInp.value || '0', 10);
                    let resulting = currentStock;
                    let delta = 0;

                    if (mode === 'PURCHASE') {
                        qtyLbl.textContent = 'Cantidad a ingresar (+)';
                        resulting = currentStock + Math.max(0, val);
                        delta = resulting - currentStock;
                    } else if (mode === 'MANUAL_OUT') {
                        qtyLbl.textContent = 'Cantidad a descontar (-)';
                        resulting = currentStock - Math.max(0, val);
                        delta = resulting - currentStock;
                    } else {
                        qtyLbl.textContent = 'Stock físico exacto';
                        resulting = val;
                        delta = resulting - currentStock;
                    }

                    const invalid = Number.isNaN(resulting) || resulting < 0;
                    const deltaStr = delta > 0 ? `+${delta}` : String(delta);
                    preview.innerHTML = invalid
                        ? '<span class="text-danger"><strong>Stock resultante negativo no permitido.</strong></span>'
                        : `<div class="row-between"><span>Stock actual: <strong>${currentStock}</strong></span><span>Variación: <strong class="${delta >= 0 ? 'delta-pos' : 'delta-neg'}">${deltaStr}</strong></span><span>Nuevo stock: <strong>${resulting}</strong></span></div>`;
                };

                typeSel.addEventListener('change', () => {
                    if (typeSel.value === 'ADJUSTMENT') {
                        qtyInp.value = String(currentStock);
                    } else if (typeSel.value === 'PURCHASE') {
                        qtyInp.value = String(suggestedQty);
                    } else {
                        qtyInp.value = '1';
                    }
                    updatePreview();
                });
                qtyInp.addEventListener('input', updatePreview);
                updatePreview();
            },
            onSubmit: async (form) => {
                const mode = form.querySelector('#zc-adj-type').value;
                const val = parseInt(form.querySelector('#zc-adj-qty').value || '0', 10);
                const notes = form.querySelector('#zc-adj-notes').value.trim();

                if (!notes) {
                    throw new Error('Debes indicar un motivo para registrar el ajuste auditado.');
                }

                const newStock = mode === 'PURCHASE'
                    ? currentStock + val
                    : (mode === 'MANUAL_OUT' ? currentStock - val : val);

                if (Number.isNaN(newStock) || newStock < 0) {
                    throw new Error('El stock resultante no puede ser negativo.');
                }
                if (newStock === currentStock) {
                    throw new Error('El nuevo stock es igual al actual.');
                }

                await api.request('PUT', `/api/v1/inventory/${p.product_id}`, {
                    stock_quantity: newStock,
                    movement_type: mode,
                    notes,
                });
                toastSuccess(`Stock de ${p.name} actualizado a ${newStock} ${p.unit_label || 'und'}.`);
                await load();
            },
        });
    }

    function openCreditPaymentModal(item) {
        const p = item.action_payload || {};
        const balUsd = Number(p.balance_usd || 0);
        const currentRate = Number(p.current_bcv_rate || store.rateStr || 1);
        const histRate = p.sale_applied_rate ? Number(p.sale_applied_rate) : null;

        openFormModal({
            title: `Registrar abono — ${p.customer_name || ''}`,
            subtitle: `${p.invoice_number || ''} · Saldo pendiente: ${formatUsdDecimal(p.balance_usd)} (${formatVesDecimal(p.balance_ves)})`,
            size: 'md',
            submitText: 'Registrar abono',
            bodyHtml: `
                <div class="alert" style="margin-bottom:12px;">
                    <div class="small"><strong>Regla bimonetaria:</strong> la deuda se mantiene en <strong>USD</strong>. Los abonos en bolívares (Bs.) se convierten con la <strong>tasa BCV vigente del día (${formatRateVe(currentRate)})</strong>${histRate ? ` · Tasa histórica de emisión: ${formatRateVe(histRate)}` : ''}.</div>
                </div>
                <div class="form-grid">
                    <div class="field">
                        <label for="zc-pay-method">Método de pago</label>
                        <select id="zc-pay-method" class="input">
                            <option value="CASH_USD">Efectivo USD</option>
                            <option value="PAGO_MOVIL">Pago Móvil (Bs.)</option>
                            <option value="BANK_TRANSFER">Transferencia (Bs.)</option>
                            <option value="POS_CARD">Punto de Venta (Bs.)</option>
                            <option value="CASH_VES">Efectivo Bs.</option>
                        </select>
                    </div>
                    <div class="field">
                        <label id="zc-pay-amt-lbl" for="zc-pay-amt">Monto recibido (USD)</label>
                        <input id="zc-pay-amt" class="input" type="number" step="0.01" min="0.01" required value="${balUsd.toFixed(2)}">
                    </div>
                    <div class="field span-2">
                        <div id="zc-pay-preview" class="credit-preview-box small"></div>
                    </div>
                    <div class="field span-2">
                        <label for="zc-pay-ref">Referencia bancaria / nota (opcional)</label>
                        <input id="zc-pay-ref" class="input" placeholder="Ej. Pago móvil ref #4821">
                    </div>
                </div>
            `,
            onMount: (backdrop) => {
                const methodSel = backdrop.querySelector('#zc-pay-method');
                const amtInp = backdrop.querySelector('#zc-pay-amt');
                const amtLbl = backdrop.querySelector('#zc-pay-amt-lbl');
                const prev = backdrop.querySelector('#zc-pay-preview');

                const update = () => {
                    const isUsd = methodSel.value === 'CASH_USD';
                    const raw = Number(amtInp.value || 0);
                    const equivUsd = isUsd ? raw : (currentRate > 0 ? raw / currentRate : 0);
                    const equivVes = isUsd ? raw * currentRate : raw;
                    const remUsd = Math.max(0, balUsd - equivUsd);
                    const over = equivUsd > balUsd + 0.01;
                    prev.innerHTML = over
                        ? `<span class="text-danger"><strong>El monto (${formatUsdDecimal(equivUsd)}) supera el saldo pendiente (${formatUsdDecimal(balUsd)}).</strong></span>`
                        : `<div class="row-between"><span>Equivalente: <strong>${formatUsdDecimal(equivUsd)}</strong> (${formatVesDecimal(equivVes)})</span><span>Saldo restante: <strong>${formatUsdDecimal(remUsd)}</strong></span></div>`;
                };

                methodSel.addEventListener('change', () => {
                    const isUsd = methodSel.value === 'CASH_USD';
                    amtLbl.textContent = isUsd ? 'Monto recibido (USD)' : 'Monto recibido (Bs.)';
                    amtInp.value = isUsd ? balUsd.toFixed(2) : (balUsd * currentRate).toFixed(2);
                    update();
                });
                amtInp.addEventListener('input', update);
                update();
            },
            onSubmit: async (form) => {
                const method = form.querySelector('#zc-pay-method').value;
                const currency = method === 'CASH_USD' ? 'USD' : 'VES';
                const amount = form.querySelector('#zc-pay-amt').value;
                const reference = form.querySelector('#zc-pay-ref').value.trim();

                await api.request('POST', `/api/v1/credits/${p.credit_account_id}/payments`, {
                    method,
                    currency,
                    amount: String(amount),
                    reference: reference || null,
                });
                toastSuccess('Abono registrado y reflejado en flujo de caja.');
                await load();
            },
        });
    }

    async function openWhatsAppReminder(item) {
        const p = item.action_payload || {};
        try {
            const url = item.action_type === 'CUSTOMER_STATEMENT'
                ? `/api/v1/customers/${p.customer_id}/whatsapp-statement`
                : `/api/v1/credits/${p.credit_account_id}/whatsapp-reminder`;
            const res = await api.request('GET', url);
            const d = res.data;
            const phone = d.phone || p.whatsapp_phone || '';
            const defaultMsg = d.message || '';

            openFormModal({
                title: `Recordatorio por WhatsApp — ${p.customer_name || ''}`,
                subtitle: phone ? `Destino normalizado: ${phone}` : 'Verifica el número de WhatsApp',
                size: 'md',
                submitText: 'Abrir en WhatsApp',
                bodyHtml: `
                    <div class="field">
                        <label for="zc-wa-msg">Mensaje previo (editable)</label>
                        <textarea id="zc-wa-msg" class="input" rows="7" required>${escapeHtml(defaultMsg)}</textarea>
                    </div>
                `,
                onSubmit: async (form) => {
                    const msg = form.querySelector('#zc-wa-msg').value.trim();
                    const cleanDigits = String(phone).replace(/\D/g, '');
                    const waLink = cleanDigits
                        ? `https://wa.me/${cleanDigits}?text=${encodeURIComponent(msg)}`
                        : (d.whatsapp_url || '');
                    if (!waLink) {
                        throw new Error('El cliente no tiene un número de WhatsApp válido registrado.');
                    }
                    window.open(waLink, '_blank', 'noopener');
                    toastSuccess('Abriendo conversación de WhatsApp...');
                },
            });
        } catch (err) {
            toastError(err.message);
        }
    }

    function openEditProductModal(item) {
        const p = item.action_payload || {};
        openFormModal({
            title: `Corregir producto — ${p.name || ''}`,
            subtitle: `SKU ${p.local_sku || ''} · Ajusta precio, costo o código EAN directamente.`,
            size: 'md',
            submitText: 'Guardar corrección',
            bodyHtml: `
                <div class="form-grid">
                    <div class="field">
                        <label for="zc-prod-cost">Costo base (USD)</label>
                        <input id="zc-prod-cost" class="input" type="number" step="0.01" min="0" required value="${escapeHtml(p.cost_usd || '0.00')}">
                    </div>
                    <div class="field">
                        <label for="zc-prod-price">Precio de venta (USD)</label>
                        <input id="zc-prod-price" class="input" type="number" step="0.01" min="0.01" required value="${escapeHtml(p.sale_price_usd || '0.00')}">
                    </div>
                    <div class="field">
                        <label for="zc-prod-min">Stock mínimo</label>
                        <input id="zc-prod-min" class="input" type="number" min="0" step="1" required value="${p.min_stock_quantity ?? 0}">
                    </div>
                    ${p.is_custom ? `
                        <div class="field">
                            <label for="zc-prod-ean">Código EAN / UPC (opcional)</label>
                            <input id="zc-prod-ean" class="input" value="${escapeHtml(p.barcode && !String(p.barcode).startsWith('INT-') ? p.barcode : '')}" placeholder="Ej. 7591016001011">
                        </div>
                    ` : ''}
                </div>
            `,
            onSubmit: async (form) => {
                const payload = {
                    cost_usd: form.querySelector('#zc-prod-cost').value,
                    sale_price_usd: form.querySelector('#zc-prod-price').value,
                    min_stock_quantity: parseInt(form.querySelector('#zc-prod-min').value || '0', 10),
                };
                const eanInput = form.querySelector('#zc-prod-ean');
                if (eanInput && eanInput.value.trim() !== '') {
                    payload.custom_barcode = eanInput.value.trim();
                }
                await api.request('PUT', `/api/v1/inventory/${p.product_id}`, payload);
                toastSuccess('Producto actualizado correctamente.');
                await load();
            },
        });
    }

    async function openSaleDetailModal(item) {
        const p = item.action_payload || {};
        try {
            const s = (await api.request('GET', `/api/v1/sales/${p.sale_id}`)).data;
            openViewModal({
                title: `Detalle de venta anulada — ${s.invoice_number}`,
                subtitle: `Fecha: ${formatDateTime(s.created_at)} · Tasa histórica: ${formatRateVe(s.applied_rate)}`,
                size: 'lg',
                bodyHtml: `
                    <div class="alert alert-danger" style="margin-bottom:12px;">
                        <strong>Anulada:</strong> ${escapeHtml(s.void_reason || 'Sin motivo')}
                    </div>
                    <div class="table-wrap">
                        <table>
                            <thead><tr><th>Producto</th><th>Cant.</th><th>Precio USD</th><th>Subtotal</th></tr></thead>
                            <tbody>
                                ${(s.items || []).map((it) => `
                                    <tr>
                                        <td>${escapeHtml(it.product_name)} <span class="muted small">(${escapeHtml(it.local_sku)})</span></td>
                                        <td>${it.quantity}</td>
                                        <td>${formatUsdDecimal(it.unit_price_usd)}</td>
                                        <td><strong>${formatUsdDecimal(it.line_total_usd)}</strong></td>
                                    </tr>
                                `).join('')}
                            </tbody>
                        </table>
                    </div>
                    <div class="row-between mt">
                        <span class="muted">Total histórico anulado</span>
                        <strong>${formatUsdDecimal(s.total.usd)} · ${formatVesDecimal(s.total.ves)}</strong>
                    </div>
                `,
            });
        } catch (err) {
            toastError(err.message);
        }
    }

    async function openKardexModal(item) {
        const p = item.action_payload || {};
        try {
            const d = (await api.request('GET', `/api/v1/inventory/${p.product_id}/movements`)).data;
            openViewModal({
                title: `Kardex — ${d.product.name}`,
                subtitle: `SKU ${d.product.local_sku} · Stock actual: ${d.product.stock_quantity} (mín. ${d.product.min_stock_quantity})`,
                size: 'lg',
                bodyHtml: `
                    <div class="table-wrap" style="max-height:360px;overflow-y:auto;">
                        <table>
                            <thead><tr><th>Fecha</th><th>Movimiento</th><th>Stock</th><th>Variación</th><th>Usuario</th><th>Motivo</th></tr></thead>
                            <tbody>
                                ${(d.movements || []).slice(0, 25).map((m) => `
                                    <tr>
                                        <td class="muted small">${escapeHtml(formatDateTime(m.created_at))}</td>
                                        <td><span class="badge">${escapeHtml(m.movement_label || m.movement_type)}</span></td>
                                        <td class="small">${m.previous_stock} → <strong>${m.resulting_stock}</strong></td>
                                        <td class="${m.quantity_delta >= 0 ? 'delta-pos' : 'delta-neg'}"><strong>${m.quantity_delta > 0 ? '+' : ''}${m.quantity_delta}</strong></td>
                                        <td class="small">${escapeHtml(m.performed_by_name || 'Sistema')}</td>
                                        <td class="muted small">${escapeHtml(m.notes || '—')}</td>
                                    </tr>
                                `).join('')}
                            </tbody>
                        </table>
                    </div>
                `,
            });
        } catch (err) {
            toastError(err.message);
        }
    }

    // --- Acciones SuperAdmin ---
    async function verifyMasterProduct(item) {
        const p = item.action_payload || {};
        const ok = await confirmAction({
            title: '¿Verificar y aprobar producto maestro?',
            text: `${p.name} (${p.barcode}) quedará disponible como verificado para todos los comercios.`,
            confirmText: 'Sí, verificar',
            variant: 'primary',
        });
        if (!ok) return;
        try {
            await api.request('PATCH', `/api/v1/master-catalog/${p.master_product_id}/curate`, { status: 'VERIFIED' });
            toastSuccess(`Producto "${p.name}" verificado.`);
            await load();
        } catch (err) {
            toastError(err.message);
        }
    }

    async function rejectMasterProduct(item) {
        const p = item.action_payload || {};
        const reason = await confirmWithInput({
            title: `Rechazar "${p.name}"`,
            text: 'Indica el motivo breve del rechazo (se guardará en auditoría).',
            placeholder: 'Ej. Producto duplicado o datos incompletos',
            confirmText: 'Rechazar producto',
            variant: 'danger',
        });
        if (!reason) return;
        try {
            await api.request('PATCH', `/api/v1/master-catalog/${p.master_product_id}/curate`, {
                status: 'REJECTED',
                rejection_reason: reason,
            });
            toastSuccess('Producto maestro rechazado con motivo registrado.');
            await load();
        } catch (err) {
            toastError(err.message);
        }
    }

    function openEditMasterEanModal(item) {
        const p = item.action_payload || {};
        openFormModal({
            title: `Corregir EAN — ${p.name}`,
            subtitle: `Código actual: ${p.barcode} · Ingresa un EAN/UPC GS1 válido de 8, 12, 13 o 14 dígitos.`,
            size: 'md',
            submitText: 'Actualizar EAN',
            bodyHtml: `
                <div class="form-grid">
                    <div class="field span-2">
                        <label for="zc-mp-ean">Nuevo código EAN / UPC</label>
                        <input id="zc-mp-ean" class="input" required placeholder="Ej. 7591016001011">
                    </div>
                    <div class="field">
                        <label for="zc-mp-name">Nombre</label>
                        <input id="zc-mp-name" class="input" required value="${escapeHtml(p.name || '')}">
                    </div>
                    <div class="field">
                        <label for="zc-mp-brand">Marca</label>
                        <input id="zc-mp-brand" class="input" required value="${escapeHtml(p.brand || '')}">
                    </div>
                </div>
            `,
            onSubmit: async (form) => {
                await api.request('PUT', `/api/v1/master-catalog/${p.master_product_id}`, {
                    barcode: form.querySelector('#zc-mp-ean').value.trim(),
                    name: form.querySelector('#zc-mp-name').value.trim(),
                    brand: form.querySelector('#zc-mp-brand').value.trim(),
                    unit_of_measure: p.unit_of_measure || 'UNIT',
                    base_category: p.base_category || 'General',
                    short_description: p.short_description || null,
                    image_url: p.image_url || null,
                });
                toastSuccess('Código EAN actualizado correctamente.');
                await load();
            },
        });
    }

    function openRenewLicenseModal(item) {
        const p = item.action_payload || {};
        const nextYear = new Date(Date.now() + 365 * 86400000).toISOString().slice(0, 10);

        openFormModal({
            title: `Renovar licencia — ${p.business_name}`,
            subtitle: `Plan actual: ${p.plan_code} · Vencimiento actual: ${p.expires_at}`,
            size: 'sm',
            submitText: 'Renovar licencia',
            bodyHtml: `
                <div class="stack">
                    <div class="field">
                        <label for="zc-lic-plan">Plan</label>
                        <select id="zc-lic-plan" class="input">
                            <option value="BASIC" ${p.plan_code === 'BASIC' ? 'selected' : ''}>BASIC</option>
                            <option value="PRO" ${p.plan_code === 'PRO' ? 'selected' : ''}>PRO</option>
                            <option value="ENTERPRISE" ${p.plan_code === 'ENTERPRISE' ? 'selected' : ''}>ENTERPRISE</option>
                        </select>
                    </div>
                    <div class="field">
                        <label for="zc-lic-exp">Nueva fecha de vencimiento</label>
                        <input id="zc-lic-exp" class="input" type="date" required value="${nextYear}">
                    </div>
                    <div class="field">
                        <label for="zc-lic-grace">Días de gracia</label>
                        <input id="zc-lic-grace" class="input" type="number" min="0" max="30" required value="${p.grace_period_days ?? 3}">
                    </div>
                </div>
            `,
            onSubmit: async (form) => {
                const expDate = form.querySelector('#zc-lic-exp').value;
                await api.request('PUT', `/api/v1/tenants/${p.tenant_id}/license`, {
                    plan_code: form.querySelector('#zc-lic-plan').value,
                    expires_at: `${expDate}T23:59:59+00:00`,
                    grace_period_days: parseInt(form.querySelector('#zc-lic-grace').value || '3', 10),
                    revoked: false,
                });
                toastSuccess(`Licencia de ${p.business_name} renovada hasta ${expDate}.`);
                await load();
            },
        });
    }

    async function reactivateTenant(item) {
        const p = item.action_payload || {};
        const ok = await confirmAction({
            title: `¿Reactivar "${p.business_name}"?`,
            text: 'El comercio volverá a estado ACTIVO y podrá operar normalmente.',
            confirmText: 'Sí, reactivar',
            variant: 'primary',
        });
        if (!ok) return;
        try {
            await api.request('PATCH', `/api/v1/tenants/${p.tenant_id}/status`, { status: 'ACTIVE' });
            toastSuccess(`Comercio ${p.business_name} reactivado.`);
            await load();
        } catch (err) {
            toastError(err.message);
        }
    }

    async function syncBcvNow() {
        try {
            const res = await api.request('POST', '/api/v1/exchange-rate/sync-bcv');
            if (typeof refreshRate === 'function') {
                await refreshRate();
            }
            toastSuccess(`Tasa BCV sincronizada: ${formatRateVe(res.data.rate)}`);
            await load();
        } catch (err) {
            toastError(err.message);
        }
    }

    function openManualBcvModal(item) {
        const p = item.action_payload || {};
        openFormModal({
            title: 'Fijar tasa BCV global manual',
            subtitle: p.current_rate ? `Tasa anterior: ${formatRateVe(p.current_rate)}` : 'Sin tasa previa registrada',
            size: 'sm',
            submitText: 'Actualizar tasa global',
            bodyHtml: `
                <div class="stack">
                    <div class="field">
                        <label for="zc-bcv-val">Nueva tasa (Bs. por USD)</label>
                        <input id="zc-bcv-val" class="input" type="number" step="0.0001" min="0.0001" required value="${escapeHtml(p.current_rate || '')}" placeholder="Ej. 937.3500">
                    </div>
                    <div class="field">
                        <label for="zc-bcv-note">Motivo / referencia</label>
                        <input id="zc-bcv-note" class="input" required value="Actualización manual desde Zona Crítica">
                    </div>
                </div>
            `,
            onSubmit: async (form) => {
                await api.request('POST', '/api/v1/exchange-rate/global-manual', {
                    rate: form.querySelector('#zc-bcv-val').value,
                    notes: form.querySelector('#zc-bcv-note').value.trim(),
                });
                if (typeof refreshRate === 'function') {
                    await refreshRate();
                }
                toastSuccess('Tasa global actualizada.');
                await load();
            },
        });
    }

    function renderActionsFor(item) {
        if (!item.can_act) {
            return '<span class="muted small">Solo aviso operativo</span>';
        }
        const p = item.action_payload || {};
        if (item.action_type === 'ADJUST_STOCK') {
            return `<button type="button" class="btn btn-primary btn-sm" data-alert-act="adjust" data-alert-id="${escapeHtml(item.id)}">Ajustar stock</button>`;
        }
        if (item.action_type === 'CREDIT_PAYMENT') {
            return `
                <button type="button" class="btn btn-primary btn-sm" data-alert-act="pay" data-alert-id="${escapeHtml(item.id)}">Abonar</button>
                ${p.has_whatsapp ? `<button type="button" class="btn btn-secondary btn-sm" data-alert-act="wa" data-alert-id="${escapeHtml(item.id)}">WhatsApp</button>` : ''}
            `;
        }
        if (item.action_type === 'CUSTOMER_STATEMENT') {
            return `
                ${p.has_whatsapp ? `<button type="button" class="btn btn-primary btn-sm" data-alert-act="wa" data-alert-id="${escapeHtml(item.id)}">WhatsApp</button>` : ''}
                <button type="button" class="btn btn-secondary btn-sm" data-alert-act="go-contacts" data-alert-id="${escapeHtml(item.id)}">Ver cliente</button>
            `;
        }
        if (item.action_type === 'EDIT_PRODUCT') {
            return `<button type="button" class="btn btn-primary btn-sm" data-alert-act="edit-product" data-alert-id="${escapeHtml(item.id)}">Editar producto</button>`;
        }
        if (item.action_type === 'VIEW_SALE') {
            return `<button type="button" class="btn btn-secondary btn-sm" data-alert-act="view-sale" data-alert-id="${escapeHtml(item.id)}">Ver detalle</button>`;
        }
        if (item.action_type === 'VIEW_KARDEX') {
            return `<button type="button" class="btn btn-secondary btn-sm" data-alert-act="view-kardex" data-alert-id="${escapeHtml(item.id)}">Ver Kardex</button>`;
        }
        if (item.action_type === 'CURATE_MASTER_PRODUCT') {
            return `
                <button type="button" class="btn btn-primary btn-sm" data-alert-act="verify-mp" data-alert-id="${escapeHtml(item.id)}">Verificar</button>
                <button type="button" class="btn btn-secondary btn-sm" data-alert-act="edit-mp" data-alert-id="${escapeHtml(item.id)}">Editar</button>
                <button type="button" class="btn btn-danger btn-sm" data-alert-act="reject-mp" data-alert-id="${escapeHtml(item.id)}">Rechazar</button>
            `;
        }
        if (item.action_type === 'EDIT_MASTER_EAN') {
            return `<button type="button" class="btn btn-primary btn-sm" data-alert-act="edit-mp" data-alert-id="${escapeHtml(item.id)}">Corregir EAN</button>`;
        }
        if (item.action_type === 'RENEW_LICENSE') {
            return `<button type="button" class="btn btn-primary btn-sm" data-alert-act="renew-lic" data-alert-id="${escapeHtml(item.id)}">Renovar licencia</button>`;
        }
        if (item.action_type === 'ACTIVATE_TENANT') {
            return `<button type="button" class="btn btn-primary btn-sm" data-alert-act="activate-tenant" data-alert-id="${escapeHtml(item.id)}">Reactivar</button>`;
        }
        if (item.action_type === 'SYNC_BCV') {
            return `
                <button type="button" class="btn btn-primary btn-sm" data-alert-act="sync-bcv" data-alert-id="${escapeHtml(item.id)}">Sincronizar BCV</button>
                <button type="button" class="btn btn-secondary btn-sm" data-alert-act="manual-bcv" data-alert-id="${escapeHtml(item.id)}">Fijar manual</button>
            `;
        }
        return '';
    }

    function draw() {
        const items = summary?.items || [];
        const byCategory = summary?.by_category || {};
        const q = searchQuery.trim().toLowerCase();

        const filtered = items.filter((it) => {
            if (severityTab !== 'ALL' && it.severity !== severityTab) return false;
            if (categoryFilter !== 'ALL' && it.category !== categoryFilter) return false;
            if (q) {
                const hay = `${it.title} ${it.subtitle} ${it.badge_label} ${CATEGORY_LABELS[it.category] || ''}`.toLowerCase();
                if (!hay.includes(q)) return false;
            }
            return true;
        });

        const invAlertCount = Number(byCategory.INVENTORY || 0);
        const catEntries = Object.entries(byCategory);

        container.innerHTML = `
            <div class="module-header">
                <div>
                    <h2>${isPlatform ? 'Zona Crítica — Plataforma Global' : 'Zona Crítica — Centro de Alertas'}</h2>
                    <p class="module-subtitle">${isPlatform
                        ? 'Supervisión centralizada de licencias, curación del Catálogo Maestro, EANs y vigencia de la tasa BCV.'
                        : 'Todo lo que requiere atención inmediata en inventario, cobranza, catálogo y operación desde una sola pantalla.'}</p>
                </div>
                <div class="row wrap" style="gap:8px;">
                    ${!isPlatform && isTenantAdmin && invAlertCount > 0 ? `
                        <button type="button" id="zc-restock-xlsx" class="btn btn-primary btn-sm">Lista reposición (.xlsx)</button>
                        <button type="button" id="zc-restock-csv" class="btn btn-secondary btn-sm">Reposición (.csv)</button>
                    ` : ''}
                    <button type="button" id="zc-refresh-btn" class="btn btn-secondary btn-sm">Actualizar</button>
                </div>
            </div>

            <div class="grid-4" style="margin-bottom:14px;">
                <div class="kpi-card">
                    <div class="kpi-label">Alertas activas</div>
                    <div class="kpi-value">${summary.total}</div>
                    <div class="muted small">Actualizado ${escapeHtml(formatDateTime(summary.generated_at))}</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Críticas (acción inmediata)</div>
                    <div class="kpi-value" style="color:${summary.critical > 0 ? 'var(--danger)' : 'var(--accent-text)'};">${summary.critical}</div>
                    <div class="muted small">${summary.critical > 0 ? 'Prioridad alta' : 'Sin incidentes críticos'}</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Advertencias</div>
                    <div class="kpi-value" style="color:${summary.warning > 0 ? 'var(--warn)' : 'var(--accent-text)'};">${summary.warning}</div>
                    <div class="muted small">${summary.warning > 0 ? 'Preventivas / revisión' : 'Sin advertencias'}</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Estado general</div>
                    <div class="kpi-value" style="font-size:1.05rem;color:${summary.critical > 0 ? 'var(--danger)' : (summary.warning > 0 ? 'var(--warn)' : 'var(--accent-text)')};">
                        ${summary.critical > 0 ? 'Atención crítica' : (summary.warning > 0 ? 'Revisión sugerida' : 'Todo en orden')}
                    </div>
                    <div class="muted small">${isPlatform ? 'Nivel Super Administrador' : (isTenantAdmin ? 'Vista completa Administrador' : 'Vista operativa Vendedor')}</div>
                </div>
            </div>

            <div class="card">
                <div class="row-between wrap" style="gap:10px;margin-bottom:12px;">
                    <div class="row wrap" style="gap:6px;">
                        <button type="button" class="btn ${severityTab === 'ALL' ? 'btn-primary' : 'btn-secondary'} btn-sm" data-sev-tab="ALL">Todas (${summary.total})</button>
                        <button type="button" class="btn ${severityTab === 'CRITICAL' ? 'btn-danger' : 'btn-secondary'} btn-sm" data-sev-tab="CRITICAL">Críticas (${summary.critical})</button>
                        <button type="button" class="btn ${severityTab === 'WARNING' ? 'btn-primary' : 'btn-secondary'} btn-sm" data-sev-tab="WARNING">Advertencias (${summary.warning})</button>
                    </div>
                    <div style="min-width:220px;flex:1;max-width:340px;">
                        <input type="search" id="zc-search-input" class="input" value="${escapeHtml(searchQuery)}" placeholder="Filtrar por producto, cliente, factura...">
                    </div>
                </div>

                <div class="row wrap" style="gap:6px;margin-bottom:14px;">
                    <button type="button" class="badge zc-cat-chip ${categoryFilter === 'ALL' ? 'is-active' : ''}" data-cat-chip="ALL">Todas las categorías (${summary.total})</button>
                    ${catEntries.map(([catKey, count]) => `
                        <button type="button" class="badge zc-cat-chip ${categoryFilter === catKey ? 'is-active' : ''}" data-cat-chip="${catKey}">
                            ${escapeHtml(CATEGORY_LABELS[catKey] || catKey)} (${count})
                        </button>
                    `).join('')}
                </div>

                ${filtered.length === 0 ? `
                    <div class="empty-state-box">
                        <div class="empty-tag-icon" aria-hidden="true">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                        </div>
                        <h3>${summary.total === 0 ? 'Todo está en orden' : 'Sin alertas con los filtros actuales'}</h3>
                        <p class="muted small">${summary.total === 0
                            ? 'No hay alertas críticas ni advertencias pendientes en este momento.'
                            : 'Prueba cambiar de pestaña o limpiar el buscador para ver las alertas activas.'}</p>
                        ${summary.total > 0 ? '<button type="button" id="zc-clear-filters" class="btn btn-secondary btn-sm">Ver todas las alertas</button>' : ''}
                    </div>
                ` : `
                    <div class="stack" style="gap:8px;">
                        ${filtered.map((item) => `
                            <div class="alert-center-row ${item.severity === 'CRITICAL' ? 'is-critical' : 'is-warning'}">
                                <div class="alert-center-main">
                                    <div class="row wrap" style="gap:6px;margin-bottom:4px;">
                                        <span class="badge ${item.severity === 'CRITICAL' ? 'badge-danger' : 'badge-warn'}">${item.severity === 'CRITICAL' ? 'Crítica' : 'Advertencia'}</span>
                                        <span class="badge">${escapeHtml(CATEGORY_LABELS[item.category] || item.category)}</span>
                                        <span class="badge">${escapeHtml(item.badge_label)}</span>
                                        <span class="muted small">${escapeHtml(formatDateTime(item.occurred_at))}</span>
                                    </div>
                                    <div class="alert-center-title">${escapeHtml(item.title)}</div>
                                    <div class="muted small">${escapeHtml(item.subtitle)}</div>
                                </div>
                                <div class="alert-center-actions row wrap" style="gap:6px;">
                                    ${renderActionsFor(item)}
                                </div>
                            </div>
                        `).join('')}
                    </div>
                `}
            </div>
        `;

        container.querySelector('#zc-refresh-btn')?.addEventListener('click', () => load());
        container.querySelector('#zc-restock-xlsx')?.addEventListener('click', async () => {
            try {
                await api.downloadFile('/api/v1/alerts/restock-list?format=xlsx', 'lista_reposicion_inventario.xlsx');
                toastSuccess('Lista de reposición (.xlsx) generada.');
            } catch (err) {
                toastError(err.message);
            }
        });
        container.querySelector('#zc-restock-csv')?.addEventListener('click', async () => {
            try {
                await api.downloadFile('/api/v1/alerts/restock-list?format=csv', 'lista_reposicion_inventario.csv');
                toastSuccess('Lista de reposición (.csv) generada.');
            } catch (err) {
                toastError(err.message);
            }
        });

        container.querySelectorAll('[data-sev-tab]').forEach((btn) => {
            btn.addEventListener('click', () => {
                severityTab = btn.dataset.sevTab;
                draw();
            });
        });

        container.querySelectorAll('[data-cat-chip]').forEach((btn) => {
            btn.addEventListener('click', () => {
                categoryFilter = btn.dataset.catChip;
                draw();
            });
        });

        const searchInp = container.querySelector('#zc-search-input');
        searchInp?.addEventListener('input', () => {
            searchQuery = searchInp.value;
            draw();
            const restored = container.querySelector('#zc-search-input');
            if (restored) {
                restored.focus();
                restored.setSelectionRange(searchQuery.length, searchQuery.length);
            }
        });

        container.querySelector('#zc-clear-filters')?.addEventListener('click', () => {
            severityTab = 'ALL';
            categoryFilter = 'ALL';
            searchQuery = '';
            draw();
        });

        const itemMap = new Map(items.map((it) => [it.id, it]));
        container.querySelectorAll('[data-alert-act]').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const act = btn.dataset.alertAct;
                const item = itemMap.get(btn.dataset.alertId);
                if (!item) return;

                if (act === 'adjust') openAdjustStockModal(item);
                else if (act === 'pay') openCreditPaymentModal(item);
                else if (act === 'wa') await openWhatsAppReminder(item);
                else if (act === 'go-contacts') navigate('/contactos');
                else if (act === 'edit-product') openEditProductModal(item);
                else if (act === 'view-sale') await openSaleDetailModal(item);
                else if (act === 'view-kardex') await openKardexModal(item);
                else if (act === 'verify-mp') await verifyMasterProduct(item);
                else if (act === 'reject-mp') await rejectMasterProduct(item);
                else if (act === 'edit-mp') openEditMasterEanModal(item);
                else if (act === 'renew-lic') openRenewLicenseModal(item);
                else if (act === 'activate-tenant') await reactivateTenant(item);
                else if (act === 'sync-bcv') await syncBcvNow();
                else if (act === 'manual-bcv') openManualBcvModal(item);
                else toastInfo('Acción no configurada.');
            });
        });
    }

    await load();
}
