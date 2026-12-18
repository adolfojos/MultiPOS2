/**
 * Wrappers centralizados de SweetAlert2 en Modo Oscuro Neutro Mate.
 */

function getSwal() {
    if (typeof window.Swal === 'undefined') {
        throw new Error('SweetAlert2 no está cargado en el documento.');
    }
    return window.Swal;
}

function getBaseOptions() {
    const isDark = document.documentElement.getAttribute('data-theme') !== 'light';
    return {
        background: isDark ? '#1a1a1a' : '#ffffff',
        color: isDark ? '#f3f4f6' : '#1f1f1f',
        backdrop: 'rgba(0, 0, 0, 0.72)',
        buttonsStyling: false,
        reverseButtons: true,
        customClass: {
            popup: 'mp-swal-popup',
            confirmButton: 'mp-swal-confirm',
            cancelButton: 'mp-swal-cancel',
        },
    };
}

function showTypedToast(icon, title, iconColor) {
    const Swal = getSwal();
    const isDark = document.documentElement.getAttribute('data-theme') !== 'light';
    return Swal.fire({
        toast: true,
        position: 'top-end',
        icon,
        iconColor,
        title,
        showConfirmButton: false,
        timer: 3200,
        timerProgressBar: true,
        background: isDark ? '#242424' : '#ffffff',
        color: isDark ? '#ffffff' : '#141414',
        customClass: {
            popup: 'mp-swal-toast',
        },
        didOpen: (toast) => {
            toast.addEventListener('mouseenter', Swal.stopTimer);
            toast.addEventListener('mouseleave', Swal.resumeTimer);
        },
    });
}

export function toastSuccess(message) {
    return showTypedToast('success', message, '#00a884');
}

export function toastError(message) {
    return showTypedToast('error', message, '#ef5350');
}

export function toastWarning(message) {
    return showTypedToast('warning', message, '#e5a93c');
}

export function toastInfo(message) {
    return showTypedToast('info', message, '#9ca3af');
}

export function alertSuccess(title, text = '') {
    const Swal = getSwal();
    return Swal.fire({
        ...getBaseOptions(),
        icon: 'success',
        iconColor: '#00a884',
        title,
        text,
        confirmButtonText: 'Entendido',
    });
}

export function alertError(title, text = '') {
    const Swal = getSwal();
    return Swal.fire({
        ...getBaseOptions(),
        icon: 'error',
        iconColor: '#ef5350',
        title,
        text,
        confirmButtonText: 'Cerrar',
    });
}

export async function confirmAction({
    title,
    text = '',
    confirmText = 'Confirmar',
    cancelText = 'Cancelar',
    variant = 'primary',
}) {
    const Swal = getSwal();
    const isDanger = variant === 'danger';
    const result = await Swal.fire({
        ...getBaseOptions(),
        icon: isDanger ? 'warning' : 'question',
        iconColor: isDanger ? '#ef5350' : '#00a884',
        title,
        text,
        showCancelButton: true,
        confirmButtonText: confirmText,
        cancelButtonText: cancelText,
        customClass: {
            popup: 'mp-swal-popup',
            confirmButton: isDanger ? 'mp-swal-danger' : 'mp-swal-confirm',
            cancelButton: 'mp-swal-cancel',
        },
    });
    return Boolean(result.isConfirmed);
}

export async function confirmWithInput({
    title,
    text = '',
    inputLabel = '',
    placeholder = '',
    confirmText = 'Confirmar',
    cancelText = 'Cancelar',
    variant = 'danger',
    required = true,
    validationMessage = 'Este campo es obligatorio.',
}) {
    const Swal = getSwal();
    const isDanger = variant === 'danger';
    const result = await Swal.fire({
        ...getBaseOptions(),
        icon: isDanger ? 'warning' : 'question',
        iconColor: isDanger ? '#ef5350' : '#00a884',
        title,
        text,
        input: 'text',
        inputLabel,
        inputPlaceholder: placeholder,
        showCancelButton: true,
        confirmButtonText: confirmText,
        cancelButtonText: cancelText,
        customClass: {
            popup: 'mp-swal-popup',
            confirmButton: isDanger ? 'mp-swal-danger' : 'mp-swal-confirm',
            cancelButton: 'mp-swal-cancel',
        },
        inputValidator: (value) => {
            if (required && (!value || !value.trim())) {
                return validationMessage;
            }
            return null;
        },
    });

    if (!result.isConfirmed) {
        return null;
    }

    return String(result.value ?? '').trim();
}
