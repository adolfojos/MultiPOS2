import { escapeHtml, formatUnitLabel, formatUsdCents, formatVesCents, store } from '../store.js';
import { confirmAction, toastError, toastSuccess } from '../ui/alerts.js';
import { closeModal, openFormModal, openViewModal } from '../ui/modal.js';

function formatMovementDate(iso) {
    if (!iso) return '—';
    return iso.slice(0, 16).replace('T', ' ');
}

function movementBadgeHtml(type, label) {
    const text = label || type;
    if (type === 'PURCHASE' || type === 'VOID_RESTOCK' || type === 'INITIAL') {
        return `<span class="badge badge-ok">${escapeHtml(text)}</span>`;
    }
    if (type === 'SALE' || type === 'MANUAL_OUT') {
        return `<span class="badge badge-danger">${escapeHtml(text)}</span>`;
    }
    return `<span class="badge badge-warn">${escapeHtml(text)}</span>`;
}

function deltaHtml(delta) {
    const sign = delta > 0 ? '+' : '';
    const cls = delta > 0 ? 'delta-pos' : 'delta-neg';
    return `<strong class="currency-num ${cls}">${sign}${delta}</strong>`;
}

export async function renderInventory(container, api, onlyLowStock = false) {
    const isAdmin = store.user?.role === 'TENANT_ADMIN';

    let filters = {
        stock_status: onlyLowStock ? 'low_stock' : 'all',
        q: '',
    };

    let items = [];
    let summary = {
        total_count: 0,
        optimal_count: 0,
        low_stock_count: 0,
        out_of_stock_count: 0,
        attention_count: 0,
    };

    async function load() {
        container.innerHTML = '<div class="muted">Cargando inventario y trazabilidad de movimientos...</div>';
        const params = new URLSearchParams();
        if (filters.stock_status && filters.stock_status !== 'all') {
            params.set('stock_status', filters.stock_status);
        }
        if (filters.q) {
            params.set('q', filters.q);
        }
        const suffix = params.toString() ? `?${params.toString()}` : '';
        const res = await api.request('GET', `/api/v1/inventory${suffix}`);
        items = res.data || [];
        summary = res.meta?.summary || summary;
        render();
    }

    function openAdjustStockModal(product, presetMode = 'ADJUSTMENT') {
        const unit = formatUnitLabel(product.unit_of_measure, product.unit_label);
        const suggestedRestock = Math.max(1, (product.min_stock_quantity - product.stock_quantity) + Math.max(5, product.min_stock_quantity));
        const defaultQty = presetMode === 'PURCHASE'
            ? suggestedRestock
            : (presetMode === 'MANUAL_OUT' ? 1 : product.stock_quantity);
        const defaultNotes = presetMode === 'PURCHASE'
            ? 'Reposición de inventario'
            : (presetMode === 'MANUAL_OUT' ? 'Merma o salida manual' : 'Conteo físico de inventario');

        openFormModal({
            title: presetMode === 'PURCHASE' ? `Reponer stock — ${product.name}` : `Ajustar stock — ${product.name}`,
            subtitle: `SKU ${product.local_sku} · Existencia actual: ${product.stock_quantity} ${unit} (mín. ${product.min_stock_quantity})`,
            size: 'md',
            submitText: presetMode === 'PURCHASE' ? 'Registrar entrada' : 'Aplicar movimiento',
            bodyHtml: `
                <div class="form-grid">
                    <div class="field span-2">
                        <label for="adj-type">Tipo de movimiento</label>
                        <select id="adj-type" class="input">
                            <option value="PURCHASE" ${presetMode === 'PURCHASE' ? 'selected' : ''}>Entrada / Reposición (+ suma al stock actual)</option>
                            <option value="MANUAL_OUT" ${presetMode === 'MANUAL_OUT' ? 'selected' : ''}>Salida / Merma (- resta del stock actual)</option>
                            <option value="ADJUSTMENT" ${presetMode === 'ADJUSTMENT' ? 'selected' : ''}>Ajuste de conteo físico (= define el stock exacto)</option>
                        </select>
                    </div>
                    <div class="field">
                        <label for="adj-qty" id="adj-qty-label">${presetMode === 'PURCHASE' ? 'Unidades a ingresar' : (presetMode === 'MANUAL_OUT' ? 'Unidades a descontar' : 'Stock físico contado')}</label>
                        <input type="number" id="adj-qty" class="input" required min="0" value="${defaultQty}">
                    </div>
                    <div class="field">
                        <label for="adj-min">Stock mínimo de alerta</label>
                        <input type="number" id="adj-min" class="input" required min="0" value="${product.min_stock_quantity}">
                    </div>
                    <div class="field span-2">
                        <label for="adj-notes">Motivo / observación de auditoría (obligatorio)</label>
                        <input type="text" id="adj-notes" class="input" required maxlength="255" value="${escapeHtml(defaultNotes)}" placeholder="Ej. Factura de compra #123, reposición o conteo físico">
                    </div>
                </div>
                <div id="adj-preview" class="credit-preview-box mt"></div>
            `,
            onMount: (backdrop) => {
                const typeSel = backdrop.querySelector('#adj-type');
                const qtyLabel = backdrop.querySelector('#adj-qty-label');
                const qtyInput = backdrop.querySelector('#adj-qty');
                const minInput = backdrop.querySelector('#adj-min');
                const notesInput = backdrop.querySelector('#adj-notes');
                const preview = backdrop.querySelector('#adj-preview');

                const computeResult = () => {
                    const type = typeSel.value;
                    const val = parseInt(qtyInput.value, 10);
                    if (!Number.isFinite(val)) return { valid: false, message: 'Ingresa una cantidad numérica entera.' };

                    let newStock = product.stock_quantity;
                    if (type === 'PURCHASE') {
                        if (val <= 0) return { valid: false, message: 'Una entrada / reposición debe ser mayor a 0.' };
                        newStock = product.stock_quantity + val;
                    } else if (type === 'MANUAL_OUT') {
                        if (val <= 0) return { valid: false, message: 'Una salida / merma debe ser mayor a 0.' };
                        newStock = product.stock_quantity - val;
                    } else {
                        if (val < 0) return { valid: false, message: 'El stock físico no puede ser negativo.' };
                        newStock = val;
                    }

                    if (newStock < 0) {
                        return {
                            valid: false,
                            newStock,
                            delta: newStock - product.stock_quantity,
                            message: `Stock insuficiente: no puedes descontar ${val} cuando solo hay ${product.stock_quantity} ${unit}.`,
                        };
                    }

                    return {
                        valid: true,
                        newStock,
                        delta: newStock - product.stock_quantity,
                    };
                };

                const updatePreview = () => {
                    const res = computeResult();
                    if (!res.valid) {
                        preview.innerHTML = `<div class="small text-danger"><strong>⚠ ${escapeHtml(res.message)}</strong></div>`;
                        return;
                    }
                    const minVal = Math.max(0, parseInt(minInput.value, 10) || 0);
                    const nextState = res.newStock <= 0
                        ? '<span class="badge badge-danger">Agotado</span>'
                        : (res.newStock <= minVal ? '<span class="badge badge-warn">Stock bajo</span>' : '<span class="badge badge-ok">Óptimo</span>');

                    preview.innerHTML = `
                        <div class="row-between small">
                            <span class="muted">Vista previa del movimiento:</span>
                            <span>
                                <strong class="currency-num">${product.stock_quantity}</strong>
                                <span class="muted"> → </span>
                                ${res.delta === 0 ? '<span class="muted">sin cambio</span>' : deltaHtml(res.delta)}
                                <span class="muted"> → </span>
                                <strong class="currency-num">${res.newStock} ${escapeHtml(unit)}</strong>
                            </span>
                        </div>
                        <div class="row-between small" style="margin-top:6px;">
                            <span class="muted">Estado resultante (mín. ${minVal}):</span>
                            ${nextState}
                        </div>
                        <div class="muted small" style="margin-top:6px;">Auditoría: se registrará con tu usuario (${escapeHtml(store.user?.full_name || 'Admin')}) y fecha/hora exacta.</div>
                    `;
                };

                typeSel.addEventListener('change', () => {
                    const t = typeSel.value;
                    if (t === 'PURCHASE') {
                        qtyLabel.textContent = 'Unidades a ingresar';
                        qtyInput.min = '1';
                        qtyInput.value = String(suggestedRestock);
                        notesInput.value = 'Reposición de inventario';
                    } else if (t === 'MANUAL_OUT') {
                        qtyLabel.textContent = 'Unidades a descontar';
                        qtyInput.min = '1';
                        qtyInput.value = '1';
                        notesInput.value = 'Merma o salida manual';
                    } else {
                        qtyLabel.textContent = 'Stock físico contado';
                        qtyInput.min = '0';
                        qtyInput.value = String(product.stock_quantity);
                        notesInput.value = 'Conteo físico de inventario';
                    }
                    updatePreview();
                });

                qtyInput.addEventListener('input', updatePreview);
                minInput.addEventListener('input', updatePreview);
                updatePreview();
            },
            onSubmit: async (form) => {
                const movementType = form.querySelector('#adj-type').value;
                const rawQty = parseInt(form.querySelector('#adj-qty').value, 10);
                const minStock = parseInt(form.querySelector('#adj-min').value, 10);
                const notes = form.querySelector('#adj-notes').value.trim();

                if (!notes) {
                    throw new Error('Debes indicar un motivo u observación para auditar el movimiento.');
                }

                let targetStock = product.stock_quantity;
                if (movementType === 'PURCHASE') {
                    if (!Number.isFinite(rawQty) || rawQty <= 0) {
                        throw new Error('La cantidad de entrada debe ser mayor a cero.');
                    }
                    targetStock = product.stock_quantity + rawQty;
                } else if (movementType === 'MANUAL_OUT') {
                    if (!Number.isFinite(rawQty) || rawQty <= 0) {
                        throw new Error('La cantidad de salida debe ser mayor a cero.');
                    }
                    targetStock = product.stock_quantity - rawQty;
                } else {
                    if (!Number.isFinite(rawQty) || rawQty < 0) {
                        throw new Error('El stock contado no puede ser negativo.');
                    }
                    targetStock = rawQty;
                }

                if (targetStock < 0) {
                    throw new Error(`El stock resultante no puede ser negativo (actual: ${product.stock_quantity}).`);
                }

                const delta = targetStock - product.stock_quantity;
                if (delta === 0 && minStock === product.min_stock_quantity) {
                    throw new Error('No hay cambios en el stock actual ni en el stock mínimo.');
                }

                const typeLabels = {
                    PURCHASE: 'Entrada / Reposición',
                    MANUAL_OUT: 'Salida / Merma',
                    ADJUSTMENT: 'Ajuste de conteo físico',
                };

                const confirmed = await confirmAction({
                    title: '¿Confirmar movimiento de inventario?',
                    text: `${product.name}: ${typeLabels[movementType]} (${product.stock_quantity} → ${targetStock} ${unit}, variación ${delta > 0 ? `+${delta}` : delta}). Motivo: "${notes}".`,
                    confirmText: 'Sí, registrar ajuste',
                    variant: movementType === 'MANUAL_OUT' ? 'warning' : 'primary',
                });

                if (!confirmed) {
                    return false;
                }

                await api.request('PUT', `/api/v1/inventory/${product.id}`, {
                    stock_quantity: targetStock,
                    min_stock_quantity: minStock,
                    movement_type: delta !== 0 ? movementType : null,
                    notes,
                });

                toastSuccess(`Movimiento auditado registrado para "${product.name}".`);
                await load();
                return true;
            },
        });
    }

    function openKardexModal(product) {
        const unit = formatUnitLabel(product.unit_of_measure, product.unit_label);
        let kFilters = { type: '', from: '', to: '' };
        let kRoot = null;

        async function fetchAndRenderKardex() {
            if (!kRoot) return;
            kRoot.innerHTML = '<div class="muted" style="padding:18px 0;">Cargando historial de movimientos...</div>';

            const params = new URLSearchParams();
            if (kFilters.type) params.set('type', kFilters.type);
            if (kFilters.from) params.set('from', kFilters.from);
            if (kFilters.to) params.set('to', kFilters.to);
            const suffix = params.toString() ? `?${params.toString()}` : '';

            try {
                const res = await api.request('GET', `/api/v1/inventory/${product.id}/movements${suffix}`);
                const data = res.data;
                const prod = data.product || product;
                const movements = data.movements || [];
                const hasKFilter = Boolean(kFilters.type || kFilters.from || kFilters.to);

                kRoot.innerHTML = `
                    <div class="grid-3" style="margin-bottom:14px;">
                        <div class="kpi-card">
                            <div class="kpi-label">Stock actual</div>
                            <div class="kpi-value currency-num" style="font-size:1.15rem;">${prod.stock_quantity} ${escapeHtml(unit)}</div>
                            <div class="muted small">Stock mínimo: ${prod.min_stock_quantity}</div>
                        </div>
                        <div class="kpi-card">
                            <div class="kpi-label">Precio vigente</div>
                            <div class="kpi-value currency-num" style="font-size:1.15rem;">${formatUsdCents(prod.sale_price.usd_cents)}</div>
                            <div class="muted small currency-num">${formatVesCents(prod.sale_price.ves_cents)}</div>
                        </div>
                        <div class="kpi-card">
                            <div class="kpi-label">Movimientos mostrados</div>
                            <div class="kpi-value" style="font-size:1.15rem;">${movements.length}</div>
                            <div class="muted small">${prod.storage_location || (prod.is_custom_product ? 'Producto local' : 'Catálogo maestro')}</div>
                        </div>
                    </div>

                    <form id="kardex-filter-form" class="kardex-filter-grid" style="margin-bottom:12px;">
                        <div class="field">
                            <label for="kf-type">Tipo de movimiento</label>
                            <select id="kf-type" class="input">
                                <option value="">Todos los tipos</option>
                                <option value="SALE" ${kFilters.type === 'SALE' ? 'selected' : ''}>Venta</option>
                                <option value="VOID_RESTOCK" ${kFilters.type === 'VOID_RESTOCK' ? 'selected' : ''}>Anulación</option>
                                <option value="PURCHASE" ${kFilters.type === 'PURCHASE' ? 'selected' : ''}>Entrada / Compra</option>
                                <option value="MANUAL_OUT" ${kFilters.type === 'MANUAL_OUT' ? 'selected' : ''}>Salida / Merma</option>
                                <option value="ADJUSTMENT" ${kFilters.type === 'ADJUSTMENT' ? 'selected' : ''}>Ajuste de conteo</option>
                                <option value="INITIAL" ${kFilters.type === 'INITIAL' ? 'selected' : ''}>Stock inicial</option>
                            </select>
                        </div>
                        <div class="field">
                            <label for="kf-from">Desde</label>
                            <input type="date" id="kf-from" class="input" value="${escapeHtml(kFilters.from)}">
                        </div>
                        <div class="field">
                            <label for="kf-to">Hasta</label>
                            <input type="date" id="kf-to" class="input" value="${escapeHtml(kFilters.to)}">
                        </div>
                        <div class="row" style="gap:6px;">
                            <button type="submit" class="btn btn-primary">Filtrar</button>
                            ${hasKFilter ? '<button type="button" id="kf-clear" class="btn btn-ghost">Limpiar</button>' : ''}
                        </div>
                    </form>

                    ${movements.length === 0
                        ? '<div class="empty-state-box"><p class="muted small">No se encontraron movimientos para los filtros seleccionados.</p></div>'
                        : `<div class="table-wrap" style="max-height:360px;overflow-y:auto;">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Fecha / Hora</th>
                                        <th>Tipo</th>
                                        <th>Anterior → Var. → Nuevo</th>
                                        <th>Referencia / Motivo</th>
                                        <th>Usuario</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    ${movements.map((m) => `
                                        <tr>
                                            <td class="muted small">${escapeHtml(formatMovementDate(m.created_at))}</td>
                                            <td>${movementBadgeHtml(m.movement_type, m.movement_label)}</td>
                                            <td class="currency-num">
                                                <span class="muted">${m.previous_stock}</span>
                                                <span class="muted"> → </span>
                                                ${deltaHtml(m.quantity_delta)}
                                                <span class="muted"> → </span>
                                                <strong>${m.resulting_stock}</strong>
                                            </td>
                                            <td>
                                                ${m.invoice_number && m.reference_id
                                                    ? `<button type="button" class="link-btn small" data-k-ticket="${escapeHtml(m.reference_id)}">${escapeHtml(m.invoice_number)}</button> `
                                                    : ''
                                                }
                                                <span class="small">${escapeHtml(m.notes)}</span>
                                            </td>
                                            <td class="muted small">${escapeHtml(m.performed_by_name)}</td>
                                        </tr>
                                    `).join('')}
                                </tbody>
                            </table>
                        </div>`
                    }
                `;

                kRoot.querySelector('#kardex-filter-form')?.addEventListener('submit', (e) => {
                    e.preventDefault();
                    kFilters.type = kRoot.querySelector('#kf-type').value;
                    kFilters.from = kRoot.querySelector('#kf-from').value;
                    kFilters.to = kRoot.querySelector('#kf-to').value;
                    fetchAndRenderKardex();
                });

                kRoot.querySelector('#kf-clear')?.addEventListener('click', () => {
                    kFilters = { type: '', from: '', to: '' };
                    fetchAndRenderKardex();
                });

                kRoot.querySelectorAll('[data-k-ticket]').forEach((btn) => {
                    btn.addEventListener('click', () => api.openTicket(btn.dataset.kTicket, 'html'));
                });
            } catch (err) {
                kRoot.innerHTML = `<div class="alert alert-danger">${escapeHtml(err.message)}</div>`;
                toastError(err.message);
            }
        }

        openViewModal({
            title: `Kardex — ${product.name}`,
            subtitle: `SKU ${product.local_sku} · Historial cronológico auditado de entradas, salidas, ventas y ajustes`,
            size: 'lg',
            bodyHtml: '<div id="kardex-modal-root"></div>',
            footerHtml: isAdmin
                ? '<button type="button" class="btn btn-primary" id="kardex-quick-adjust">+ Reponer / Ajustar</button>'
                : '',
            onMount: (backdrop) => {
                kRoot = backdrop.querySelector('#kardex-modal-root');
                backdrop.querySelector('#kardex-quick-adjust')?.addEventListener('click', () => {
                    closeModal();
                    openAdjustStockModal(product, product.low_stock || product.stock_quantity <= 0 ? 'PURCHASE' : 'ADJUSTMENT');
                });
                fetchAndRenderKardex();
            },
        });
    }

    function render() {
        const hasFilters = Boolean(filters.q || filters.stock_status !== 'all');
        const needsAttention = (summary.low_stock_count || 0) + (summary.out_of_stock_count || 0);

        container.innerHTML = `
            <div class="module-header">
                <div>
                    <h2>Inventario</h2>
                    <p class="module-subtitle">Existencias locales en tiempo real, trazabilidad del último movimiento, Kardex auditado y reposición rápida.</p>
                </div>
                <div class="row">
                    ${hasFilters ? '<button type="button" id="inv-clear-filters" class="btn btn-ghost">Limpiar filtros</button>' : ''}
                    <button type="button" id="inv-refresh-btn" class="btn btn-secondary">Actualizar</button>
                </div>
            </div>

            <!-- Tarjetas KPI resumen -->
            <div class="grid-4" style="margin-bottom:14px;">
                <div class="kpi-card">
                    <div class="kpi-label">Total productos</div>
                    <div class="kpi-value">${summary.total_count}</div>
                    <div class="muted small">En inventario local</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Stock óptimo</div>
                    <div class="kpi-value" style="color:var(--accent-text);">${summary.optimal_count}</div>
                    <div class="muted small">Por encima del mínimo</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Stock bajo</div>
                    <div class="kpi-value" style="color:var(--warn);">${summary.low_stock_count}</div>
                    <div class="muted small">Requieren reposición</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Agotados</div>
                    <div class="kpi-value" style="color:${summary.out_of_stock_count > 0 ? 'var(--danger)' : 'var(--text-primary)'};">${summary.out_of_stock_count}</div>
                    <div class="muted small">Existencia en cero</div>
                </div>
            </div>

            ${needsAttention > 0 && filters.stock_status === 'all' ? `
                <div class="alert" style="margin-bottom:14px;border-color:var(--warn-border);background:var(--warn-soft);">
                    <div class="row-between wrap" style="gap:8px;">
                        <span><strong>Aviso de reposición:</strong> tienes <strong>${summary.low_stock_count}</strong> producto(s) con stock bajo y <strong>${summary.out_of_stock_count}</strong> agotado(s).</span>
                        <button type="button" id="inv-jump-low" class="btn btn-secondary btn-sm">Ver productos a reponer</button>
                    </div>
                </div>
            ` : ''}

            <div class="card">
                <div class="row-between wrap" style="margin-bottom:12px;gap:10px;">
                    <div class="row wrap" style="gap:6px;">
                        ${[
                            ['all', `Todos (${summary.total_count})`],
                            ['low_stock', `Stock bajo / Reponer (${needsAttention})`],
                            ['optimal', `Óptimo (${summary.optimal_count})`],
                            ['out_of_stock', `Agotados (${summary.out_of_stock_count})`],
                        ].map(([st, label]) => `
                            <button type="button" class="btn ${filters.stock_status === st ? 'btn-primary' : 'btn-secondary'} btn-sm" data-inv-status="${st}">${label}</button>
                        `).join('')}
                    </div>
                    <form id="inv-search-form" class="row" style="gap:6px;min-width:250px;">
                        <input type="search" id="inv-search-input" class="input" placeholder="Buscar SKU, nombre o categoría..." value="${escapeHtml(filters.q)}">
                        <button type="submit" class="btn btn-secondary">Buscar</button>
                    </form>
                </div>

                ${items.length === 0
                    ? `
                        <div class="empty-state-box">
                            <h3>${hasFilters ? 'No hay productos que coincidan con el filtro' : 'Aún no hay productos en tu inventario local'}</h3>
                            <p class="muted small">${hasFilters
                                ? 'Prueba cambiando el filtro de estado o limpiando el texto de búsqueda.'
                                : 'Crea o adopta productos desde Catálogo para gestionar existencias y Kardex aquí.'
                            }</p>
                            ${hasFilters ? '<button type="button" id="inv-empty-clear" class="btn btn-secondary">Limpiar filtros</button>' : ''}
                        </div>
                    `
                    : `<div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>SKU / Producto</th>
                                    <th>Stock / Mín.</th>
                                    <th>Estado</th>
                                    <th>Último movimiento</th>
                                    <th>Precio USD / Bs.</th>
                                    <th>Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${items.map((p) => {
                                    const unit = formatUnitLabel(p.unit_of_measure, p.unit_label);
                                    const isOut = p.stock_quantity <= 0;
                                    const isLow = !isOut && p.low_stock;
                                    const stockBadge = isOut
                                        ? '<span class="badge badge-danger">Agotado</span>'
                                        : (isLow ? '<span class="badge badge-warn">Stock bajo</span>' : '<span class="badge badge-ok">Óptimo</span>');
                                    const lm = p.last_movement;
                                    return `
                                        <tr>
                                            <td>
                                                <div><strong>${escapeHtml(p.name)}</strong></div>
                                                <div class="muted small">
                                                    <code>${escapeHtml(p.local_sku)}</code>
                                                    · ${escapeHtml([p.category, unit, p.storage_location || (p.is_custom_product ? 'Producto local' : 'Catálogo maestro')].filter(Boolean).join(' · '))}
                                                </div>
                                            </td>
                                            <td>
                                                <strong class="currency-num">${p.stock_quantity}</strong> <span class="muted small">${escapeHtml(unit)}</span>
                                                <div class="muted small">Mín: ${p.min_stock_quantity}</div>
                                            </td>
                                            <td>${stockBadge}</td>
                                            <td>
                                                ${lm
                                                    ? `
                                                        <div class="row wrap" style="gap:6px;">
                                                            ${movementBadgeHtml(lm.movement_type, lm.movement_label)}
                                                            ${deltaHtml(lm.quantity_delta)}
                                                        </div>
                                                        <div class="muted small" style="margin-top:3px;">
                                                            ${escapeHtml(formatMovementDate(lm.created_at))}
                                                            ${lm.invoice_number ? ` · <strong>${escapeHtml(lm.invoice_number)}</strong>` : ''}
                                                            ${!lm.invoice_number && lm.notes ? ` · ${escapeHtml(lm.notes.slice(0, 42))}${lm.notes.length > 42 ? '…' : ''}` : ''}
                                                        </div>
                                                    `
                                                    : '<span class="muted small">Sin movimientos</span>'
                                                }
                                            </td>
                                            <td>
                                                <strong class="currency-num">${formatUsdCents(p.sale_price.usd_cents)}</strong>
                                                <div class="muted small currency-num">${formatVesCents(p.sale_price.ves_cents)}</div>
                                            </td>
                                            <td>
                                                <div class="row wrap">
                                                    <button type="button" class="btn btn-secondary btn-sm" data-kardex="${escapeHtml(p.id)}">Kardex</button>
                                                    ${isAdmin && (isOut || isLow)
                                                        ? `<button type="button" class="btn btn-primary btn-sm" data-restock="${escapeHtml(p.id)}">+ Reponer</button>`
                                                        : ''
                                                    }
                                                    ${isAdmin
                                                        ? `<button type="button" class="btn btn-ghost btn-sm" data-adjust="${escapeHtml(p.id)}">Ajustar</button>`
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
            </div>
        `;

        document.getElementById('inv-refresh-btn')?.addEventListener('click', load);

        const clearFilters = () => {
            filters = { stock_status: 'all', q: '' };
            load();
        };
        document.getElementById('inv-clear-filters')?.addEventListener('click', clearFilters);
        document.getElementById('inv-empty-clear')?.addEventListener('click', clearFilters);

        document.getElementById('inv-jump-low')?.addEventListener('click', () => {
            filters.stock_status = 'low_stock';
            load();
        });

        document.getElementById('inv-search-form')?.addEventListener('submit', (e) => {
            e.preventDefault();
            filters.q = document.getElementById('inv-search-input').value.trim();
            load();
        });

        container.querySelectorAll('[data-inv-status]').forEach((btn) => {
            btn.addEventListener('click', () => {
                filters.stock_status = btn.dataset.invStatus;
                load();
            });
        });

        container.querySelectorAll('[data-kardex]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const product = items.find((item) => item.id === btn.dataset.kardex);
                if (product) openKardexModal(product);
            });
        });

        container.querySelectorAll('[data-restock]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const product = items.find((item) => item.id === btn.dataset.restock);
                if (product) openAdjustStockModal(product, 'PURCHASE');
            });
        });

        container.querySelectorAll('[data-adjust]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const product = items.find((item) => item.id === btn.dataset.adjust);
                if (product) openAdjustStockModal(product, 'ADJUSTMENT');
            });
        });
    }

    await load();
}
