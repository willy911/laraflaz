/**
 * Helper format bersama untuk halaman publik guest (porting Page CI).
 * Hanya berisi utilitas tampilan; tidak ada akses data sensitif.
 */

const integerFormatter = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 });

export function formatInteger(value) {
    return integerFormatter.format(Number(value ?? 0));
}

export function formatRupiah(value) {
    return `Rp ${formatInteger(value)}`;
}

/**
 * Pola harga CI lama: harga per 1000, kecuali layanan per unit
 * (max = 1) atau bertipe Package yang harganya per unit/paket.
 */
export function formatPrice(service) {
    const price = formatInteger(service?.price);
    const max = Number(service?.max ?? 0);
    const type = String(service?.type ?? '').trim().toLowerCase();

    if (max === 1 || type === 'package') {
        return `Rp ${price}`;
    }

    return `Rp ${price} /1000`;
}

/**
 * Normalisasi deskripsi lama menjadi teks polos: urutan literal
 * \r\n ala CI dibuat newline, tag <br> dibuat newline, tag HTML lain
 * dibuang. Hasil selalu dirender sebagai teks React (bukan HTML).
 */
export function toPlainText(value) {
    if (value === null || value === undefined) {
        return '';
    }

    return String(value)
        .replace(/\\r\\n/g, '\n')
        .replace(/\\n/g, '\n')
        .replace(/<br\s*\/?>/gi, '\n')
        .replace(/<[^>]*>/g, '')
        .replace(/\n{3,}/g, '\n\n')
        .trim();
}

/**
 * Format "Y-m-d H:i:s" (waktu lokal CI) menjadi tanggal Indonesia.
 * Mengembalikan '-' bila nilai tidak dapat di-parse.
 */
export function formatDateTime(value) {
    if (typeof value !== 'string' || !value.trim()) {
        return '-';
    }

    const normalized = value.includes('T') ? value : value.replace(' ', 'T');
    const date = new Date(normalized);

    if (Number.isNaN(date.getTime())) {
        return value;
    }

    return new Intl.DateTimeFormat('id-ID', {
        day: '2-digit',
        month: 'long',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    }).format(date);
}

/**
 * Durasi detik → "1 Hari 2 Jam 3 Menit 4 Detik" (pola monitoring CI).
 */
export function formatDuration(seconds) {
    const total = Number(seconds);

    if (!Number.isFinite(total) || total <= 0) {
        return '0 Detik';
    }

    const days = Math.floor(total / 86400);
    const hours = Math.floor((total % 86400) / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const secs = Math.floor(total % 60);

    const parts = [];
    if (days > 0) parts.push(`${days} Hari`);
    if (hours > 0) parts.push(`${hours} Jam`);
    if (minutes > 0) parts.push(`${minutes} Menit`);
    if (secs > 0 || parts.length === 0) parts.push(`${secs} Detik`);

    return parts.join(' ');
}

/**
 * Durasi detik → pola monitoring CI:
 * `$tgl_lalu->diff($tgl_sekarang)->format('%a HARI %h JAM %i MENIT %s DETIK')`
 * (semua satuan selalu tampil, huruf besar).
 */
export function formatDurationCI(seconds) {
    const total = Number(seconds);

    if (!Number.isFinite(total) || total <= 0) {
        return '0 HARI 0 JAM 0 MENIT 0 DETIK';
    }

    const days = Math.floor(total / 86400);
    const hours = Math.floor((total % 86400) / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const secs = Math.floor(total % 60);

    return `${days} HARI ${hours} JAM ${minutes} MENIT ${secs} DETIK`;
}

/**
 * Durasi detik → pola "Pesanan Terakhir" CI `get_recent_success_html()`:
 * hanya Hari/Jam/Menit (satuan nol dilewati), bawaan "0 Menit".
 */
export function formatDurationRecent(seconds) {
    const total = Number(seconds);

    if (!Number.isFinite(total) || total <= 0) {
        return '0 Menit';
    }

    const days = Math.floor(total / 86400);
    const hours = Math.floor((total % 86400) / 3600);
    const minutes = Math.floor((total % 3600) / 60);

    const parts = [];
    if (days > 0) parts.push(`${days} Hari`);
    if (hours > 0) parts.push(`${hours} Jam`);
    if (minutes > 0) parts.push(`${minutes} Menit`);

    return parts.length > 0 ? parts.join(' ') : '0 Menit';
}

const TANGGAL_HARI = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
const TANGGAL_BULAN_ABBR = [
    'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun',
    'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des',
];
const TANGGAL_BULAN_FULL = [
    'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
    'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
];

function parseLocalDateTime(value) {
    if (typeof value !== 'string' || !value.trim()) {
        return null;
    }

    const normalized = value.includes('T') ? value : value.replace(' ', 'T');
    const date = new Date(normalized);

    return Number.isNaN(date.getTime()) ? null : date;
}

function pad2(value) {
    return String(value).padStart(2, '0');
}

function localDateKey(date) {
    return `${date.getFullYear()}-${pad2(date.getMonth() + 1)}-${pad2(date.getDate())}`;
}

/**
 * Porting `Lib::tanggal_indonesia()` CI (dipakai monitoring.php &
 * service-log.php): "Hari ini, HH:MM WIB" / "Kemarin, …" / bila lain:
 * "NamaHari, DD Mon YYYY - HH:MM WIB".
 */
export function formatTanggalIndonesia(value) {
    const date = parseLocalDateTime(value);

    if (!date) {
        return typeof value === 'string' && value.trim() ? value : '-';
    }

    const time = `${pad2(date.getHours())}:${pad2(date.getMinutes())}`;
    const todayKey = localDateKey(new Date());
    const yesterday = new Date();
    yesterday.setDate(yesterday.getDate() - 1);
    const dateKey = localDateKey(date);

    if (dateKey === todayKey) {
        return `Hari ini, ${time} WIB`;
    }

    if (dateKey === localDateKey(yesterday)) {
        return `Kemarin, ${time} WIB`;
    }

    const dayName = TANGGAL_HARI[date.getDay()];
    const monthName = TANGGAL_BULAN_ABBR[date.getMonth()];

    return `${dayName}, ${pad2(date.getDate())} ${monthName} ${date.getFullYear()} - ${time} WIB`;
}

/**
 * Porting `Lib::format_datetime()` CI (dipakai info.php):
 * "DD Bulan YYYY, HH:MM:SS" dengan nama bulan panjang Indonesia.
 */
export function formatDatetime(value) {
    const date = parseLocalDateTime(value);

    if (!date) {
        return typeof value === 'string' && value.trim() ? value : '-';
    }

    const hasTime = typeof value === 'string' && /\d{2}:\d{2}:\d{2}/.test(value);
    const datePart = `${pad2(date.getDate())} ${TANGGAL_BULAN_FULL[date.getMonth()]} ${date.getFullYear()}`;

    if (!hasTime) {
        return datePart;
    }

    return `${datePart}, ${pad2(date.getHours())}:${pad2(date.getMinutes())}:${pad2(date.getSeconds())}`;
}

/**
 * Label paginasi Laravel (mis. "&laquo; Previous") dibuat dapat dibaca
 * sebagai teks biasa: entitas HTML diganti karakternya. Nilai label
 * (termasuk url/active) tidak diubah selain bentuk tampilannya.
 */
export function cleanPageLabel(label) {
    return String(label ?? '')
        .replace(/&laquo;/gi, '«')
        .replace(/&raquo;/gi, '»')
        .replace(/&hellip;|&#8230;/gi, '…')
        .replace(/<[^>]*>/g, '');
}

/**
 * Sentinel nilai "Semua" untuk Select Radix (item bernilai kosong tidak
 * diizinkan Radix). Nilai query yang dikirim ke controller tidak berubah:
 * sentinel selalu diterjemahkan kembali menjadi `undefined` saat submit.
 */
export const ALL_SELECT_VALUE = '__all';

export function toSelectValue(value) {
    return value === null || value === undefined || value === '' ? ALL_SELECT_VALUE : String(value);
}

export function fromSelectValue(value) {
    return value === ALL_SELECT_VALUE || value === '' || value === null || value === undefined
        ? undefined
        : value;
}

export function ucwords(value) {
    return String(value ?? '')
        .toLowerCase()
        .replace(/(^|\s)\S/g, (letter) => letter.toUpperCase());
}

export function yesNo(value) {
    return value ? 'Ya' : 'Tidak';
}

export function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}
