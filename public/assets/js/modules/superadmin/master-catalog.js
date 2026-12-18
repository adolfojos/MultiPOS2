import { escapeHtml, formatUnitLabel, UNIT_OPTIONS } from '../../store.js';
import { confirmAction, confirmWithInput, toastError, toastSuccess } from '../../ui/alerts.js';
import { openImportExcelModal } from '../../ui/import-excel-modal.js';
import { openFormModal } from '../../ui/modal.js';

function isClientGenericBarcode(raw) {
    const clean = String(raw || '').replace(/\s+/g, '');
    if (!clean) return false;
    if (/^(\d)\1+$/.test(clean)) return true;
    return false;
}

export async function renderSuperAdminMasterCatalog(container, api) {
    let filters = {
        q: '',
        status: '',
        page: 1,
        per_page: 20,
    };

    let products = [];
    let meta = {
        page: 1,
        per_page: 20,
        total: 0,
        total_pages: 1,
        counts: {
            all: 0,
            verified: 0,
            pending: 0,
            rejected: 0,
        },
    };

    async function load() {
        container.innerHTML = '<div class="muted">Cargando Catálogo Maestro Global...</div>';
        const params = new URLSearchParams({
            page: String(filters.page),
            per_page: String(filters.per_page),
        });
        if (filters.q) params.set('q', filters.q);
        if (filters.status) params.set('status', filters.status);

        const res = await api.request('GET', `/api/v1/master-catalog?${params.toString()}`);
        products = res.data || [];
        meta = res.meta || meta;
        render();
    }

    function verBadge(status) {
        if (status === 'VERIFIED') return '<span class="badge badge-ok">Verificado</span>';
        if (status === 'PENDING') return '<span class="badge badge-warn">Pendiente</span>';
        return '<span class="badge badge-danger">Rechazado</span>';
    }

    function barcodeBadge(p) {
        if (p.barcode_is_generic || p.barcode_status === 'GENERIC_INTERNAL') {
            return '<span class="badge badge-warn" title="Código interno o sin EAN comercial estándar">Sin EAN / Interno</span>';
        }
        return '<span class="badge badge-ok" title="Código EAN/UPC GS1 verificado">EAN válido</span>';
    }

    function openCreateMasterModal() {
        openFormModal({
            title: 'Nuevo producto en Catálogo Maestro Global',
            subtitle: 'Se publica verificado y disponible para adopción en 1 clic por todos los comercios.',
            size: 'md',
            submitText: 'Publicar producto',
            bodyHtml: `
                <div class="form-grid">
                    <div class="field span-2">
                        <label class="row" style="gap:8px;cursor:pointer;">
                            <input type="checkbox" id="mp-no-ean">
                            <span>Producto <strong>Sin EAN / Interno</strong> (generar código interno automático)</span>
                        </label>
                    </div>
                    <div class="field" id="mp-barcode-field">
                        <label for="mp-barcode">Código de barras EAN/UPC</label>
                        <input type="text" id="mp-barcode" class="input" required placeholder="Ej. 7591016001011">
                        <span class="muted small">8, 12, 13 o 14 dígitos GS1 (sin secuencias genéricas como 0000000000000).</span>
                    </div>
                    <div class="field">
                        <label for="mp-unit">Unidad de medida</label>
                        <select id="mp-unit" class="input">
                            ${UNIT_OPTIONS.map((u) => `<option value="${u.value}">${escapeHtml(u.label)}</option>`).join('')}
                        </select>
                    </div>
                    <div class="field span-2"><label for="mp-name">Nombre global</label><input type="text" id="mp-name" class="input" required placeholder="Ej. Arroz Blanco 1Kg"></div>
                    <div class="field span-2"><label for="mp-desc">Descripción corta (opcional, máx. 180)</label><input type="text" id="mp-desc" class="input" maxlength="180" placeholder="Ej. Arroz blanco tipo I de grano largo en paquete sellado de 1 kg"></div>
                    <div class="field"><label for="mp-brand">Marca</label><input type="text" id="mp-brand" class="input" required placeholder="Ej. Mary"></div>
                    <div class="field"><label for="mp-cat">Categoría base</label><input type="text" id="mp-cat" class="input" required placeholder="Ej. Víveres"></div>
                    <div class="field span-2"><label for="mp-img">URL de imagen (opcional)</label><input type="url" id="mp-img" class="input" placeholder="https://..."></div>
                </div>
            `,
            onMount: (backdrop) => {
                const noEan = backdrop.querySelector('#mp-no-ean');
                const barcodeInput = backdrop.querySelector('#mp-barcode');
                const syncEan = () => {
                    const isInt = noEan.checked;
                    barcodeInput.disabled = isInt;
                    barcodeInput.required = !isInt;
                    barcodeInput.placeholder = isInt ? 'Se generará código INT-... automático' : 'Ej. 7591016001011';
                    if (isInt) barcodeInput.value = '';
                };
                noEan.addEventListener('change', syncEan);
                syncEan();
            },
            onSubmit: async (form) => {
                const isInternal = form.querySelector('#mp-no-ean').checked;
                const barcodeVal = form.querySelector('#mp-barcode').value.trim();
                if (!isInternal && isClientGenericBarcode(barcodeVal)) {
                    throw new Error('No se permiten códigos EAN genéricos (como 0000000000000). Ingresa un EAN real o marca "Sin EAN / Interno".');
                }
                await api.request('POST', '/api/v1/master-catalog', {
                    internal_without_ean: isInternal,
                    barcode: isInternal ? null : barcodeVal,
                    name: form.querySelector('#mp-name').value.trim(),
                    brand: form.querySelector('#mp-brand').value.trim(),
                    unit_of_measure: form.querySelector('#mp-unit').value,
                    base_category: form.querySelector('#mp-cat').value.trim(),
                    short_description: form.querySelector('#mp-desc').value.trim() || null,
                    image_url: form.querySelector('#mp-img').value.trim() || null,
                });
                toastSuccess('Producto agregado al Catálogo Maestro Global.');
                filters.page = 1;
                await load();
            },
        });
    }

    function openEditMasterModal(p) {
        const startsInternal = Boolean(p.barcode_is_generic);
        openFormModal({
            title: 'Editar / Curar producto maestro',
            subtitle: `Código actual: ${p.barcode} (${p.barcode_status_label || (startsInternal ? 'Sin EAN / Interno' : 'EAN válido')})`,
            size: 'md',
            submitText: 'Guardar cambios',
            bodyHtml: `
                <div class="form-grid">
                    <div class="field span-2">
                        <label class="row" style="gap:8px;cursor:pointer;">
                            <input type="checkbox" id="emp-no-ean" ${startsInternal ? 'checked' : ''}>
                            <span>Marcar como <strong>Sin EAN / Interno</strong> (asignar código interno INT-...)</span>
                        </label>
                    </div>
                    <div class="field span-2">
                        <label for="emp-barcode">Código de barras EAN/UPC (editable durante curación)</label>
                        <input type="text" id="emp-barcode" class="input" value="${escapeHtml(startsInternal ? '' : p.barcode)}" placeholder="Ej. 7591016001011">
                        <span class="muted small">Permite corregir códigos genéricos o asignar un EAN-8/12/13/14 válido.</span>
                    </div>
                    <div class="field span-2"><label for="emp-name">Nombre global</label><input type="text" id="emp-name" class="input" required value="${escapeHtml(p.name)}"></div>
                    <div class="field span-2"><label for="emp-desc">Descripción corta (opcional, máx. 180)</label><input type="text" id="emp-desc" class="input" maxlength="180" value="${escapeHtml(p.short_description || '')}" placeholder="Presentación o detalle clave"></div>
                    <div class="field"><label for="emp-brand">Marca</label><input type="text" id="emp-brand" class="input" required value="${escapeHtml(p.brand)}"></div>
                    <div class="field">
                        <label for="emp-unit">Unidad de medida</label>
                        <select id="emp-unit" class="input">
                            ${UNIT_OPTIONS.map((u) => `<option value="${u.value}" ${p.unit_of_measure === u.value ? 'selected' : ''}>${escapeHtml(u.label)}</option>`).join('')}
                        </select>
                    </div>
                    <div class="field"><label for="emp-cat">Categoría base</label><input type="text" id="emp-cat" class="input" required value="${escapeHtml(p.base_category)}"></div>
                    <div class="field"><label for="emp-img">URL de imagen (opcional)</label><input type="url" id="emp-img" class="input" value="${escapeHtml(p.image_url || '')}"></div>
                </div>
            `,
            onMount: (backdrop) => {
                const noEan = backdrop.querySelector('#emp-no-ean');
                const barcodeInput = backdrop.querySelector('#emp-barcode');
                const syncEan = () => {
                    const isInt = noEan.checked;
                    barcodeInput.disabled = isInt;
                    barcodeInput.required = !isInt;
                    if (isInt) barcodeInput.placeholder = `Código interno (${p.barcode})`;
                    else barcodeInput.placeholder = 'Ingresa EAN-8/12/13/14 válido';
                };
                noEan.addEventListener('change', syncEan);
                syncEan();
            },
            onSubmit: async (form) => {
                const isInternal = form.querySelector('#emp-no-ean').checked;
                const barcodeVal = form.querySelector('#emp-barcode').value.trim();
                if (!isInternal && isClientGenericBarcode(barcodeVal)) {
                    throw new Error('No se permiten códigos EAN genéricos (como 0000000000000). Ingresa un EAN válido o marca "Sin EAN / Interno".');
                }
                const payload = {
                    name: form.querySelector('#emp-name').value.trim(),
                    brand: form.querySelector('#emp-brand').value.trim(),
                    unit_of_measure: form.querySelector('#emp-unit').value,
                    base_category: form.querySelector('#emp-cat').value.trim(),
                    short_description: form.querySelector('#emp-desc').value.trim() || null,
                    image_url: form.querySelector('#emp-img').value.trim() || null,
                };
                if (isInternal) {
                    payload.internal_without_ean = true;
                } else if (barcodeVal) {
                    payload.barcode = barcodeVal;
                }
                await api.request('PUT', `/api/v1/master-catalog/${p.id}`, payload);
                toastSuccess('Metadatos globales actualizados.');
                await load();
            },
        });
    }

    async function handleCurate(product, decision) {
        if (decision === 'REJECTED') {
            const reason = await confirmWithInput({
                title: `¿Rechazar "${product.name}"?`,
                text: 'Indica un motivo breve para dejar trazabilidad en la cola de curación.',
                inputLabel: 'Motivo de rechazo (obligatorio)',
                placeholder: 'Ej. Producto duplicado, marca incompleta o EAN inválido',
                confirmText: 'Sí, rechazar',
                variant: 'danger',
                required: true,
            });
            if (reason === null) return;

            try {
                await api.request('PATCH', `/api/v1/master-catalog/${product.id}/curate`, {
                    verification_status: 'REJECTED',
                    rejection_reason: reason,
                });
                toastSuccess(`"${product.name}" marcado como rechazado.`);
                await load();
            } catch (err) {
                toastError(err.message);
            }
            return;
        }

        if (decision === 'VERIFIED') {
            const warningText = product.barcode_is_generic
                ? 'Nota: este producto está marcado como "Sin EAN / Interno". ¿Deseas aprobarlo y publicarlo como Verificado?'
                : 'El producto quedará verificado y visible como registro confiable para todos los comercios.';
            const ok = await confirmAction({
                title: product.verification_status === 'REJECTED'
                    ? `¿Re-verificar "${product.name}"?`
                    : `¿Verificar "${product.name}"?`,
                text: warningText,
                confirmText: 'Sí, verificar',
                variant: 'primary',
            });
            if (!ok) return;

            try {
                await api.request('PATCH', `/api/v1/master-catalog/${product.id}/curate`, {
                    verification_status: 'VERIFIED',
                });
                toastSuccess(`"${product.name}" verificado correctamente.`);
                await load();
            } catch (err) {
                toastError(err.message);
            }
        }
    }

    function render() {
        const counts = meta.counts || { all: 0, verified: 0, pending: 0, rejected: 0 };
        const hasFilters = Boolean(filters.q || filters.status);
        const startIdx = meta.total === 0 ? 0 : (meta.page - 1) * meta.per_page + 1;
        const endIdx = Math.min(meta.total, meta.page * meta.per_page);

        container.innerHTML = `
            <div class="module-header">
                <div>
                    <h2>Catálogo Maestro Global</h2>
                    <p class="module-subtitle">Curación compartida de productos, validación EAN y trazabilidad de propuestas. Costos y stock son privados por comercio.</p>
                </div>
                <div class="row">
                    ${hasFilters ? '<button type="button" id="sa-master-clear" class="btn btn-ghost">Limpiar filtros</button>' : ''}
                    <button type="button" id="sa-master-refresh" class="btn btn-secondary">Actualizar</button>
                    <button type="button" id="sa-open-import-master" class="btn btn-secondary">Importar Excel</button>
                    <button type="button" id="sa-open-new-master" class="btn btn-primary">+ Nuevo producto maestro</button>
                </div>
            </div>

            ${counts.pending > 0 && filters.status !== 'PENDING' ? `
                <div class="alert" style="margin-bottom:14px;border-color:var(--warn-border);background:var(--warn-soft);">
                    <div class="row-between wrap" style="gap:8px;">
                        <span><strong>Cola de curación pendiente:</strong> hay <strong>${counts.pending}</strong> producto(s) propuesto(s) esperando verificación.</span>
                        <button type="button" id="sa-jump-pending" class="btn btn-secondary btn-sm">Revisar pendientes (${counts.pending})</button>
                    </div>
                </div>
            ` : ''}

            <div class="card">
                <div class="row-between wrap" style="margin-bottom:12px;gap:10px;">
                    <form id="sa-master-search-form" class="row" style="flex:1;min-width:280px;max-width:520px;gap:6px;">
                        <input type="search" id="sa-master-search" class="input" placeholder="Buscar por nombre, marca, EAN, categoría o descripción..." value="${escapeHtml(filters.q)}">
                        <button type="submit" class="btn btn-secondary">Buscar</button>
                    </form>
                    <div class="row" style="gap:8px;">
                        <label for="sa-master-perpage" class="muted small">Por página:</label>
                        <select id="sa-master-perpage" class="input" style="width:auto;height:34px;padding:0 10px;">
                            ${[10, 20, 50].map((n) => `<option value="${n}" ${filters.per_page === n ? 'selected' : ''}>${n}</option>`).join('')}
                        </select>
                    </div>
                </div>

                <!-- Pestañas de estado con contadores en vivo -->
                <div class="row wrap" style="gap:6px;margin-bottom:14px;">
                    ${[
                        ['', `Todos (${counts.all})`],
                        ['VERIFIED', `Verificados (${counts.verified})`],
                        ['PENDING', `Pendientes (${counts.pending})`],
                        ['REJECTED', `Rechazados (${counts.rejected})`],
                    ].map(([st, label]) => `
                        <button type="button" class="btn ${filters.status === st ? 'btn-primary' : 'btn-secondary'} btn-sm" data-m-st="${st}">
                            ${label}
                        </button>
                    `).join('')}
                </div>

                ${products.length === 0
                    ? `
                        <div class="empty-state-box">
                            <h3>${hasFilters ? 'No se encontraron productos para los filtros activos' : 'No hay productos en el Catálogo Maestro'}</h3>
                            <p class="muted small">${hasFilters
                                ? 'Prueba cambiando el texto de búsqueda o seleccionando otra pestaña de estado.'
                                : 'Publica el primer producto maestro para que todos los comercios puedan adoptarlo.'
                            }</p>
                            ${hasFilters
                                ? '<button type="button" id="sa-empty-clear" class="btn btn-secondary">Limpiar filtros</button>'
                                : '<button type="button" id="sa-empty-create" class="btn btn-primary">+ Nuevo producto maestro</button>'
                            }
                        </div>
                    `
                    : `
                        <div class="table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Código EAN / Interno</th>
                                        <th>Producto y descripción</th>
                                        <th>Marca / Categoría / Unidad</th>
                                        <th>Origen</th>
                                        <th>Estado</th>
                                        <th>Curación</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    ${products.map((p) => {
                                        const isPending = p.verification_status === 'PENDING';
                                        const isVerified = p.verification_status === 'VERIFIED';
                                        const isRejected = p.verification_status === 'REJECTED';
                                        const originLabel = p.proposed_by_tenant_name
                                            ? `Propuesto por ${p.proposed_by_tenant_name}`
                                            : 'Plataforma';
                                        return `
                                            <tr class="${isRejected ? 'row-inactive' : ''}">
                                                <td>
                                                    <div><code>${escapeHtml(p.barcode)}</code></div>
                                                    <div style="margin-top:4px;">${barcodeBadge(p)}</div>
                                                </td>
                                                <td>
                                                    <strong>${escapeHtml(p.name)}</strong>
                                                    ${p.short_description ? `<div class="muted small" style="margin-top:2px;">${escapeHtml(p.short_description)}</div>` : ''}
                                                </td>
                                                <td>
                                                    <div>${escapeHtml(p.brand)} · <span class="muted">${escapeHtml(p.base_category)}</span></div>
                                                    <div style="margin-top:4px;"><span class="badge">${escapeHtml(formatUnitLabel(p.unit_of_measure, p.unit_label))}</span></div>
                                                </td>
                                                <td class="muted small">${escapeHtml(originLabel)}</td>
                                                <td>
                                                    ${verBadge(p.verification_status)}
                                                    ${isRejected && p.rejection_reason
                                                        ? `<div class="muted small" style="margin-top:4px;max-width:190px;" title="${escapeHtml(p.rejection_reason)}">Motivo: ${escapeHtml(p.rejection_reason)}</div>`
                                                        : ''
                                                    }
                                                </td>
                                                <td>
                                                    <div class="row wrap">
                                                        ${isPending ? `<button type="button" class="btn btn-primary btn-sm" data-curate="${escapeHtml(p.id)}" data-decision="VERIFIED">Verificar</button>` : ''}
                                                        ${isRejected ? `<button type="button" class="btn btn-primary btn-sm" data-curate="${escapeHtml(p.id)}" data-decision="VERIFIED">Re-verificar</button>` : ''}
                                                        <button type="button" class="btn btn-secondary btn-sm" data-edit-mp="${escapeHtml(p.id)}">Editar</button>
                                                        ${(isPending || isVerified) ? `<button type="button" class="btn btn-danger btn-sm" data-curate="${escapeHtml(p.id)}" data-decision="REJECTED">Rechazar</button>` : ''}
                                                    </div>
                                                </td>
                                            </tr>
                                        `;
                                    }).join('')}
                                </tbody>
                            </table>
                        </div>

                        <div class="row-between wrap mt" style="margin-top:14px;gap:10px;">
                            <span class="muted small">Mostrando ${startIdx}–${endIdx} de ${meta.total} producto(s) · Página ${meta.page} de ${meta.total_pages}</span>
                            <div class="row" style="gap:6px;">
                                <button type="button" id="sa-pg-prev" class="btn btn-secondary btn-sm" ${meta.page <= 1 ? 'disabled' : ''}>Anterior</button>
                                <button type="button" id="sa-pg-next" class="btn btn-secondary btn-sm" ${meta.page >= meta.total_pages ? 'disabled' : ''}>Siguiente</button>
                            </div>
                        </div>
                    `
                }
            </div>
        `;

        document.getElementById('sa-open-new-master')?.addEventListener('click', openCreateMasterModal);
        document.getElementById('sa-open-import-master')?.addEventListener('click', () => {
            openImportExcelModal({
                api,
                scope: 'master',
                onCompleted: () => load(),
            });
        });
        document.getElementById('sa-empty-create')?.addEventListener('click', openCreateMasterModal);
        document.getElementById('sa-master-refresh')?.addEventListener('click', load);

        const clearFilters = () => {
            filters.q = '';
            filters.status = '';
            filters.page = 1;
            load();
        };
        document.getElementById('sa-master-clear')?.addEventListener('click', clearFilters);
        document.getElementById('sa-empty-clear')?.addEventListener('click', clearFilters);

        document.getElementById('sa-jump-pending')?.addEventListener('click', () => {
            filters.status = 'PENDING';
            filters.page = 1;
            load();
        });

        document.getElementById('sa-master-search-form')?.addEventListener('submit', (e) => {
            e.preventDefault();
            filters.q = document.getElementById('sa-master-search').value.trim();
            filters.page = 1;
            load();
        });

        document.getElementById('sa-master-perpage')?.addEventListener('change', (e) => {
            filters.per_page = Number(e.target.value);
            filters.page = 1;
            load();
        });

        container.querySelectorAll('[data-m-st]').forEach((btn) => {
            btn.addEventListener('click', () => {
                filters.status = btn.dataset.mSt;
                filters.page = 1;
                load();
            });
        });

        document.getElementById('sa-pg-prev')?.addEventListener('click', () => {
            if (filters.page > 1) {
                filters.page -= 1;
                load();
            }
        });

        document.getElementById('sa-pg-next')?.addEventListener('click', () => {
            if (filters.page < meta.total_pages) {
                filters.page += 1;
                load();
            }
        });

        container.querySelectorAll('[data-curate]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const product = products.find((item) => item.id === btn.dataset.curate);
                if (product) handleCurate(product, btn.dataset.decision);
            });
        });

        container.querySelectorAll('[data-edit-mp]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const p = products.find((item) => item.id === btn.dataset.editMp);
                if (p) openEditMasterModal(p);
            });
        });
    }

    await load();
}
