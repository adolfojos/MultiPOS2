import { escapeHtml, formatUsdDecimal, formatVesDecimal } from '../store.js';
import { confirmAction, toastError, toastSuccess, toastWarning } from './alerts.js';
import { openViewModal } from './modal.js';

const MAX_FILE_BYTES = 5 * 1024 * 1024;

function readFileAsBase64(file) {
    return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => {
            const result = String(reader.result || '');
            const commaIdx = result.indexOf(',');
            resolve(commaIdx !== -1 ? result.slice(commaIdx + 1) : result);
        };
        reader.onerror = () => reject(new Error('No se pudo leer el archivo seleccionado.'));
        reader.readAsDataURL(file);
    });
}

/**
 * Abre el modal completo de importación desde Excel (.xlsx / .csv) con:
 * 1) Descarga de plantilla oficial + carga validada
 * 2) Previsualización fila por fila (Válidas / Duplicados con resolución / Errores)
 * 3) Confirmación SweetAlert2 + Resumen final + Descarga de reporte de errores
 */
export function openImportExcelModal({ api, scope = 'tenant', onCompleted = null }) {
    const isTenant = scope === 'tenant';
    const publicTemplateBase = `${api.baseUrl}/api/v1/public/import-templates/${isTenant ? 'tenant' : 'master'}`;
    const previewEndpoint = isTenant ? '/api/v1/inventory/import/preview' : '/api/v1/master-catalog/import/preview';
    const commitEndpoint = isTenant ? '/api/v1/inventory/import/commit' : '/api/v1/master-catalog/import/commit';
    const templateFilename = isTenant ? 'plantilla_catalogo_comercio' : 'plantilla_catalogo_maestro';

    const columnsHelp = isTenant
        ? 'SKU, EAN/UPC (opcional), Nombre, Descripción, Marca, Categoría, Unidad (kg, L, g, und, paq, caja), Costo USD, Precio USD, Stock inicial, Stock mínimo'
        : 'EAN/UPC (vacío o "Sin EAN" para interno), Nombre, Descripción, Marca, Categoría, Unidad, Estado (Verificado / Pendiente)';

    let step = 'upload'; // 'upload' | 'preview' | 'summary'
    let root = null;
    let previewData = null;
    let rowActions = new Map();
    let statusFilter = 'ALL';
    let commitSummary = null;
    let busy = false;

    function getCountsByAction() {
        const rows = previewData?.rows || [];
        let toCreate = 0;
        let toUpdate = 0;
        let toAddStock = 0;
        let toSkip = 0;
        let withError = 0;

        for (const r of rows) {
            const act = rowActions.get(r.row_number) || r.default_action;
            if (act === 'create') toCreate += 1;
            else if (act === 'update') toUpdate += 1;
            else if (act === 'add_stock') toAddStock += 1;
            else if (act === 'skip') toSkip += 1;
            else withError += 1;
        }

        return { toCreate, toUpdate, toAddStock, toSkip, withError, actionable: toCreate + toUpdate + toAddStock };
    }

    async function handleFileSelected(file) {
        if (!file || busy) return;
        const name = file.name || '';
        const ext = name.split('.').pop()?.toLowerCase() || '';
        if (!['xlsx', 'csv'].includes(ext)) {
            toastError('Formato no soportado. Selecciona un archivo Excel (.xlsx) o CSV (.csv).');
            return;
        }
        if (file.size > MAX_FILE_BYTES) {
            toastError('El archivo supera el límite máximo de 5 MB.');
            return;
        }

        busy = true;
        renderUploadStep('Analizando y validando archivo...');
        try {
            const b64 = await readFileAsBase64(file);
            const res = await api.request('POST', previewEndpoint, {
                filename: name,
                content_base64: b64,
            });
            previewData = res.data;
            rowActions = new Map();
            for (const r of (previewData.rows || [])) {
                rowActions.set(r.row_number, r.default_action);
            }
            statusFilter = 'ALL';
            step = 'preview';
            render();
        } catch (err) {
            toastError(err.message);
            renderUploadStep('');
        } finally {
            busy = false;
        }
    }

    async function handleConfirmCommit() {
        if (!previewData || busy) return;
        const stats = getCountsByAction();
        if (stats.actionable === 0) {
            toastWarning('No hay filas válidas ni duplicados marcados para importar.');
            return;
        }

        const summaryLines = [
            `• Nuevos a crear: ${stats.toCreate}`,
            `• Duplicados a actualizar: ${stats.toUpdate}`,
            ...(isTenant ? [`• Duplicados sumando stock: ${stats.toAddStock}`] : []),
            `• Omitidos: ${stats.toSkip} · Con error: ${stats.withError}`,
        ].join('\n');

        const confirmed = await confirmAction({
            title: `¿Confirmar importación de ${stats.actionable} producto(s)?`,
            text: summaryLines,
            confirmText: 'Sí, importar ahora',
            variant: 'primary',
        });
        if (!confirmed) return;

        busy = true;
        const confirmBtn = root?.querySelector('#imp-confirm-btn');
        if (confirmBtn) {
            confirmBtn.disabled = true;
            confirmBtn.textContent = 'Importando...';
        }

        try {
            const payloadRows = (previewData.rows || []).map((r) => ({
                row_number: r.row_number,
                action: rowActions.get(r.row_number) || r.default_action,
                errors: r.errors || [],
                ...(r.normalized || {}),
            }));

            const res = await api.request('POST', commitEndpoint, {
                filename: previewData.filename,
                rows: payloadRows,
            });
            commitSummary = res.data;
            step = 'summary';
            toastSuccess('Importación completada correctamente.');
            render();
            if (typeof onCompleted === 'function') {
                onCompleted();
            }
        } catch (err) {
            toastError(err.message);
            if (confirmBtn) {
                confirmBtn.disabled = false;
                confirmBtn.textContent = `Confirmar importación (${stats.actionable})`;
            }
        } finally {
            busy = false;
        }
    }

    function renderUploadStep(loadingText = '') {
        if (!root) return;
        root.innerHTML = `
            <div class="alert" style="margin-bottom:14px;">
                <div class="row-between wrap" style="gap:10px;">
                    <div>
                        <strong>1. Descarga la plantilla oficial</strong>
                        <div class="muted small" style="margin-top:3px;">Incluye las columnas exactas y 1 fila de ejemplo. Soporta coma o punto decimal y UTF-8.</div>
                    </div>
                    <div class="row wrap" style="gap:6px;">
                        <a id="imp-dl-xlsx" class="btn btn-primary btn-sm" href="${escapeHtml(publicTemplateBase)}?format=xlsx" download="${escapeHtml(templateFilename)}.xlsx">Descargar plantilla .xlsx</a>
                        <a id="imp-dl-csv" class="btn btn-secondary btn-sm" href="${escapeHtml(publicTemplateBase)}?format=csv" download="${escapeHtml(templateFilename)}.csv">Plantilla .csv</a>
                    </div>
                </div>
                <div class="muted small" style="margin-top:8px;"><strong>Columnas:</strong> ${escapeHtml(columnsHelp)}</div>
            </div>

            <div id="imp-dropzone" class="import-dropzone ${loadingText ? 'is-loading' : ''}" tabindex="0" role="button">
                <input type="file" id="imp-file-input" accept=".xlsx,.csv" class="hidden">
                <div class="empty-tag-icon" aria-hidden="true">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                </div>
                ${loadingText
                    ? `<strong>${escapeHtml(loadingText)}</strong><p class="muted small">Validando columnas, unidades, códigos EAN y duplicados...</p>`
                    : `
                        <strong>2. Arrastra tu archivo Excel (.xlsx) o CSV aquí</strong>
                        <p class="muted small">o haz clic para seleccionarlo desde tu equipo (máx. 5 MB). Podrás revisar todos los datos antes de guardar.</p>
                        <span class="btn btn-secondary btn-sm">Seleccionar archivo</span>
                    `
                }
            </div>
        `;

        const dropzone = root.querySelector('#imp-dropzone');
        const fileInput = root.querySelector('#imp-file-input');

        if (!loadingText && dropzone && fileInput) {
            dropzone.addEventListener('click', () => fileInput.click());
            dropzone.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    fileInput.click();
                }
            });
            dropzone.addEventListener('dragover', (e) => {
                e.preventDefault();
                dropzone.classList.add('drag-over');
            });
            dropzone.addEventListener('dragleave', () => dropzone.classList.remove('drag-over'));
            dropzone.addEventListener('drop', (e) => {
                e.preventDefault();
                dropzone.classList.remove('drag-over');
                const file = e.dataTransfer?.files?.[0];
                if (file) handleFileSelected(file);
            });
            fileInput.addEventListener('change', () => {
                const file = fileInput.files?.[0];
                if (file) handleFileSelected(file);
            });
        }
    }

    function renderPreviewStep() {
        if (!root || !previewData) return;
        const rows = previewData.rows || [];
        const filteredRows = statusFilter === 'ALL'
            ? rows
            : rows.filter((r) => r.status === statusFilter);
        const stats = getCountsByAction();

        root.innerHTML = `
            <div class="grid-4" style="margin-bottom:12px;">
                <div class="kpi-card">
                    <div class="kpi-label">Total filas</div>
                    <div class="kpi-value" style="font-size:1.15rem;">${previewData.total_rows}</div>
                    <div class="muted small">${escapeHtml(previewData.filename)}</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Válidas (nuevas)</div>
                    <div class="kpi-value" style="font-size:1.15rem;color:var(--accent-text);">${previewData.valid_count}</div>
                    <div class="muted small">Listas para crear</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Duplicados</div>
                    <div class="kpi-value" style="font-size:1.15rem;color:var(--warn);">${previewData.duplicate_count}</div>
                    <div class="muted small">Requieren decisión</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Con error</div>
                    <div class="kpi-value" style="font-size:1.15rem;color:${previewData.error_count > 0 ? 'var(--danger)' : 'var(--text-primary)'};">${previewData.error_count}</div>
                    <div class="muted small">No se importarán</div>
                </div>
            </div>

            <div class="row-between wrap" style="margin-bottom:10px;gap:8px;">
                <div class="row wrap" style="gap:6px;">
                    ${[
                        ['ALL', `Todas (${previewData.total_rows})`],
                        ['VALID', `Válidas (${previewData.valid_count})`],
                        ['DUPLICATE', `Duplicados (${previewData.duplicate_count})`],
                        ['ERROR', `Con error (${previewData.error_count})`],
                    ].map(([st, label]) => `
                        <button type="button" class="btn ${statusFilter === st ? 'btn-primary' : 'btn-secondary'} btn-sm" data-imp-filter="${st}">${label}</button>
                    `).join('')}
                </div>

                ${previewData.duplicate_count > 0 ? `
                    <div class="row wrap" style="gap:6px;">
                        <span class="muted small">Duplicados en lote:</span>
                        <button type="button" class="btn btn-secondary btn-sm" data-bulk-dup="skip">Omitir todos</button>
                        <button type="button" class="btn btn-secondary btn-sm" data-bulk-dup="update">Actualizar todos</button>
                        ${isTenant ? '<button type="button" class="btn btn-secondary btn-sm" data-bulk-dup="add_stock">Sumar stock a todos</button>' : ''}
                    </div>
                ` : ''}
            </div>

            <div class="table-wrap" style="max-height:330px;overflow-y:auto;margin-bottom:14px;">
                <table>
                    <thead>
                        <tr>
                            <th>Fila</th>
                            <th>Estado</th>
                            <th>${isTenant ? 'SKU / EAN' : 'EAN / Interno'}</th>
                            <th>Producto</th>
                            <th>${isTenant ? 'Precio / Stock' : 'Categoría / Estado'}</th>
                            <th>Acción / Detalle</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${filteredRows.map((r) => {
                            const n = r.normalized || {};
                            const act = rowActions.get(r.row_number) || r.default_action;
                            const rowCls = r.status === 'VALID'
                                ? 'imp-row-valid'
                                : (r.status === 'DUPLICATE' ? 'imp-row-dup' : 'imp-row-err');
                            const badge = r.status === 'VALID'
                                ? '<span class="badge badge-ok">Válida</span>'
                                : (r.status === 'DUPLICATE' ? '<span class="badge badge-warn">Duplicado</span>' : '<span class="badge badge-danger">Error</span>');

                            const colInfo = isTenant
                                ? (r.status === 'ERROR'
                                    ? '<span class="muted small">—</span>'
                                    : `<div class="currency-num"><strong>${formatUsdDecimal(n.sale_price_usd)}</strong> <span class="muted small">(${formatVesDecimal(n.sale_price_ves)})</span></div>
                                       <div class="muted small">Costo ${formatUsdDecimal(n.cost_usd)} · Stock: ${n.stock_quantity} ${escapeHtml(n.unit_label || '')}</div>`)
                                : (r.status === 'ERROR'
                                    ? '<span class="muted small">—</span>'
                                    : `<div>${escapeHtml(n.brand || '')} · <span class="muted">${escapeHtml(n.base_category || '')}</span></div>
                                       <div class="muted small">${escapeHtml(n.unit_label || '')} · ${n.verification_status === 'VERIFIED' ? 'Verificado' : 'Pendiente'}</div>`);

                            let actionCell = '';
                            if (r.status === 'VALID') {
                                actionCell = '<span class="small" style="color:var(--accent-text);font-weight:600;">✓ Crear nuevo</span>';
                            } else if (r.status === 'ERROR') {
                                actionCell = `<div class="small text-danger">${(r.errors || []).map((e) => `• ${escapeHtml(e)}`).join('<br>')}</div>`;
                            } else {
                                const ex = r.existing || {};
                                const exDesc = isTenant
                                    ? `Ya existe (${ex.matched_by || 'SKU'}): ${ex.local_sku} · Stock ${ex.stock_quantity} · ${formatUsdDecimal(ex.sale_price_usd)}`
                                    : `Ya existe: ${ex.name} (${ex.brand})`;
                                actionCell = `
                                    <div class="muted small" style="margin-bottom:4px;">${escapeHtml(exDesc)}</div>
                                    <select class="input imp-row-action-sel" data-row-num="${r.row_number}" style="height:30px;font-size:0.78rem;padding:0 8px;">
                                        <option value="skip" ${act === 'skip' ? 'selected' : ''}>Omitir fila</option>
                                        <option value="update" ${act === 'update' ? 'selected' : ''}>${isTenant ? 'Actualizar datos/precios' : 'Actualizar metadatos'}</option>
                                        ${isTenant ? `<option value="add_stock" ${act === 'add_stock' ? 'selected' : ''}>Sumar al stock (+${n.stock_quantity || 0})</option>` : ''}
                                    </select>
                                `;
                            }

                            return `
                                <tr class="${rowCls}">
                                    <td class="muted small">#${r.row_number}</td>
                                    <td>${badge}</td>
                                    <td>
                                        <code>${escapeHtml(r.identifier || '—')}</code>
                                        ${isTenant && n.barcode ? `<div class="muted small">${escapeHtml(n.barcode)}</div>` : ''}
                                    </td>
                                    <td>
                                        <strong>${escapeHtml(r.name || '(Sin nombre)')}</strong>
                                        ${n.description ? `<div class="muted small">${escapeHtml(n.description.slice(0, 60))}${n.description.length > 60 ? '…' : ''}</div>` : ''}
                                    </td>
                                    <td>${colInfo}</td>
                                    <td style="min-width:190px;">${actionCell}</td>
                                </tr>
                            `;
                        }).join('')}
                    </tbody>
                </table>
            </div>

            <div class="row-between wrap" style="gap:10px;">
                <button type="button" id="imp-back-upload" class="btn btn-secondary">← Cargar otro archivo</button>
                <button type="button" id="imp-confirm-btn" class="btn btn-primary" ${stats.actionable === 0 ? 'disabled' : ''}>
                    Confirmar importación (${stats.actionable} ${stats.actionable === 1 ? 'fila' : 'filas'})
                </button>
            </div>
        `;

        root.querySelectorAll('[data-imp-filter]').forEach((btn) => {
            btn.addEventListener('click', () => {
                statusFilter = btn.dataset.impFilter;
                renderPreviewStep();
            });
        });

        root.querySelectorAll('[data-bulk-dup]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const bulkAct = btn.dataset.bulkDup;
                for (const r of rows) {
                    if (r.status === 'DUPLICATE') {
                        rowActions.set(r.row_number, bulkAct);
                    }
                }
                renderPreviewStep();
            });
        });

        root.querySelectorAll('.imp-row-action-sel').forEach((sel) => {
            sel.addEventListener('change', () => {
                rowActions.set(Number(sel.dataset.rowNum), sel.value);
                const updatedStats = getCountsByAction();
                const cBtn = root.querySelector('#imp-confirm-btn');
                if (cBtn) {
                    cBtn.disabled = updatedStats.actionable === 0;
                    cBtn.textContent = `Confirmar importación (${updatedStats.actionable} ${updatedStats.actionable === 1 ? 'fila' : 'filas'})`;
                }
            });
        });

        root.querySelector('#imp-back-upload')?.addEventListener('click', () => {
            step = 'upload';
            previewData = null;
            render();
        });

        root.querySelector('#imp-confirm-btn')?.addEventListener('click', handleConfirmCommit);
    }

    function renderSummaryStep() {
        if (!root || !commitSummary) return;
        const issues = commitSummary.issues || [];

        root.innerHTML = `
            <div class="alert alert-ok" style="margin-bottom:14px;">
                <strong>Importación finalizada</strong> — Los cambios fueron guardados y registrados en auditoría.
            </div>

            <div class="grid-4" style="margin-bottom:14px;">
                <div class="kpi-card">
                    <div class="kpi-label">Creados</div>
                    <div class="kpi-value" style="color:var(--accent-text);">${commitSummary.created_count}</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">${isTenant ? 'Actualizados / +Stock' : 'Actualizados'}</div>
                    <div class="kpi-value">${isTenant ? `${commitSummary.updated_count} / ${commitSummary.stock_added_count}` : commitSummary.updated_count}</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Omitidos</div>
                    <div class="kpi-value">${commitSummary.skipped_count}</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Con error</div>
                    <div class="kpi-value" style="color:${commitSummary.error_count > 0 ? 'var(--danger)' : 'var(--text-primary)'};">${commitSummary.error_count}</div>
                </div>
            </div>

            ${issues.length > 0 ? `
                <div class="card" style="margin-bottom:14px;">
                    <div class="row-between wrap" style="margin-bottom:10px;gap:8px;">
                        <div>
                            <strong>Filas no importadas (${issues.length})</strong>
                            <div class="muted small">Descarga el reporte para corregir los datos y volver a subir solo esas filas.</div>
                        </div>
                        <div class="row wrap" style="gap:6px;">
                            <button type="button" id="imp-dl-err-xlsx" class="btn btn-primary btn-sm">Descargar reporte .xlsx</button>
                            <button type="button" id="imp-dl-err-csv" class="btn btn-secondary btn-sm">Descargar .csv</button>
                        </div>
                    </div>
                    <div class="table-wrap" style="max-height:220px;overflow-y:auto;">
                        <table>
                            <thead>
                                <tr>
                                    <th>Fila</th>
                                    <th>Identificador</th>
                                    <th>Nombre</th>
                                    <th>Estado</th>
                                    <th>Motivo</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${issues.map((i) => `
                                    <tr>
                                        <td class="muted small">#${i.row_number}</td>
                                        <td><code>${escapeHtml(i.identifier || '—')}</code></td>
                                        <td>${escapeHtml(i.name || '—')}</td>
                                        <td><span class="badge ${i.status === 'ERROR' ? 'badge-danger' : 'badge-warn'}">${i.status === 'ERROR' ? 'Error' : 'Omitida'}</span></td>
                                        <td class="small">${escapeHtml(i.reason)}</td>
                                    </tr>
                                `).join('')}
                            </tbody>
                        </table>
                    </div>
                </div>
            ` : ''}

            <div class="row" style="justify-content:flex-end;">
                <button type="button" id="imp-import-another" class="btn btn-secondary">Importar otro archivo</button>
            </div>
        `;

        const downloadErrors = async (format) => {
            try {
                await api.downloadPostFile(
                    '/api/v1/import/error-report',
                    { format, issues },
                    `reporte_errores_importacion.${format}`,
                );
                toastSuccess(`Reporte de errores (.${format}) descargado.`);
            } catch (err) {
                toastError(err.message);
            }
        };

        root.querySelector('#imp-dl-err-xlsx')?.addEventListener('click', () => downloadErrors('xlsx'));
        root.querySelector('#imp-dl-err-csv')?.addEventListener('click', () => downloadErrors('csv'));
        root.querySelector('#imp-import-another')?.addEventListener('click', () => {
            step = 'upload';
            previewData = null;
            commitSummary = null;
            render();
        });
    }

    function render() {
        if (step === 'upload') renderUploadStep('');
        else if (step === 'preview') renderPreviewStep();
        else renderSummaryStep();
    }

    openViewModal({
        title: isTenant ? 'Importar Excel — Catálogo del Comercio' : 'Importar Excel — Catálogo Maestro Global',
        subtitle: isTenant
            ? 'Carga masiva (.xlsx / .csv) con validación previa, control de duplicados y cálculo bimonetario USD/Bs.'
            : 'Carga masiva (.xlsx / .csv) al Catálogo Maestro con validación EAN y control de curación.',
        size: 'xl',
        bodyHtml: '<div id="import-excel-modal-root"></div>',
        onMount: (backdrop) => {
            root = backdrop.querySelector('#import-excel-modal-root');
            render();
        },
    });
}
