import { toastInfo } from './ui/alerts.js';

export const store = {
    user: null,
    tenant: null,
    rateStr: '0.0000',
    rateSource: 'BCV',
    activeRoute: '/ventas/vender',
    posMode: localStorage.getItem('multipos2_pos_mode') === '1',
    posPrefs: {
        showVes: localStorage.getItem('multipos2_show_ves') !== '0',
        hideOos: localStorage.getItem('multipos2_hide_oos') === '1',
    },
    accountOpen: false,
    cart: [],
    posCatalog: [],
    customers: [],
    pendingPosCustomerId: null,
    pendingUsersTenantFilter: null,
    notifications: [],
};

export const UNIT_OPTIONS = [
    { value: 'UNIT', short: 'unidad', label: 'Unidad' },
    { value: 'KG', short: 'kg', label: 'Kilogramo (kg)' },
    { value: 'GRAM', short: 'g', label: 'Gramo (g)' },
    { value: 'LITER', short: 'L', label: 'Litro (L)' },
    { value: 'ML', short: 'ml', label: 'Mililitro (ml)' },
    { value: 'PACK', short: 'paquete', label: 'Paquete' },
    { value: 'BOX', short: 'caja', label: 'Caja' },
];

export function formatUnitLabel(unitCode, fallbackLabel = '') {
    if (fallbackLabel) return fallbackLabel;
    const found = UNIT_OPTIONS.find((u) => u.value === String(unitCode || '').toUpperCase());
    return found ? found.short : String(unitCode || 'unidad').toLowerCase();
}

export function escapeHtml(str) {
    return String(str ?? '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#39;');
}

function formatNumberEsVe(value, decimals = 2) {
    const num = Number(value);
    const safe = Number.isFinite(num) ? num : 0;
    const sign = safe < 0 ? '-' : '';
    const fixed = Math.abs(safe).toFixed(decimals);
    const [whole, dec] = fixed.split('.');
    const withThousands = whole.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    return decimals > 0 ? `${sign}${withThousands},${dec}` : `${sign}${withThousands}`;
}

export function formatRateVe(rateStr) {
    const parsed = Number(String(rateStr ?? '0').replace(',', '.'));
    return `Bs. ${formatNumberEsVe(parsed, 4)}`;
}

export function formatVesCents(cents) {
    return `Bs. ${formatNumberEsVe(Number(cents || 0) / 100, 2)}`;
}

export function formatVesDecimal(decimalStr) {
    const parsed = Number(String(decimalStr ?? '0').replace(',', '.'));
    return `Bs. ${formatNumberEsVe(parsed, 2)}`;
}

export function formatUsdCents(cents) {
    return `USD ${formatNumberEsVe(Number(cents || 0) / 100, 2)}`;
}

export function formatUsdDecimal(decimalStr) {
    const parsed = Number(String(decimalStr ?? '0').replace(',', '.'));
    return `USD ${formatNumberEsVe(parsed, 2)}`;
}

export function showToast(message) {
    return toastInfo(message);
}
