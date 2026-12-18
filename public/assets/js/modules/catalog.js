import { escapeHtml, formatUnitLabel, formatUsdCents, formatVesCents, store, UNIT_OPTIONS } from '../store.js';
import { toastError, toastSuccess } from '../ui/alerts.js';
import { openImportExcelModal } from '../ui/import-excel-modal.js';
import { openFormModal } from '../ui/modal.js';
import { createProductCard } from '../ui/product-card.js';

export async function renderCatalog(container, api) {
    let viewMode = localStorage.getItem('multipos2_catalog_view') || 'cards';

    container.innerHTML = '<div class="muted">Cargando catálogo...</div>';
    const [invRes, masterRes] = await Promise.all([
        api.request('GET', '/api/v1/inventory'),
        api.request('GET', '/api/v1/master-catalog'),
    ]);

    const localProducts = invRes.data || [];
    const masterProducts = masterRes.data || [];
    const isAdmin = store.user?.role === 'TENANT_ADMIN';

    function renderUnitOptionsHtml(selected = 'UNIT') {
        return UNIT_OPTIONS.map(
            (u) => `<option value="${u.value}" ${selected === u.value ? 'selected' : ''}>${escapeHtml(u.label)}</option>`
        ).join('');
    }

    function openAdoptModal(masterId, suggestedSku, productName, brand = '', defaultDesc = '') {
        openFormModal({
            title: 'Adoptar del Catálogo Maestro',
            subtitle: `${productName}${brand ? ` · ${brand}` : ''}`,
            size: 'md',
            submitText: 'Adoptar producto',
            bodyHtml: `
                <div class="form-grid">
                    <div class="field">
                        <label for="ad-sku">SKU local del comercio</label>
                        <input type="text" id="ad-sku" class="input" required value="${escapeHtml(suggestedSku)}">
                    </div>
                    <div class="field">
                        <label for="ad-location">Ubicación / Almacén (opcional)</label>
                        <input type="text" id="ad-location" class="input" maxlength="80" value="Almacén principal" placeholder="Ej. Almacén principal, Nevera 1">
                    </div>
                    <div class="field">
                        <label for="ad-cost">Costo base (USD)</label>
                        <input type="text" id="ad-cost" class="input" required value="1.50" placeholder="1.50">
                    </div>
                    <div class="field">
                        <label for="ad-margin">Margen de ganancia (%)</label>
                        <input type="text" id="ad-margin" class="input" required value="30.00" placeholder="30.00">
                    </div>
                    <div class="field">
                        <label for="ad-stock">Stock inicial</label>
                        <input type="number" id="ad-stock" class="input" required min="0" value="12">
                    </div>
                    <div class="field">
                        <label for="ad-min">Stock mínimo</label>
                        <input type="number" id="ad-min" class="input" required min="0" value="3">
                    </div>
                    <div class="field span-2">
                        <label for="ad-desc">Descripción corta local (opcional, máx. 180)</label>
                        <input type="text" id="ad-desc" class="input" maxlength="180" value="${escapeHtml(defaultDesc)}" placeholder="Ej. Presentación sellada, empaque al vacío o detalle clave">
                    </div>
                    <div class="field span-2">
                        <label for="ad-img">URL de imagen local (opcional, sobrescribe imagen maestra)</label>
                        <input type="url" id="ad-img" class="input" maxlength="255" placeholder="https://...">
                    </div>
                </div>
                <div class="alert mt" id="ad-price-preview">Precio estimado de venta: <strong>${formatUsdCents(195)}</strong></div>
            `,
            onMount: (backdrop) => {
                const costInput = backdrop.querySelector('#ad-cost');
                const marginInput = backdrop.querySelector('#ad-margin');
                const preview = backdrop.querySelector('#ad-price-preview');
                const updatePreview = () => {
                    const cost = parseFloat(String(costInput.value).replace(',', '.')) || 0;
                    const margin = parseFloat(String(marginInput.value).replace(',', '.')) || 0;
                    const rate = parseFloat(String(store.rateStr).replace(',', '.')) || 0;
                    const saleUsdCents = Math.round(cost * (1 + margin / 100) * 100);
                    const saleVesCents = Math.round((saleUsdCents / 100) * rate * 100);
                    preview.innerHTML = `Precio estimado: <strong class="currency-num">${formatUsdCents(saleUsdCents)}</strong>${rate > 0 ? ` <span class="muted currency-num">(${formatVesCents(saleVesCents)})</span>` : ''}`;
                };
                costInput.addEventListener('input', updatePreview);
                marginInput.addEventListener('input', updatePreview);
                updatePreview();
            },
            onSubmit: async (form) => {
                await api.request('POST', '/api/v1/inventory/adopt', {
                    master_product_id: masterId,
                    local_sku: form.querySelector('#ad-sku').value.trim(),
                    cost_usd: form.querySelector('#ad-cost').value.trim(),
                    profit_margin_percent: form.querySelector('#ad-margin').value.trim(),
                    stock_quantity: Number(form.querySelector('#ad-stock').value),
                    min_stock_quantity: Number(form.querySelector('#ad-min').value),
                    storage_location: form.querySelector('#ad-location').value.trim() || null,
                    custom_description: form.querySelector('#ad-desc').value.trim() || null,
                    custom_image_url: form.querySelector('#ad-img').value.trim() || null,
                });
                toastSuccess(`"${productName}" incorporado a tu catálogo.`);
                await renderCatalog(container, api);
            },
        });
    }

    function openCreateCustomModal() {
        openFormModal({
            title: 'Nuevo producto exclusivo del comercio',
            subtitle: 'Producto privado de tu tienda (sin vínculo al Catálogo Maestro Global).',
            size: 'md',
            submitText: 'Crear producto',
            bodyHtml: `
                <div class="form-grid">
                    <div class="field">
                        <label for="cp-sku">SKU local</label>
                        <input type="text" id="cp-sku" class="input" required placeholder="Ej. QUESO-LLANERO-1K">
                    </div>
                    <div class="field">
                        <label for="cp-unit">Unidad de medida</label>
                        <select id="cp-unit" class="input">
                            ${renderUnitOptionsHtml('UNIT')}
                        </select>
                    </div>
                    <div class="field span-2">
                        <label for="cp-name">Nombre del producto</label>
                        <input type="text" id="cp-name" class="input" required placeholder="Ej. Queso Blanco Llanero 1Kg">
                    </div>
                    <div class="field span-2">
                        <label for="cp-desc">Descripción corta (opcional, máx. 180 caracteres)</label>
                        <input type="text" id="cp-desc" class="input" maxlength="180" placeholder="Ej. Textura firme, sabor tradicional, empacado al vacío">
                    </div>
                    <div class="field">
                        <label for="cp-cat">Categoría (opcional)</label>
                        <input type="text" id="cp-cat" class="input" placeholder="Ej. Lácteos">
                    </div>
                    <div class="field">
                        <label for="cp-location">Ubicación / Almacén (opcional)</label>
                        <input type="text" id="cp-location" class="input" maxlength="80" value="Almacén principal" placeholder="Ej. Almacén principal">
                    </div>
                    <div class="field">
                        <label for="cp-brand">Marca / Productor (opcional)</label>
                        <input type="text" id="cp-brand" class="input" placeholder="Ej. Finca Local">
                    </div>
                    <div class="field">
                        <label for="cp-barcode">Código de barras (opcional)</label>
                        <input type="text" id="cp-barcode" class="input" placeholder="EAN-13 / UPC">
                    </div>
                    <div class="field span-2">
                        <label for="cp-img">URL de imagen del producto (opcional)</label>
                        <input type="url" id="cp-img" class="input" maxlength="255" placeholder="https://...">
                    </div>
                    <div class="field">
                        <label for="cp-cost">Costo USD</label>
                        <input type="text" id="cp-cost" class="input" required placeholder="2.50">
                    </div>
                    <div class="field">
                        <label for="cp-margin">Margen %</label>
                        <input type="text" id="cp-margin" class="input" required value="35.00">
                    </div>
                    <div class="field">
                        <label for="cp-stock">Stock inicial</label>
                        <input type="number" id="cp-stock" class="input" required min="0" value="10">
                    </div>
                    <div class="field">
                        <label for="cp-min">Stock mínimo</label>
                        <input type="number" id="cp-min" class="input" required min="0" value="3">
                    </div>
                </div>
            `,
            onSubmit: async (form) => {
                await api.request('POST', '/api/v1/inventory/custom', {
                    local_sku: form.querySelector('#cp-sku').value.trim(),
                    custom_name: form.querySelector('#cp-name').value.trim(),
                    unit_of_measure: form.querySelector('#cp-unit').value,
                    custom_category: form.querySelector('#cp-cat').value.trim() || null,
                    custom_brand: form.querySelector('#cp-brand').value.trim() || null,
                    custom_barcode: form.querySelector('#cp-barcode').value.trim() || null,
                    custom_description: form.querySelector('#cp-desc').value.trim() || null,
                    custom_image_url: form.querySelector('#cp-img').value.trim() || null,
                    storage_location: form.querySelector('#cp-location').value.trim() || null,
                    cost_usd: form.querySelector('#cp-cost').value.trim(),
                    profit_margin_percent: form.querySelector('#cp-margin').value.trim(),
                    stock_quantity: Number(form.querySelector('#cp-stock').value),
                    min_stock_quantity: Number(form.querySelector('#cp-min').value),
                });
                toastSuccess('Producto exclusivo creado en tu catálogo.');
                await renderCatalog(container, api);
            },
        });
    }

    function openEditProductModal(product) {
        openFormModal({
            title: `Editar producto — ${product.name}`,
            subtitle: `SKU ${product.local_sku} · ${product.is_custom_product ? 'Producto local' : 'Adoptado de Catálogo Maestro'}`,
            size: 'md',
            submitText: 'Guardar cambios',
            bodyHtml: `
                <div class="form-grid">
                    <div class="field">
                        <label for="ep-cost">Costo USD</label>
                        <input type="text" id="ep-cost" class="input" required value="${escapeHtml(product.cost.usd)}">
                    </div>
                    <div class="field">
                        <label for="ep-margin">Margen %</label>
                        <input type="text" id="ep-margin" class="input" required value="${escapeHtml(product.profit_margin_percent)}">
                    </div>
                    <div class="field">
                        <label for="ep-min">Stock mínimo</label>
                        <input type="number" id="ep-min" class="input" required min="0" value="${product.min_stock_quantity}">
                    </div>
                    <div class="field">
                        <label for="ep-unit">Unidad de medida</label>
                        <select id="ep-unit" class="input">
                            ${renderUnitOptionsHtml(product.unit_of_measure)}
                        </select>
                    </div>
                    <div class="field">
                        <label for="ep-cat">Categoría</label>
                        <input type="text" id="ep-cat" class="input" value="${escapeHtml(product.category || '')}" placeholder="Ej. Lácteos">
                    </div>
                    <div class="field">
                        <label for="ep-location">Ubicación / Almacén</label>
                        <input type="text" id="ep-location" class="input" maxlength="80" value="${escapeHtml(product.storage_location || '')}" placeholder="Ej. Almacén principal">
                    </div>
                    <div class="field span-2">
                        <label for="ep-desc">Descripción corta (máx. 180 caracteres)</label>
                        <input type="text" id="ep-desc" class="input" maxlength="180" value="${escapeHtml(product.description || '')}" placeholder="Presentación, empaque, sabor o detalle clave">
                    </div>
                    <div class="field span-2">
                        <label for="ep-img">URL de imagen (opcional)</label>
                        <input type="url" id="ep-img" class="input" maxlength="255" value="${escapeHtml(product.image_url || '')}" placeholder="https://...">
                    </div>
                </div>
            `,
            onSubmit: async (form) => {
                await api.request('PUT', `/api/v1/inventory/${product.id}`, {
                    cost_usd: form.querySelector('#ep-cost').value.trim(),
                    profit_margin_percent: form.querySelector('#ep-margin').value.trim(),
                    min_stock_quantity: Number(form.querySelector('#ep-min').value),
                    unit_of_measure: form.querySelector('#ep-unit').value,
                    custom_category: form.querySelector('#ep-cat').value.trim() || null,
                    storage_location: form.querySelector('#ep-location').value.trim() || null,
                    custom_description: form.querySelector('#ep-desc').value.trim() || null,
                    custom_image_url: form.querySelector('#ep-img').value.trim() || null,
                    notes: 'Actualización de ficha y precios desde Catálogo',
                });
                toastSuccess(`Producto "${product.name}" actualizado.`);
                await renderCatalog(container, api);
            },
        });
    }

    function renderLocalProductsSection() {
        const host = document.getElementById('catalog-local-products-host');
        if (!host) return;

        if (localProducts.length === 0) {
            host.innerHTML = '<p class="muted small">Tu catálogo local aún está vacío. Crea un producto o adopta uno del Catálogo Maestro.</p>';
            return;
        }

        if (viewMode === 'cards') {
            const grid = document.createElement('div');
            grid.className = 'pos-product-grid catalog-cards-grid';
            for (const p of localProducts) {
                grid.appendChild(createProductCard(p, {
                    mode: 'catalog',
                    showVes: true,
                    canEdit: isAdmin,
                    onEdit: (prod) => openEditProductModal(prod),
                }));
            }
            host.innerHTML = '';
            host.appendChild(grid);
            return;
        }

        host.innerHTML = `
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>SKU</th>
                            <th>Producto</th>
                            <th>Etiquetas</th>
                            <th>Costo USD</th>
                            <th>Margen</th>
                            <th>Precio USD</th>
                            <th>Precio Bs.</th>
                            ${isAdmin ? '<th>Acción</th>' : ''}
                        </tr>
                    </thead>
                    <tbody>
                        ${localProducts.map((p) => {
                            const unit = formatUnitLabel(p.unit_of_measure, p.unit_label);
                            return `
                                <tr>
                                    <td><code>${escapeHtml(p.local_sku)}</code></td>
                                    <td>
                                        <strong>${escapeHtml(p.name)}</strong>
                                        ${p.description ? `<div class="muted small">${escapeHtml(p.description)}</div>` : ''}
                                    </td>
                                    <td>
                                        <div class="row wrap" style="gap:4px;">
                                            ${p.category ? `<span class="badge">${escapeHtml(p.category)}</span>` : ''}
                                            <span class="badge">${escapeHtml(unit)}</span>
                                            <span class="badge">${escapeHtml(p.storage_location || (p.is_custom_product ? 'Producto local' : 'Maestro'))}</span>
                                        </div>
                                    </td>
                                    <td class="muted currency-num">${formatUsdCents(p.cost.usd_cents)}</td>
                                    <td class="muted">${escapeHtml(p.profit_margin_percent)}%</td>
                                    <td><strong class="currency-num">${formatUsdCents(p.sale_price.usd_cents)}</strong></td>
                                    <td class="muted currency-num">${formatVesCents(p.sale_price.ves_cents)}</td>
                                    ${isAdmin ? `<td><button type="button" class="btn btn-ghost btn-sm" data-edit-pricing="${escapeHtml(p.id)}">Editar</button></td>` : ''}
                                </tr>
                            `;
                        }).join('')}
                    </tbody>
                </table>
            </div>
        `;

        host.querySelectorAll('[data-edit-pricing]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const p = localProducts.find((item) => item.id === btn.dataset.editPricing);
                if (p) openEditProductModal(p);
            });
        });
    }

    container.innerHTML = `
        <div class="module-header">
            <div>
                <h2>Catálogo</h2>
                <p class="module-subtitle">Adopta productos del Catálogo Maestro Global en 1 clic o gestiona productos exclusivos de tu comercio.</p>
            </div>
            <div class="row">
                <button type="button" id="reload-catalog-btn" class="btn btn-secondary">Actualizar</button>
                ${isAdmin ? '<button type="button" id="open-import-excel-catalog" class="btn btn-secondary">Importar Excel</button>' : ''}
                ${isAdmin ? '<button type="button" id="open-custom-product-modal" class="btn btn-primary">+ Nuevo producto</button>' : ''}
            </div>
        </div>

        ${isAdmin ? `
            <div class="card">
                <h3>Adopción rápida desde Catálogo Maestro Global</h3>
                <form id="catalog-scan-form" class="row" style="max-width:460px;">
                    <input type="text" id="catalog-barcode" class="input" placeholder="Escanear o escribir código EAN/UPC (ej. 7591016002025)" required>
                    <button type="submit" class="btn btn-primary">Buscar</button>
                </form>
                <div id="catalog-scan-result" class="mt hidden"></div>

                <div class="mt">
                    <div class="muted small" style="margin-bottom:8px;">Sugeridos del Catálogo Maestro Global:</div>
                    <div class="grid-2">
                        ${masterProducts.slice(0, 6).map((m) => `
                            <div class="master-suggest-card">
                                <div class="master-suggest-copy">
                                    <strong>${escapeHtml(m.name)}</strong>
                                    ${m.short_description ? `<div class="muted small" style="margin-top:2px;">${escapeHtml(m.short_description)}</div>` : ''}
                                    <div class="pcard-tags" style="margin-top:6px;">
                                        <span class="pcard-tag tag-category">${escapeHtml(m.base_category)}</span>
                                        <span class="pcard-tag tag-unit">${escapeHtml(formatUnitLabel(m.unit_of_measure, m.unit_label))}</span>
                                        <span class="pcard-tag tag-location">${escapeHtml(m.brand)} · ${escapeHtml(m.barcode)}</span>
                                    </div>
                                </div>
                                <button type="button" class="btn btn-secondary btn-sm" data-quick-adopt="${escapeHtml(m.id)}" data-barcode="${escapeHtml(m.barcode)}" data-name="${escapeHtml(m.name)}" data-brand="${escapeHtml(m.brand)}" data-desc="${escapeHtml(m.short_description || '')}">Adoptar</button>
                            </div>
                        `).join('')}
                    </div>
                </div>
            </div>
        ` : ''}

        <div class="card mt">
            <div class="row-between" style="margin-bottom:14px;">
                <h3 style="margin:0;">Productos activos de tu comercio (${localProducts.length})</h3>
                <div class="row" style="gap:6px;">
                    <button type="button" id="catalog-view-cards" class="btn ${viewMode === 'cards' ? 'btn-primary' : 'btn-secondary'} btn-sm">Tarjetas</button>
                    <button type="button" id="catalog-view-table" class="btn ${viewMode === 'table' ? 'btn-primary' : 'btn-secondary'} btn-sm">Tabla</button>
                </div>
            </div>
            <div id="catalog-local-products-host"></div>
        </div>
    `;

    renderLocalProductsSection();

    document.getElementById('catalog-view-cards')?.addEventListener('click', () => {
        viewMode = 'cards';
        localStorage.setItem('multipos2_catalog_view', 'cards');
        document.getElementById('catalog-view-cards')?.classList.replace('btn-secondary', 'btn-primary');
        document.getElementById('catalog-view-table')?.classList.replace('btn-primary', 'btn-secondary');
        renderLocalProductsSection();
    });
    document.getElementById('catalog-view-table')?.addEventListener('click', () => {
        viewMode = 'table';
        localStorage.setItem('multipos2_catalog_view', 'table');
        document.getElementById('catalog-view-table')?.classList.replace('btn-secondary', 'btn-primary');
        document.getElementById('catalog-view-cards')?.classList.replace('btn-primary', 'btn-secondary');
        renderLocalProductsSection();
    });

    document.getElementById('reload-catalog-btn')?.addEventListener('click', () => renderCatalog(container, api));
    document.getElementById('open-import-excel-catalog')?.addEventListener('click', () => {
        openImportExcelModal({
            api,
            scope: 'tenant',
            onCompleted: () => renderCatalog(container, api),
        });
    });
    document.getElementById('open-custom-product-modal')?.addEventListener('click', openCreateCustomModal);

    container.querySelectorAll('[data-quick-adopt]').forEach((btn) => {
        btn.addEventListener('click', () => openAdoptModal(
            btn.dataset.quickAdopt,
            `SKU-${btn.dataset.barcode.slice(-5)}`,
            btn.dataset.name,
            btn.dataset.brand,
            btn.dataset.desc || '',
        ));
    });

    document.getElementById('catalog-scan-form')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const barcode = document.getElementById('catalog-barcode').value.trim();
        const resultEl = document.getElementById('catalog-scan-result');
        resultEl.classList.remove('hidden');
        try {
            const res = await api.request('GET', `/api/v1/inventory/scan/${encodeURIComponent(barcode)}`);
            const d = res.data;
            if (d.match_type === 'LOCAL_INVENTORY') {
                resultEl.innerHTML = `<div class="alert alert-ok">Ya está en tu catálogo: <strong>${escapeHtml(d.local_product.name)}</strong> (${formatUsdCents(d.local_product.sale_price.usd_cents)})</div>`;
            } else if (d.match_type === 'MASTER_CATALOG_CANDIDATE') {
                const m = d.master_candidate;
                resultEl.innerHTML = `
                    <div class="alert">
                        <div class="row-between">
                            <span>Encontrado en Maestro: <strong>${escapeHtml(m.name)}</strong> (${escapeHtml(m.brand)})</span>
                            <button type="button" class="btn btn-primary btn-sm" id="scan-adopt-now">Adoptar en 1 clic</button>
                        </div>
                    </div>
                `;
                document.getElementById('scan-adopt-now')?.addEventListener('click', () => openAdoptModal(
                    m.id,
                    `SKU-${m.barcode.slice(-5)}`,
                    m.name,
                    m.brand,
                    m.short_description || '',
                ));
            } else {
                resultEl.innerHTML = '<div class="alert alert-danger">Código no encontrado en tu inventario ni en el Catálogo Maestro. Puedes crearlo como producto exclusivo.</div>';
            }
        } catch (err) {
            resultEl.innerHTML = `<div class="alert alert-danger">${escapeHtml(err.message)}</div>`;
            toastError(err.message);
        }
    });
}
