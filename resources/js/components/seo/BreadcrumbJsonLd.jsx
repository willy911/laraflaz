/**
 * Helper JSON-LD BreadcrumbList (schema.org) bersama untuk halaman publik.
 * Pola pemakaian sama dengan Landing.jsx: komponen diletakkan DI DALAM
 * <Head> Inertia agar tag <script type="application/ld+json"> ikut dirender.
 */

/**
 * Serialisasi object ke JSON untuk JSON-LD di dalam tag <script>.
 * Escape karakter yang bisa menutup/mengganggu tag agar aman dari XSS.
 */
export function serializeJsonLd(data) {
    return JSON.stringify(data)
        .replace(/</g, '\\u003c')
        .replace(/>/g, '\\u003e')
        .replace(/&/g, '\\u0026');
}

/**
 * Ubah path relatif menjadi URL absolut memakai origin halaman saat ini.
 * Bila origin tidak tersedia (mis. SSR), fallback ke path yang sudah
 * diawali '/'.
 */
export function absoluteUrl(path) {
    const value = typeof path === 'string' ? path.trim() : '';
    const normalizedPath = value.startsWith('/') ? value : `/${value}`;
    const origin =
        typeof window !== 'undefined' && window.location?.origin ? window.location.origin : '';

    return origin ? `${origin}${normalizedPath}` : normalizedPath;
}

/**
 * Bangun struktur BreadcrumbList dari daftar item `{ name, path }`.
 * Item tanpa name dibuang; posisi dimulai dari 1.
 */
export function buildBreadcrumbJsonLd(items = []) {
    const list = Array.isArray(items) ? items : [];
    const itemListElement = list
        .filter((item) => item && typeof item.name === 'string' && item.name.trim() !== '')
        .map((item, index) => ({
            '@type': 'ListItem',
            position: index + 1,
            name: item.name.trim(),
            item: absoluteUrl(item.path ?? ''),
        }));

    return {
        '@context': 'https://schema.org',
        '@type': 'BreadcrumbList',
        itemListElement,
    };
}

export default function BreadcrumbJsonLd({ items = [] }) {
    const list = Array.isArray(items) ? items : [];
    const hasItems = list.some(
        (item) => item && typeof item.name === 'string' && item.name.trim() !== '',
    );

    if (!hasItems) {
        return null;
    }

    return (
        <script
            type="application/ld+json"
            dangerouslySetInnerHTML={{ __html: serializeJsonLd(buildBreadcrumbJsonLd(list)) }}
        />
    );
}
