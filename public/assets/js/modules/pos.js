import { escapeHtml, formatUsdCents, formatUsdDecimal, formatVesCents, store } from '../store.js';
import { confirmAction, toastError, toastInfo, toastSuccess, toastWarning } from '../ui/alerts.js';
import { openCustomerPickerModal } from '../ui/customer-picker-modal.js';
import { createProductCard } from '../ui/product-card.js';

export function createPosModule(api, navigate) {
    const searchInput = document.getElementById('pos-search-input');
    const scannerBadge = document.getElementById('scanner-status-badge');
    const scannerText = document.getElementById('scanner-status-text');
    const catalogArea = document.getElementById('pos-catalog-area');
    const accountEmpty = document.getElementById('account-empty');
    const accountActive = document.getElementById('account-active');
    const accountItemsList = document.getElementById('account-items-list');
    const accountItemsCount = document.getElementById('account-items-count');
    const newAccountBtn = document.getElementById('new-account-btn');
    const closeAccountBtn = document.getElementById('close-account-btn');
    const cartTotalUsd = document.getElementById('cart-total-usd');
    const cartTotalVes = document.getElementById('cart-total-ves');
    const paymentMethod = document.getElementById('pos-payment-method');
    const paymentRef = document.getElementById('pos-payment-ref');
    const creditCustomerSection = document.getElementById('pos-credit-customer-section');
    const creditSearchBox = document.getElementById('pos-credit-search-box');
    const creditQueryInput = document.getElementById('pos-credit-customer-query');
    const creditSearchBtn = document.getElementById('pos-credit-search-btn');
    const creditQuickCreateBtn = document.getElementById('pos-credit-quick-create-btn');
    const creditSelectedBox = document.getElementById('pos-credit-selected-box');
    const creditDueWrap = document.getElementById('pos-credit-due-wrap');
    const creditDueDateInput = document.getElementById('pos-credit-due-date');
    const checkoutBtn = document.getElementById('checkout-btn');
    const feedbackEl = document.getElementById('pos-feedback');
    const posModeBtn = document.getElementById('pos-mode-toggle');
    const workspaceGrid = document.getElementById('workspace-grid');
    const optShowVes = document.getElementById('opt-show-ves');
    const optHideOos = document.getElementById('opt-hide-oos');

    let selectedCustomer = null;

    function applyPosModeUi() {
        const isPosView = store.activeRoute === '/ventas/vender';
        const active = isPosView && store.posMode;
        workspaceGrid.classList.toggle('pos-mode-active', active);
        posModeBtn.classList.toggle('active', store.posMode);
        posModeBtn.setAttribute('aria-checked', store.posMode ? 'true' : 'false');
    }

    function flashScanner(label = 'Código leído') {
        scannerBadge.classList.add('scanning');
        scannerText.textContent = label;
        setTimeout(() => {
            scannerBadge.classList.remove('scanning');
            scannerText.textContent = 'Escáner listo';
        }, 900);
    }

    function openAccount(focusSearch = false) {
        if (!store.accountOpen) {
            store.accountOpen = true;
            renderAccountPanel();
        }
        if (focusSearch) {
            searchInput.focus();
        }
    }

    async function closeAccount() {
        if (store.cart.length > 0) {
            const confirmed = await confirmAction({
                title: '¿Descartar cuenta activa?',
                text: `Se quitarán ${store.cart.length} producto(s) del carrito sin registrar la venta.`,
                confirmText: 'Descartar cuenta',
                variant: 'danger',
            });
            if (!confirmed) return;
        }
        store.accountOpen = false;
        store.cart = [];
        selectedCustomer = null;
        paymentRef.value = '';
        if (creditQueryInput) creditQueryInput.value = '';
        if (creditDueDateInput) creditDueDateInput.value = '';
        feedbackEl.classList.add('hidden');
        renderAccountPanel();
        renderCatalog();
    }

    function addProductToAccount(product) {
        if (product.stock_quantity <= 0) {
            toastWarning(`Sin stock disponible para "${product.name}".`);
            return;
        }

        // Apertura automatica de la cuenta al tocar o escanear un producto
        if (!store.accountOpen) {
            store.accountOpen = true;
        }

        const existing = store.cart.find((entry) => entry.product.id === product.id);
        if (existing) {
            if (existing.quantity < product.stock_quantity) {
                existing.quantity += 1;
            } else {
                toastWarning(`Stock máximo alcanzado (${product.stock_quantity}) para "${product.name}".`);
            }
        } else {
            store.cart.push({ product, quantity: 1 });
        }

        feedbackEl.classList.add('hidden');
        renderAccountPanel();
        renderCatalog();
    }

    function renderAccountPanel() {
        if (!store.accountOpen) {
            accountEmpty.classList.remove('hidden');
            accountActive.classList.add('hidden');
            return;
        }

        accountEmpty.classList.add('hidden');
        accountActive.classList.remove('hidden');

        const totalQty = store.cart.reduce((sum, i) => sum + i.quantity, 0);
        accountItemsCount.textContent = `${totalQty} ${totalQty === 1 ? 'ítem' : 'ítems'}`;

        if (store.cart.length === 0) {
            accountItemsList.innerHTML = '<div class="account-placeholder">Cuenta abierta. Toca un producto del catálogo o escanea un código de barras para agregarlo.</div>';
            cartTotalUsd.textContent = formatUsdCents(0);
            cartTotalVes.textContent = formatVesCents(0);
            checkoutBtn.disabled = true;
            return;
        }

        checkoutBtn.disabled = false;
        let totalUsdCents = 0;
        let totalVesCents = 0;
        accountItemsList.innerHTML = '';

        store.cart.forEach((entry, idx) => {
            const lineUsd = entry.product.sale_price.usd_cents * entry.quantity;
            const lineVes = entry.product.sale_price.ves_cents * entry.quantity;
            totalUsdCents += lineUsd;
            totalVesCents += lineVes;

            const card = document.createElement('div');
            card.className = 'cart-item';
            card.innerHTML = `
                <div class="cart-item-top">
                    <div>
                        <div class="cart-item-name">${escapeHtml(entry.product.name)}</div>
                        <div class="muted small">${escapeHtml(entry.product.local_sku)} · ${formatUsdCents(entry.product.sale_price.usd_cents)}</div>
                    </div>
                    <button type="button" class="btn btn-ghost btn-sm" data-remove="${idx}" title="Quitar">×</button>
                </div>
                <div class="cart-item-bottom">
                    <div class="qty-stepper">
                        <button type="button" class="qty-btn" data-dec="${idx}">−</button>
                        <span class="qty-val">${entry.quantity}</span>
                        <button type="button" class="qty-btn" data-inc="${idx}">+</button>
                    </div>
                    <div style="text-align:right;">
                        <strong>${formatUsdCents(lineUsd)}</strong>
                        ${store.posPrefs.showVes ? `<div class="muted small">${formatVesCents(lineVes)}</div>` : ''}
                    </div>
                </div>
            `;

            card.querySelector('[data-remove]').addEventListener('click', () => {
                store.cart.splice(idx, 1);
                renderAccountPanel();
                renderCatalog();
            });
            card.querySelector('[data-dec]').addEventListener('click', () => {
                if (entry.quantity > 1) {
                    entry.quantity -= 1;
                } else {
                    store.cart.splice(idx, 1);
                }
                renderAccountPanel();
                renderCatalog();
            });
            card.querySelector('[data-inc]').addEventListener('click', () => {
                if (entry.quantity < entry.product.stock_quantity) {
                    entry.quantity += 1;
                    renderAccountPanel();
                    renderCatalog();
                } else {
                    toastWarning(`Stock máximo (${entry.product.stock_quantity}) alcanzado.`);
                }
            });

            accountItemsList.appendChild(card);
        });

        cartTotalUsd.textContent = formatUsdCents(totalUsdCents);
        cartTotalVes.textContent = formatVesCents(totalVesCents);
        renderCreditCustomerSection();
    }

    function renderCatalog() {
        const products = store.posPrefs.hideOos
            ? store.posCatalog.filter((p) => p.stock_quantity > 0)
            : store.posCatalog;

        if (products.length === 0) {
            const hasSearch = searchInput.value.trim() !== '';
            catalogArea.innerHTML = `
                <div class="pos-empty-card">
                    <div class="empty-tag-icon" aria-hidden="true">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/></svg>
                    </div>
                    <h3>${hasSearch ? 'No se encontraron productos' : 'Aún no hay productos para vender'}</h3>
                    <p>${hasSearch ? 'Prueba con otro nombre, SKU o escanea un código de barras registrado.' : 'Crea tus productos en Catálogo y aparecen aquí con su precio.'}</p>
                    <button type="button" id="empty-go-catalog-btn" class="btn btn-secondary">Ir a Catálogo</button>
                </div>
            `;
            document.getElementById('empty-go-catalog-btn')?.addEventListener('click', () => navigate('/catalogo'));
            return;
        }

        const grid = document.createElement('div');
        grid.className = 'pos-product-grid';

        const qtyById = new Map(store.cart.map((entry) => [entry.product.id, entry.quantity]));

        for (const p of products) {
            const card = createProductCard(p, {
                mode: 'pos',
                showVes: store.posPrefs.showVes,
                cartQuantity: qtyById.get(p.id) || 0,
                onSelect: (product) => addProductToAccount(product),
            });
            grid.appendChild(card);
        }

        catalogArea.innerHTML = '';
        catalogArea.appendChild(grid);
    }

    async function loadCatalog(query = '') {
        if (!store.tenant) return;
        const suffix = query ? `?q=${encodeURIComponent(query)}` : '';
        const res = await api.request('GET', `/api/v1/sales/pos-catalog${suffix}`);
        store.posCatalog = res.data || [];
        renderCatalog();
    }

    function getCartTotalUsdCents() {
        return store.cart.reduce((sum, i) => sum + i.product.sale_price.usd_cents * i.quantity, 0);
    }

    function openPickerModal({ initialQuery = '', startInCreateMode = false } = {}) {
        openCustomerPickerModal({
            api,
            initialQuery,
            startInCreateMode,
            cartTotalUsdCents: getCartTotalUsdCents(),
            onSelect: (customer) => {
                selectedCustomer = customer;
                if (creditQueryInput) creditQueryInput.value = '';
                renderCreditCustomerSection();
            },
        });
    }

    function renderCreditCustomerSection() {
        if (!creditCustomerSection) return;
        const isCredit = paymentMethod.value === 'CREDIT';
        const shouldShow = isCredit || selectedCustomer !== null;

        creditCustomerSection.classList.toggle('hidden', !shouldShow);
        if (!shouldShow) return;

        creditDueWrap?.classList.toggle('hidden', !isCredit);

        if (!selectedCustomer) {
            creditSearchBox?.classList.remove('hidden');
            creditSelectedBox?.classList.add('hidden');
            if (creditSelectedBox) creditSelectedBox.innerHTML = '';
            return;
        }

        creditSearchBox?.classList.add('hidden');
        creditSelectedBox?.classList.remove('hidden');

        const c = selectedCustomer;
        const pf = c.portfolio || null;
        const totalUsdCents = getCartTotalUsdCents();
        const exceedsLimit = isCredit && pf && pf.available_credit_usd_cents !== null && totalUsdCents > pf.available_credit_usd_cents;

        const parts = [];
        if (pf) {
            parts.push(`Deuda: ${formatUsdDecimal(pf.balance.usd)}`);
            if (pf.credit_limit_usd !== null) {
                parts.push(`Disp.: ${formatUsdDecimal(pf.available_credit_usd)}`);
            }
            if (pf.status === 'OVERDUE') {
                parts.push(`En mora (${pf.overdue_days}d)`);
            }
        }

        creditSelectedBox.innerHTML = `
            <div class="selected-customer-card ${exceedsLimit ? 'is-exceeded' : ''}">
                <div class="row-between" style="align-items:flex-start;gap:8px;">
                    <div style="min-width:0;">
                        <div class="selected-customer-name">${escapeHtml(c.full_name)}</div>
                        <div class="muted small">${escapeHtml(c.document_id)}${c.whatsapp_phone ? ` · ${escapeHtml(c.whatsapp_phone)}` : ''}</div>
                    </div>
                    <div class="row" style="gap:4px;flex-shrink:0;">
                        <button type="button" id="pos-change-customer-btn" class="btn btn-secondary btn-sm">Cambiar</button>
                        <button type="button" id="pos-clear-customer-btn" class="btn btn-ghost btn-sm" title="Quitar cliente">×</button>
                    </div>
                </div>
                ${parts.length > 0 ? `
                    <div class="small" style="margin-top:6px;color:${exceedsLimit ? 'var(--danger)' : (pf?.status === 'OVERDUE' ? 'var(--warn)' : 'var(--text-secondary)')};font-weight:${exceedsLimit ? '600' : '400'};">
                        ${exceedsLimit ? '⚠ Supera límite de crédito · ' : ''}${escapeHtml(parts.join(' · '))}
                    </div>
                ` : ''}
            </div>
        `;

        document.getElementById('pos-change-customer-btn')?.addEventListener('click', () => {
            openPickerModal({ initialQuery: '' });
        });
        document.getElementById('pos-clear-customer-btn')?.addEventListener('click', () => {
            selectedCustomer = null;
            renderCreditCustomerSection();
            if (paymentMethod.value === 'CREDIT') {
                creditQueryInput?.focus();
            }
        });
    }

    async function resolvePendingCustomerFromContacts() {
        if (!store.pendingPosCustomerId || !store.tenant) return;
        const targetId = store.pendingPosCustomerId;
        store.pendingPosCustomerId = null;
        try {
            const res = await api.request('GET', `/api/v1/customers/${encodeURIComponent(targetId)}`);
            if (res.data?.customer) {
                selectedCustomer = res.data.customer;
                paymentMethod.value = 'CREDIT';
                openAccount(true);
                renderCreditCustomerSection();
            }
        } catch (err) {
            toastError(err.message);
        }
    }

    async function handleBarcodeOrSearchSubmit(rawCode) {
        const code = rawCode.trim();
        if (!code) return;

        // 1. Coincidencia exacta local por SKU o barcode
        const localDirect = store.posCatalog.find(
            (p) => (p.barcode && p.barcode === code) || p.local_sku.toLowerCase() === code.toLowerCase()
        );
        if (localDirect) {
            flashScanner('Agregado');
            addProductToAccount(localDirect);
            searchInput.value = '';
            await loadCatalog('');
            return;
        }

        // 2. Si parece codigo de barras EAN/UPC (8-14 digitos), consultar endpoint de escaneo
        if (/^\d{8,14}$/.test(code)) {
            flashScanner('Escaneando...');
            try {
                const res = await api.request('GET', `/api/v1/inventory/scan/${encodeURIComponent(code)}`);
                const d = res.data;
                if (d.match_type === 'LOCAL_INVENTORY' && d.local_product) {
                    addProductToAccount(d.local_product);
                    searchInput.value = '';
                    await loadCatalog('');
                    return;
                }
                if (d.match_type === 'MASTER_CATALOG_CANDIDATE' && d.master_candidate) {
                    toastInfo(`"${d.master_candidate.name}" está en el Catálogo Maestro. Adóptalo en Catálogo.`);
                    return;
                }
                toastWarning(`Código ${code} no encontrado en tu inventario.`);
            } catch (err) {
                toastError(err.message);
            }
            return;
        }

        // 3. Si solo hay 1 resultado filtrado, agregarlo con Enter
        if (store.posCatalog.length === 1) {
            addProductToAccount(store.posCatalog[0]);
            searchInput.value = '';
            await loadCatalog('');
        }
    }

    // Eventos de barra de busqueda / escaner
    let searchTimer = null;
    searchInput.addEventListener('input', () => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => {
            loadCatalog(searchInput.value.trim());
        }, 160);
    });

    searchInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            handleBarcodeOrSearchSubmit(searchInput.value);
        }
    });

    // Escucha global de lector de codigo de barras HID (lectura rapida sin foco en input)
    let hidBuffer = '';
    let hidLastTime = 0;

    document.addEventListener('keydown', (e) => {
        if (store.activeRoute !== '/ventas/vender' || !store.tenant) return;
        const tag = (document.activeElement?.tagName || '').toLowerCase();
        const isTyping = ['input', 'textarea', 'select'].includes(tag);

        if (isTyping) return;

        // Atajo global [N] -> + Nueva cuenta
        if ((e.key === 'n' || e.key === 'N') && !e.ctrlKey && !e.metaKey && !e.altKey && hidBuffer.length === 0) {
            e.preventDefault();
            openAccount(true);
            toastInfo('Nueva cuenta abierta');
            return;
        }

        const now = Date.now();
        if (now - hidLastTime > 120) {
            hidBuffer = '';
        }
        hidLastTime = now;

        if (e.key === 'Enter' && hidBuffer.length >= 6) {
            e.preventDefault();
            const scanned = hidBuffer;
            hidBuffer = '';
            handleBarcodeOrSearchSubmit(scanned);
            return;
        }

        if (e.key.length === 1 && /^[0-9a-zA-Z\-]$/.test(e.key)) {
            hidBuffer += e.key;
        }
    });

    // Botones de cuenta y Modo POS
    newAccountBtn.addEventListener('click', () => openAccount(true));
    closeAccountBtn.addEventListener('click', closeAccount);
    paymentMethod.addEventListener('change', () => {
        renderCreditCustomerSection();
        if (paymentMethod.value === 'CREDIT' && !selectedCustomer) {
            creditQueryInput?.focus();
        }
    });

    creditSearchBtn?.addEventListener('click', () => {
        openPickerModal({ initialQuery: creditQueryInput?.value || '' });
    });

    creditQuickCreateBtn?.addEventListener('click', () => {
        openPickerModal({ initialQuery: creditQueryInput?.value || '', startInCreateMode: true });
    });

    creditQueryInput?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            openPickerModal({ initialQuery: creditQueryInput.value });
        }
    });

    posModeBtn.addEventListener('click', () => {
        store.posMode = !store.posMode;
        localStorage.setItem('multipos2_pos_mode', store.posMode ? '1' : '0');
        applyPosModeUi();
        toastInfo(store.posMode ? 'Modo POS táctil activado' : 'Modo estándar activado');
    });

    // Preferencias rapidas de vista POS
    optShowVes.checked = store.posPrefs.showVes;
    optHideOos.checked = store.posPrefs.hideOos;

    optShowVes.addEventListener('change', () => {
        store.posPrefs.showVes = optShowVes.checked;
        localStorage.setItem('multipos2_show_ves', optShowVes.checked ? '1' : '0');
        renderCatalog();
        renderAccountPanel();
    });

    optHideOos.addEventListener('change', () => {
        store.posPrefs.hideOos = optHideOos.checked;
        localStorage.setItem('multipos2_hide_oos', optHideOos.checked ? '1' : '0');
        renderCatalog();
    });

    // Cobro de cuenta
    checkoutBtn.addEventListener('click', async () => {
        if (store.cart.length === 0) return;
        feedbackEl.classList.add('hidden');

        const method = paymentMethod.value;
        const isCredit = method === 'CREDIT';
        const isVesMethod = ['CASH_VES', 'PAGO_MOVIL', 'POS_CARD', 'BANK_TRANSFER'].includes(method);
        const totalUsdCents = getCartTotalUsdCents();
        const totalVesCents = store.cart.reduce((sum, i) => sum + i.product.sale_price.ves_cents * i.quantity, 0);

        if (isCredit && !selectedCustomer) {
            toastWarning('Debes buscar y seleccionar un cliente para registrar una venta a crédito.');
            renderCreditCustomerSection();
            creditQueryInput?.focus();
            return;
        }

        if (isCredit && selectedCustomer?.portfolio && selectedCustomer.portfolio.available_credit_usd_cents !== null && totalUsdCents > selectedCustomer.portfolio.available_credit_usd_cents) {
            toastError(`El monto (${formatUsdCents(totalUsdCents)}) supera el crédito disponible del cliente (${formatUsdDecimal(selectedCustomer.portfolio.available_credit_usd)}).`);
            return;
        }

        checkoutBtn.disabled = true;
        checkoutBtn.textContent = 'Procesando...';

        try {
            const payload = {
                customer_id: selectedCustomer ? selectedCustomer.id : null,
                items: store.cart.map((i) => ({ tenant_product_id: i.product.id, quantity: i.quantity })),
                payments: [{
                    method,
                    currency: isVesMethod ? 'VES' : 'USD',
                    amount: isVesMethod ? (totalVesCents / 100).toFixed(2) : (totalUsdCents / 100).toFixed(2),
                    reference: paymentRef.value.trim() || null,
                }],
            };

            if (isCredit && creditDueDateInput?.value) {
                payload.credit_due_date = `${creditDueDateInput.value}T23:59:59+00:00`;
            }

            const res = await api.request('POST', '/api/v1/sales', payload);

            const sale = res.data.sale;
            store.cart = [];
            selectedCustomer = null;
            paymentRef.value = '';
            if (creditQueryInput) creditQueryInput.value = '';
            if (creditDueDateInput) creditDueDateInput.value = '';
            renderAccountPanel();
            renderCreditCustomerSection();
            await loadCatalog(searchInput.value.trim());

            feedbackEl.className = 'alert alert-ok';
            feedbackEl.innerHTML = `
                <div class="row-between">
                    <span>Venta <strong>${escapeHtml(sale.invoice_number)}</strong> cobrada.</span>
                    <button type="button" class="btn btn-primary btn-sm" id="print-last-ticket">Imprimir ticket</button>
                </div>
            `;
            feedbackEl.classList.remove('hidden');
            document.getElementById('print-last-ticket')?.addEventListener('click', () => api.openTicket(sale.id, 'html'));
            toastSuccess(`Venta ${sale.invoice_number} registrada`);
        } catch (err) {
            feedbackEl.className = 'alert alert-danger';
            feedbackEl.textContent = err.message;
            feedbackEl.classList.remove('hidden');
            toastError(err.message);
        } finally {
            checkoutBtn.textContent = 'Cobrar cuenta';
            checkoutBtn.disabled = store.cart.length === 0;
        }
    });

    return {
        async mount() {
            applyPosModeUi();
            renderAccountPanel();
            renderCreditCustomerSection();
            await Promise.all([loadCatalog(searchInput.value.trim()), resolvePendingCustomerFromContacts()]);
        },
        refreshCatalog: () => loadCatalog(searchInput.value.trim()),
        applyPosModeUi,
        openAccount,
    };
}
