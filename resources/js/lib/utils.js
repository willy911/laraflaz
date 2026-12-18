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
