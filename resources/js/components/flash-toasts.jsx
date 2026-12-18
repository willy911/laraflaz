import { usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { toast } from 'sonner';

/**
 * Jembatan flash session Laravel -> toast sonner global.
 *
 * HandleInertiaRequests membagikan:
 *  - `flash: { responseSuccess, responseError }` (selalu ada), dan
 *  - top-level `responseSuccess` / `responseError` / `responseInfo` /
 *    `responseWarning` + `responseTime` (YmdHis) hanya saat ada flash.
 *
 * Dedupe memakai signature modul-level `${responseTime}|${type}|${message}`
 * supaya toast tidak dobel saat komponen re-render / remount (Inertia
 * me-remount komponen saat pindah halaman atau kembali dari riwayat).
 */
let lastFlashSignature = '';

const NAMED_ENTITIES = {
    amp: '&',
    lt: '<',
    gt: '>',
    quot: '"',
    apos: "'",
    nbsp: ' ',
};

const decodeEntities = (value) =>
    value
        .replace(/&#x([0-9a-f]+);/gi, (_, code) => String.fromCodePoint(parseInt(code, 16)))
        .replace(/&#(\d+);/g, (_, code) => String.fromCodePoint(Number(code)))
        .replace(/&([a-z]+);/gi, (entity, name) => NAMED_ENTITIES[name.toLowerCase()] ?? entity);

const extractMessage = (value) => {
    if (value === null || value === undefined) {
        return '';
    }

    if (typeof value === 'string' || typeof value === 'number') {
        return String(value);
    }

    if (typeof value === 'object') {
        const candidate = value.msg ?? value.message ?? value.title;

        if (candidate !== null && candidate !== undefined) {
            return extractMessage(candidate);
        }
    }

    return '';
};

const normalizeMessage = (value) => {
    const raw = extractMessage(value);

    if (!raw) {
        return '';
    }

    // Buang tag HTML dulu, baru decode entitas agar hasil decode tidak
    // ikut terbuang seolah tag.
    return decodeEntities(raw.replace(/<[^>]*>/g, '')).trim();
};

/**
 * Hook yang menembakkan toast untuk flash terbaru.
 * Dipakai oleh `withFlashToasts`; harus dirender di dalam konteks Inertia.
 */
export function useFlashToasts() {
    const page = usePage();
    const props = page?.props ?? {};
    const { responseTime, responseSuccess, responseError, responseInfo, responseWarning, flash } = props;

    useEffect(() => {
        const entries = [];

        const push = (type, value, notify) => {
            const message = normalizeMessage(value);

            if (message) {
                entries.push({ type, message, notify });
            }
        };

        // Urutan tetap: success, error, info, warning.
        // Fallback ke `flash` nested untuk dua tipe yang selalu dibagikan.
        push('responseSuccess', responseSuccess ?? flash?.responseSuccess, (message) =>
            toast.success('Berhasil!', { description: message }),
        );
        push('responseError', responseError ?? flash?.responseError, (message) =>
            toast.error('Gagal!', { description: message }),
        );
        push('responseInfo', responseInfo, (message) => toast.info('Informasi', { description: message }));
        push('responseWarning', responseWarning, (message) => toast.warning('Peringatan', { description: message }));

        if (entries.length === 0) {
            return;
        }

        // Satu signature gabungan berisi signature per tipe
        // (`${responseTime}|${type}|${message}`) agar semua tipe yang hadir
        // tetap ditembakkan sekali lalu dianggap sudah ditangani.
        const signature = entries
            .map(({ type, message }) => `${responseTime ?? ''}|${type}|${message}`)
            .join('||');

        if (signature === lastFlashSignature) {
            return;
        }

        lastFlashSignature = signature;

        entries.forEach(({ notify, message }) => notify(message));
    }, [responseTime, responseSuccess, responseError, responseInfo, responseWarning]);
}

/**
 * Bungkus komponen halaman Inertia dengan jembatan flash.
 * Export lain modul halaman tetap aman karena modul di-spread di `app.jsx`.
 */
export function withFlashToasts(Page) {
    if (typeof Page !== 'function') {
        return Page;
    }

    function PageWithFlashToasts(props) {
        useFlashToasts();

        return <Page {...props} />;
    }

    PageWithFlashToasts.displayName = `WithFlashToasts(${Page.displayName || Page.name || 'Page'})`;

    return PageWithFlashToasts;
}
