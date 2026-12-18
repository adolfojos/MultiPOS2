import { escapeHtml, formatUsdDecimal } from '../store.js';
import { toastError, toastSuccess } from './alerts.js';
import { closeModal, openViewModal } from './modal.js';

function statusBadgeHtml(pf) {
    if (!pf) return '<span class="badge badge-ok">Al día</span>';
    if (pf.status === 'OVERDUE') return `<span class="badge badge-danger">En mora (${pf.overdue_days}d)</span>`;
    if (pf.status === 'WITH_DEBT') return '<span class="badge badge-warn">Con deuda</span>';
    return '<span class="badge badge-ok">Al día</span>';
}

function classifyInitialQuery(raw) {
    const trimmed = (raw || '').trim();
    if (!trimmed) return { name: '', doc: '', phone: '' };
    if (/^(\+?58|0?4(12|14|16|24|26))[\s\-0-9]{6,}$/.test(trimmed)) {
        return { name: '', doc: '', phone: trimmed };
    }
    if (/^[VEJGPvejgp]?-?\s*[\d.\-]{5,}$/.test(trimmed)) {
        return { name: '', doc: trimmed, phone: '' };
    }
    return { name: trimmed, doc: '', phone: '' };
}

/**
 * Abre el modal de búsqueda bajo demanda + creación rápida de cliente para ventas a crédito.
 */
export function openCustomerPickerModal({
    api,
    initialQuery = '',
    startInCreateMode = false,
    cartTotalUsdCents = 0,
    onSelect,
}) {
    let mode = startInCreateMode ? 'create' : 'search';
    let currentQuery = (initialQuery || '').trim();
    let results = [];
    let totalMatches = 0;
    let loading = false;

    let root = null;

    async function runSearch(queryText) {
        currentQuery = (queryText || '').trim();
        loading = true;
        renderSearchView();

        try {
            const params = new URLSearchParams({ per_page: '20', page: '1' });
            if (currentQuery) params.set('q', currentQuery);
            const res = await api.request('GET', `/api/v1/customers?${params.toString()}`);
            results = res.data || [];
            totalMatches = res.meta?.total ?? results.length;
        } catch (err) {
            results = [];
            totalMatches = 0;
            toastError(err.message);
        } finally {
            loading = false;
            if (mode === 'search' && root && document.body.contains(root)) {
                renderSearchView();
            }
        }
    }

    function renderSearchView() {
        const listHtml = loading
            ? '<div class="cpm-state muted">Buscando clientes en tu comercio...</div>'
            : (results.length === 0
                ? `
                    <div class="cpm-state">
                        <div class="empty-tag-icon" aria-hidden="true">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                        </div>
                        <h4>${currentQuery ? `Sin coincidencias para "${escapeHtml(currentQuery)}"` : 'No hay clientes registrados'}</h4>
                        <p class="muted small">Puedes registrar al cliente ahora mismo y se asignará automáticamente a esta venta a crédito.</p>
                        <button type="button" id="cpm-empty-create" class="btn btn-primary">+ Crear nuevo cliente</button>
                    </div>
                `
                : `
                    <div class="cpm-meta-bar muted small">
                        <span>Mostrando ${results.length} de ${totalMatches} cliente(s)${totalMatches > results.length ? ' — escribe más detalles para afinar la búsqueda' : ''}</span>
                    </div>
                    <div class="cpm-list">
                        ${results.map((c) => {
                            const pf = c.portfolio;
                            const exceedsLimit = pf && pf.available_credit_usd_cents !== null && cartTotalUsdCents > pf.available_credit_usd_cents;
                            const hasDebt = pf && pf.balance.usd_cents > 0;
                            return `
                                <div class="cpm-item ${exceedsLimit ? 'cpm-item-warn' : ''}" data-pick-id="${escapeHtml(c.id)}" tabindex="0" role="button">
                                    <div class="cpm-item-main">
                                        <div class="row wrap" style="gap:6px;">
                                            <strong>${escapeHtml(c.full_name)}</strong>
                                            ${statusBadgeHtml(pf)}
                                        </div>
                                        <div class="muted small" style="margin-top:3px;">
                                            ${escapeHtml(c.document_id)}${c.whatsapp_phone ? ` · ${escapeHtml(c.whatsapp_phone)}` : ' · Sin WhatsApp'}
                                        </div>
                                        <div class="cpm-credit-meta small">
                                            <span>Deuda: <strong class="currency-num">${pf ? formatUsdDecimal(pf.balance.usd) : 'USD 0,00'}</strong></span>
                                            <span>·</span>
                                            <span>${pf && pf.credit_limit_usd !== null
                                                ? `Disponible: <strong class="currency-num ${exceedsLimit ? 'text-danger' : ''}">${formatUsdDecimal(pf.available_credit_usd)}</strong> (Límite ${formatUsdDecimal(pf.credit_limit_usd)})`
                                                : 'Sin tope de crédito'
                                            }</span>
                                        </div>
                                        ${exceedsLimit
                                            ? '<div class="small text-danger" style="margin-top:3px;">⚠ El monto actual del carrito excede su cupo disponible.</div>'
                                            : (hasDebt ? '' : '')
                                        }
                                    </div>
                                    <button type="button" class="btn btn-primary btn-sm cpm-pick-btn" data-pick-btn="${escapeHtml(c.id)}">Seleccionar</button>
                                </div>
                            `;
                        }).join('')}
                    </div>
                `);

        root.innerHTML = `
            <div class="cpm-toolbar">
                <form id="cpm-search-form" class="row" style="flex:1;gap:8px;">
                    <input type="search" id="cpm-search-input" class="input" placeholder="Buscar por nombre, cédula/RIF o teléfono..." value="${escapeHtml(currentQuery)}" autocomplete="off">
                    <button type="submit" class="btn btn-secondary">Buscar</button>
                </form>
                <button type="button" id="cpm-switch-create" class="btn btn-primary">+ Nuevo cliente</button>
            </div>
            <div class="cpm-body">${listHtml}</div>
        `;

        const inputEl = root.querySelector('#cpm-search-input');
        if (inputEl && !loading) {
            inputEl.focus();
            inputEl.setSelectionRange(inputEl.value.length, inputEl.value.length);
        }

        root.querySelector('#cpm-search-form')?.addEventListener('submit', (e) => {
            e.preventDefault();
            runSearch(inputEl?.value || '');
        });

        root.querySelector('#cpm-switch-create')?.addEventListener('click', () => {
            mode = 'create';
            renderCreateView();
        });

        root.querySelector('#cpm-empty-create')?.addEventListener('click', () => {
            mode = 'create';
            renderCreateView();
        });

        const selectCustomerById = (id) => {
            const picked = results.find((item) => item.id === id);
            if (!picked) return;
            closeModal();
            onSelect?.(picked);
        };

        root.querySelectorAll('[data-pick-id]').forEach((row) => {
            row.addEventListener('click', () => selectCustomerById(row.dataset.pickId));
            row.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    selectCustomerById(row.dataset.pickId);
                }
            });
        });

        root.querySelectorAll('[data-pick-btn]').forEach((btn) => {
            btn.addEventListener('click', (e) => {
                e.stopPropagation();
                selectCustomerById(btn.dataset.pickBtn);
            });
        });
    }

    function renderCreateView() {
        const pre = classifyInitialQuery(currentQuery);

        root.innerHTML = `
            <div class="row-between" style="margin-bottom:12px;">
                <div>
                    <h4 style="margin:0;">Crear cliente rápido</h4>
                    <p class="muted small" style="margin:2px 0 0;">Quedará guardado en Contactos y seleccionado automáticamente para esta venta a crédito.</p>
                </div>
                <button type="button" id="cpm-back-search" class="btn btn-secondary btn-sm">← Volver a búsqueda</button>
            </div>

            <form id="cpm-create-form" class="form-grid">
                <div class="field span-2">
                    <label for="cpm-new-name">Nombre completo / Razón social</label>
                    <input type="text" id="cpm-new-name" class="input" required maxlength="150" value="${escapeHtml(pre.name)}" placeholder="Ej. María Pérez">
                </div>
                <div class="field">
                    <label for="cpm-new-doc">Cédula o RIF</label>
                    <input type="text" id="cpm-new-doc" class="input" required maxlength="32" value="${escapeHtml(pre.doc)}" placeholder="V-18123456 o J-40123456-7">
                    <span class="muted small">Se normaliza automáticamente (V-, J-, E-, G-, P-).</span>
                </div>
                <div class="field">
                    <label for="cpm-new-phone">WhatsApp / Teléfono (opcional)</label>
                    <input type="text" id="cpm-new-phone" class="input" maxlength="24" value="${escapeHtml(pre.phone)}" placeholder="Ej. 04141234567">
                    <span class="muted small">Se guarda en formato internacional +58...</span>
                </div>
                <div class="field">
                    <label for="cpm-new-email">Correo electrónico (opcional)</label>
                    <input type="email" id="cpm-new-email" class="input" maxlength="180" placeholder="cliente@correo.com">
                </div>
                <div class="field">
                    <label for="cpm-new-limit">Límite de crédito USD (opcional)</label>
                    <input type="text" id="cpm-new-limit" class="input" placeholder="Ej. 100.00 (vacío = sin tope)">
                </div>
                <div id="cpm-create-error" class="alert alert-danger span-2 hidden"></div>
                <div class="row span-2" style="justify-content:flex-end;margin-top:4px;">
                    <button type="button" id="cpm-cancel-create" class="btn btn-ghost">Cancelar</button>
                    <button type="submit" id="cpm-save-create" class="btn btn-primary">Guardar y seleccionar</button>
                </div>
            </form>
        `;

        const nameInput = root.querySelector('#cpm-new-name');
        const docInput = root.querySelector('#cpm-new-doc');
        (pre.name ? docInput : nameInput)?.focus();

        const goBack = () => {
            mode = 'search';
            runSearch(currentQuery);
        };

        root.querySelector('#cpm-back-search')?.addEventListener('click', goBack);
        root.querySelector('#cpm-cancel-create')?.addEventListener('click', goBack);

        root.querySelector('#cpm-create-form')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            const errBox = root.querySelector('#cpm-create-error');
            const submitBtn = root.querySelector('#cpm-save-create');
            errBox.classList.add('hidden');

            const fullName = root.querySelector('#cpm-new-name').value.trim();
            const docId = root.querySelector('#cpm-new-doc').value.trim();
            const phone = root.querySelector('#cpm-new-phone').value.trim();
            const email = root.querySelector('#cpm-new-email').value.trim();
            const limitUsd = root.querySelector('#cpm-new-limit').value.trim();

            submitBtn.disabled = true;
            submitBtn.textContent = 'Guardando...';

            try {
                const res = await api.request('POST', '/api/v1/customers', {
                    full_name: fullName,
                    document_id: docId,
                    whatsapp_phone: phone || null,
                    email: email || null,
                    credit_limit_usd: limitUsd || null,
                });
                const created = res.data;
                toastSuccess(`Cliente "${created.full_name}" registrado y asignado a la venta.`);
                closeModal();
                onSelect?.(created);
            } catch (err) {
                errBox.textContent = err.message;
                errBox.classList.remove('hidden');
                submitBtn.disabled = false;
                submitBtn.textContent = 'Guardar y seleccionar';
            }
        });
    }

    openViewModal({
        title: 'Seleccionar cliente para crédito',
        subtitle: 'Busca clientes registrados de tu comercio o crea uno nuevo sin perder la venta en curso.',
        size: 'lg',
        bodyHtml: '<div id="cpm-root"></div>',
        onMount: (backdrop) => {
            root = backdrop.querySelector('#cpm-root');
            if (!root) return;
            if (mode === 'create') {
                renderCreateView();
            } else {
                runSearch(currentQuery);
            }
        },
    });
}
