import { escapeHtml, formatUnitLabel, formatUsdCents, formatVesCents } from '../store.js';

function resolveCategoryVisual(category = '', name = '') {
    const text = `${category} ${name}`.toLowerCase();

    if (/l[aá]cteo|queso|leche|yogurt|mantequilla|charcuter/.test(text)) {
        return {
            tone: 'dairy',
            label: 'Lácteos',
            svg: '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 10.5 13 4l8 5.5v7.5a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-6.5Z"/><path d="M3 10.5h18"/><circle cx="9" cy="14.5" r="1.2"/><circle cx="15" cy="15.5" r="1.5"/></svg>',
        };
    }

    if (/bebida|refresco|agua|jugo|aceite|licor|vino|cerveza|litro/.test(text)) {
        return {
            tone: 'beverage',
            label: 'Bebidas',
            svg: '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M10 2h4"/><path d="M10 2v4l-3 3.5V20a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2V9.5L14 6V2"/><path d="M7 13h10"/></svg>',
        };
    }

    if (/caf[eé]|pan|galleta|dulce|reposter|cacao|chocolate/.test(text)) {
        return {
            tone: 'bakery',
            label: 'Café / Panadería',
            svg: '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M17 8h1a4 4 0 1 1 0 8h-1"/><path d="M3 8h14v9a4 4 0 0 1-4 4H7a4 4 0 0 1-4-4Z"/><line x1="6" y1="2" x2="6" y2="4"/><line x1="10" y1="2" x2="10" y2="4"/><line x1="14" y1="2" x2="14" y2="4"/></svg>',
        };
    }

    if (/limpieza|higiene|jab[oó]n|cloro|detergente|aseo/.test(text)) {
        return {
            tone: 'cleaning',
            label: 'Limpieza',
            svg: '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v3"/><path d="M18.36 5.64 16.24 7.76"/><path d="M5.64 5.64 7.76 7.76"/><path d="M9 11h6l1 10H8l1-10Z"/><path d="M10 11V8a2 2 0 0 1 4 0v3"/></svg>',
        };
    }

    if (/ferreter|herramienta|taladro|tornillo|pintura|construcci/.test(text)) {
        return {
            tone: 'hardware',
            label: 'Ferretería',
            svg: '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76Z"/></svg>',
        };
    }

    if (/electr[oó]n|tecnolog|celular|cable|cargador|repuesto|servicio/.test(text)) {
        return {
            tone: 'tech',
            label: 'Tecnología',
            svg: '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="4" width="16" height="16" rx="2"/><rect x="9" y="9" width="6" height="6"/><path d="M9 1v3M15 1v3M9 20v3M15 20v3M20 9h3M20 14h3M1 9h3M1 14h3"/></svg>',
        };
    }

    if (/v[ií]vere|harina|arroz|pasta|grano|alimento|mercado|despensa/.test(text)) {
        return {
            tone: 'grocery',
            label: 'Víveres',
            svg: '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/></svg>',
        };
    }

    return {
        tone: 'default',
        label: 'Producto',
        svg: '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/></svg>',
    };
}

function buildDescription(product) {
    if (product.description && product.description.trim() !== '') {
        return product.description.trim();
    }
    if (product.short_description && product.short_description.trim() !== '') {
        return product.short_description.trim();
    }
    const parts = [];
    if (product.brand) parts.push(`Marca ${product.brand}`);
    const unit = formatUnitLabel(product.unit_of_measure, product.unit_label);
    if (unit) parts.push(`Presentación por ${unit}`);
    return parts.join(' · ');
}

function bindImageFallback(card) {
    const img = card.querySelector('.pcard-img');
    const fallback = card.querySelector('.pcard-fallback');
    if (!img || !fallback) return;

    img.addEventListener('error', () => {
        img.classList.add('hidden');
        fallback.classList.remove('hidden');
    });
}

/**
 * Crea la tarjeta estandarizada de producto (4 bloques claros: cabecera, visual/título, precio, pie).
 * Soporta modo 'pos' (click para agregar a cuenta) y modo 'catalog' (gestión con botón Editar).
 */
export function createProductCard(product, options = {}) {
    const {
        mode = 'pos',
        showVes = true,
        cartQuantity = 0,
        canEdit = false,
        onSelect = null,
        onEdit = null,
    } = options;

    const outOfStock = product.stock_quantity <= 0;
    const isLow = !outOfStock && Boolean(product.low_stock);
    const stockState = outOfStock ? 'out' : (isLow ? 'low' : 'ok');
    const stockLabel = outOfStock
        ? 'Agotado'
        : (isLow ? `Bajo · ${product.stock_quantity}` : `${product.stock_quantity} disp.`);

    const unitLabel = formatUnitLabel(product.unit_of_measure, product.unit_label);
    const categoryLabel = product.category || 'General';
    const locationLabel = product.storage_location || (product.is_custom_product ? 'Producto local' : 'Catálogo maestro');
    const description = buildDescription(product);
    const visual = resolveCategoryVisual(product.category || '', product.name || '');
    const hasImage = Boolean(product.image_url && product.image_url.trim() !== '');

    const card = document.createElement(mode === 'pos' ? 'button' : 'article');
    if (mode === 'pos') {
        card.type = 'button';
    }
    card.className = `product-card ${outOfStock ? 'out-of-stock' : ''} ${isLow ? 'is-low-stock' : ''} ${cartQuantity > 0 ? 'in-cart' : ''} mode-${mode}`;

    const availabilityText = outOfStock
        ? 'Sin existencias'
        : (isLow ? 'Reponer pronto' : 'Disponible');

    card.innerHTML = `
        <!-- 1. Cabecera: SKU + Stock -->
        <div class="pcard-header">
            <div class="pcard-sku-wrap">
                <span class="pcard-sku" title="SKU: ${escapeHtml(product.local_sku)}">${escapeHtml(product.local_sku)}</span>
                ${cartQuantity > 0 ? `<span class="pcard-cart-pill">×${cartQuantity}</span>` : ''}
            </div>
            <span class="pcard-stock stock-${stockState}">${escapeHtml(stockLabel)}</span>
        </div>

        <!-- 2. Zona visual y título -->
        <div class="pcard-body">
            <div class="pcard-media tone-${visual.tone}" aria-hidden="true">
                ${hasImage ? `<img class="pcard-img" src="${escapeHtml(product.image_url)}" alt="${escapeHtml(product.name)}" loading="lazy">` : ''}
                <div class="pcard-fallback ${hasImage ? 'hidden' : ''}">
                    ${visual.svg}
                </div>
            </div>
            <div class="pcard-copy">
                <div class="pcard-title">${escapeHtml(product.name)}</div>
                ${description ? `<p class="pcard-desc">${escapeHtml(description)}</p>` : ''}
            </div>
        </div>

        <!-- 3. Bloque de precio unificado USD / Bs. -->
        <div class="pcard-pricing">
            <div class="pcard-price-main">
                <span class="price-usd currency-num">${formatUsdCents(product.sale_price.usd_cents)}</span>
                <span class="pcard-price-unit">/ ${escapeHtml(unitLabel)}</span>
            </div>
            ${showVes
                ? `<div class="price-ves currency-num">${formatVesCents(product.sale_price.ves_cents)}</div>`
                : '<div class="price-ves muted small">Referencia USD</div>'
            }
        </div>

        <!-- 4. Pie de tarjeta: Etiquetas clave y acción -->
        <div class="pcard-footer">
            <div class="pcard-tags">
                <span class="pcard-tag tag-category">${escapeHtml(categoryLabel)}</span>
                <span class="pcard-tag tag-unit">${escapeHtml(unitLabel)}</span>
                <span class="pcard-tag tag-location">${escapeHtml(locationLabel)}</span>
            </div>
            <div class="pcard-action-row">
                <span class="pcard-availability state-${stockState}">
                    <span class="pcard-dot" aria-hidden="true"></span>
                    ${escapeHtml(availabilityText)}
                </span>
                ${mode === 'pos'
                    ? `<span class="pcard-cta ${outOfStock ? 'disabled' : ''}">${outOfStock ? 'Agotado' : '+ Agregar'}</span>`
                    : (canEdit ? `<button type="button" class="btn btn-secondary btn-sm pcard-edit-btn">Editar</button>` : '')
                }
            </div>
        </div>
    `;

    bindImageFallback(card);

    if (mode === 'pos' && typeof onSelect === 'function') {
        card.addEventListener('click', () => onSelect(product));
    }

    if (mode === 'catalog' && canEdit && typeof onEdit === 'function') {
        card.querySelector('.pcard-edit-btn')?.addEventListener('click', (e) => {
            e.stopPropagation();
            onEdit(product);
        });
    }

    return card;
}
