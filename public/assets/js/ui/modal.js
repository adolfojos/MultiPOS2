import { escapeHtml } from '../store.js';

let activeModalCleanup = null;

export function closeModal() {
    if (typeof activeModalCleanup === 'function') {
        activeModalCleanup();
        activeModalCleanup = null;
    }
}

function getModalRoot() {
    let root = document.getElementById('modal-root');
    if (!root) {
        root = document.createElement('div');
        root.id = 'modal-root';
        document.body.appendChild(root);
    }
    return root;
}

/**
 * Abre un modal reutilizable con formulario, manejo de carga y errores inline.
 */
export function openFormModal({
    title,
    subtitle = '',
    size = 'md',
    bodyHtml,
    submitText = 'Guardar',
    cancelText = 'Cancelar',
    closeOnBackdrop = true,
    onMount = null,
    onSubmit,
}) {
    closeModal();
    const root = getModalRoot();
    const sizeClass = ['sm', 'md', 'lg', 'xl'].includes(size) ? `mp-modal-${size}` : 'mp-modal-md';
    const formId = `mp-modal-form-${Date.now()}`;

    const backdrop = document.createElement('div');
    backdrop.className = 'mp-modal-backdrop';
    backdrop.innerHTML = `
        <div class="mp-modal-dialog ${sizeClass}" role="dialog" aria-modal="true" aria-labelledby="${formId}-title">
            <div class="mp-modal-header">
                <div>
                    <h3 id="${formId}-title" class="mp-modal-title">${escapeHtml(title)}</h3>
                    ${subtitle ? `<p class="mp-modal-subtitle">${escapeHtml(subtitle)}</p>` : ''}
                </div>
                <button type="button" class="mp-modal-close" data-modal-close aria-label="Cerrar">×</button>
            </div>
            <form id="${formId}" class="mp-modal-body" novalidate>
                <div class="alert alert-danger mp-modal-error hidden" data-modal-error></div>
                ${bodyHtml}
            </form>
            <div class="mp-modal-footer">
                <button type="button" class="btn btn-ghost" data-modal-close>${escapeHtml(cancelText)}</button>
                <button type="submit" form="${formId}" class="btn btn-primary" data-modal-submit>${escapeHtml(submitText)}</button>
            </div>
        </div>
    `;

    root.appendChild(backdrop);

    const form = backdrop.querySelector(`#${formId}`);
    const errorBox = backdrop.querySelector('[data-modal-error]');
    const submitBtn = backdrop.querySelector('[data-modal-submit]');

    function handleKeyDown(e) {
        if (e.key === 'Escape') {
            e.preventDefault();
            closeModal();
        }
    }

    document.addEventListener('keydown', handleKeyDown);

    activeModalCleanup = () => {
        document.removeEventListener('keydown', handleKeyDown);
        backdrop.remove();
    };

    backdrop.querySelectorAll('[data-modal-close]').forEach((btn) => {
        btn.addEventListener('click', closeModal);
    });

    if (closeOnBackdrop) {
        backdrop.addEventListener('click', (e) => {
            if (e.target === backdrop) {
                closeModal();
            }
        });
    }

    if (typeof onMount === 'function') {
        onMount(backdrop, form);
    }

    const firstInput = form.querySelector('input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled])');
    if (firstInput) {
        setTimeout(() => firstInput.focus(), 30);
    }

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        errorBox.classList.add('hidden');
        errorBox.textContent = '';

        if (!form.checkValidity()) {
            form.reportValidity();
            return;
        }

        const originalLabel = submitBtn.textContent;
        submitBtn.disabled = true;
        submitBtn.textContent = 'Guardando...';

        try {
            const shouldClose = await onSubmit(form, backdrop);
            if (shouldClose !== false) {
                closeModal();
            }
        } catch (err) {
            errorBox.textContent = err?.message || 'Ocurrió un error al procesar la solicitud.';
            errorBox.classList.remove('hidden');
            form.scrollTop = 0;
        } finally {
            if (document.body.contains(submitBtn)) {
                submitBtn.disabled = false;
                submitBtn.textContent = originalLabel;
            }
        }
    });
}

/**
 * Abre un modal reutilizable de solo lectura / detalle.
 */
export function openViewModal({
    title,
    subtitle = '',
    size = 'md',
    bodyHtml,
    footerHtml = '',
    onMount = null,
}) {
    closeModal();
    const root = getModalRoot();
    const sizeClass = ['sm', 'md', 'lg', 'xl'].includes(size) ? `mp-modal-${size}` : 'mp-modal-md';
    const dialogId = `mp-view-modal-${Date.now()}`;

    const backdrop = document.createElement('div');
    backdrop.className = 'mp-modal-backdrop';
    backdrop.innerHTML = `
        <div class="mp-modal-dialog ${sizeClass}" role="dialog" aria-modal="true" aria-labelledby="${dialogId}-title">
            <div class="mp-modal-header">
                <div>
                    <h3 id="${dialogId}-title" class="mp-modal-title">${escapeHtml(title)}</h3>
                    ${subtitle ? `<p class="mp-modal-subtitle">${escapeHtml(subtitle)}</p>` : ''}
                </div>
                <button type="button" class="mp-modal-close" data-modal-close aria-label="Cerrar">×</button>
            </div>
            <div class="mp-modal-body">${bodyHtml}</div>
            <div class="mp-modal-footer">
                ${footerHtml}
                <button type="button" class="btn btn-secondary" data-modal-close>Cerrar</button>
            </div>
        </div>
    `;

    root.appendChild(backdrop);

    function handleKeyDown(e) {
        if (e.key === 'Escape') {
            e.preventDefault();
            closeModal();
        }
    }

    document.addEventListener('keydown', handleKeyDown);
    activeModalCleanup = () => {
        document.removeEventListener('keydown', handleKeyDown);
        backdrop.remove();
    };

    backdrop.querySelectorAll('[data-modal-close]').forEach((btn) => {
        btn.addEventListener('click', closeModal);
    });

    backdrop.addEventListener('click', (e) => {
        if (e.target === backdrop) {
            closeModal();
        }
    });

    if (typeof onMount === 'function') {
        onMount(backdrop);
    }
}
