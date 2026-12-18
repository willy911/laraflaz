import { clsx } from 'clsx';
import { twMerge } from 'tailwind-merge';

/**
 * Gabungkan className kondisional lalu selesaikan konflik utility Tailwind.
 * Standar shadcn/ui.
 */
export function cn(...inputs) {
    return twMerge(clsx(inputs));
}

/**
 * Normalisasi warna hex dari config (3 atau 6 digit) menjadi bentuk
 * `#rrggbb` huruf kecil. Nilai selain hex valid menghasilkan null.
 */
export function normalizeHexColor(value) {
    const raw = typeof value === 'string' ? value.trim() : '';

    if (!/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/.test(raw)) {
        return null;
    }

    if (raw.length === 4) {
        const [r, g, b] = raw.slice(1).split('');

        return `#${r}${r}${g}${g}${b}${b}`.toLowerCase();
    }

    return raw.toLowerCase();
}

/**
 * Pilih warna teks kontras untuk latar hex: hex terang memakai teks gelap,
 * hex gelap memakai teks putih. Luminance sederhana dari komponen RGB.
 */
export function readableForeground(hex) {
    const normalized = normalizeHexColor(hex);

    if (!normalized) {
        return '#ffffff';
    }

    const r = Number.parseInt(normalized.slice(1, 3), 16);
    const g = Number.parseInt(normalized.slice(3, 5), 16);
    const b = Number.parseInt(normalized.slice(5, 7), 16);
    const luminance = (0.299 * r + 0.587 * g + 0.114 * b) / 255;

    return luminance > 0.6 ? '#111827' : '#ffffff';
}

/**
 * Gaya tema brand dari warna hex config (mis. `landing_color_bg`):
 * set aksen `--primary`/`--ring`/`--landing-color` + foreground kontras.
 * Nilai tidak valid -> undefined (biarkan tema default).
 */
export function brandThemeStyle(value) {
    const color = normalizeHexColor(value);

    if (!color) {
        return undefined;
    }

    return {
        '--primary': color,
        '--primary-foreground': readableForeground(color),
        '--ring': color,
        '--landing-color': color,
    };
}

/**
 * Format angka menjadi rupiah sederhana ("Rp 1.250.000").
 * Aman untuk null/undefined/string kosong/non-angka -> "-".
 */
export function formatRupiah(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    const amount = Number(value);

    if (Number.isNaN(amount)) {
        return '-';
    }

    return `Rp ${new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(amount)}`;
}

/**
 * Format angka ribuan tanpa desimal ("1.250.000").
 * Aman untuk null/undefined/string kosong/non-angka -> "-".
 */
export function formatInteger(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    const amount = Number(value);

    if (Number.isNaN(amount)) {
        return '-';
    }

    return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(amount);
}

/**
 * Format tanggal/waktu gaya Indonesia ("16 Des 2026, 14.05").
 * Aman untuk null/undefined/tanggal tidak valid -> "-".
 */
export function formatDateTime(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    const date = value instanceof Date ? value : new Date(value);

    if (Number.isNaN(date.getTime())) {
        return '-';
    }

    return new Intl.DateTimeFormat('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
    })
        .format(date)
        .replace(/\u00a0/g, ' ');
}
