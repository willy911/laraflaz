// Helper header CSRF untuk fetch/axios custom.
//
// Cookie XSRF-TOKEN diutamakan karena selalu mengikuti token sesi terbaru,
// sedangkan <meta name="csrf-token"> bisa basi setelah login/rotasi sesi
// Inertia (session()->regenerate() merotasi token tanpa memperbarui meta).
// Laravel mendekripsi header X-XSRF-TOKEN dari nilai cookie ini; nilai cookie
// sudah ter-encode sehingga perlu decodeURIComponent sebelum dikirim.

const XSRF_COOKIE_NAME = 'XSRF-TOKEN';
const CSRF_META_SELECTOR = 'meta[name="csrf-token"]';

function readCookie(name) {
    if (typeof document === 'undefined' || typeof document.cookie !== 'string') {
        return null;
    }

    const prefix = `${name}=`;

    for (const part of document.cookie.split(';')) {
        const entry = part.trim();

        if (entry.startsWith(prefix)) {
            return entry.slice(prefix.length).trim();
        }
    }

    return null;
}

function safeDecode(value) {
    try {
        return decodeURIComponent(value);
    } catch {
        return value;
    }
}

export function csrfHeaders() {
    if (typeof document === 'undefined') {
        return {};
    }

    const cookieToken = readCookie(XSRF_COOKIE_NAME);

    if (cookieToken) {
        return { 'X-XSRF-TOKEN': safeDecode(cookieToken) };
    }

    // Fallback ke meta hanya bila cookie tidak tersedia.
    const metaToken = document
        .querySelector?.(CSRF_META_SELECTOR)
        ?.getAttribute('content')
        ?.trim();

    if (metaToken) {
        return { 'X-CSRF-TOKEN': metaToken };
    }

    return {};
}
