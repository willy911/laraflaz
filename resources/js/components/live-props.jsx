import { usePage } from '@inertiajs/react';
import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';

/**
 * Context props "live" untuk halaman Inertia.
 *
 * Live search tidak memakai kunjungan Inertia (tidak ada progress bar global
 * dan URL browser tetap), sehingga props halaman tidak ikut diperbarui oleh
 * Inertia. Wrapper `withLiveProps` menyimpan salinan props di state lokal;
 * hook live-filter memanggil `applyLiveProps` untuk menggabungkan props hasil
 * fetch JSON Inertia ke salinan tersebut.
 */
export const LivePropsContext = createContext(null);

/**
 * Ambil isi context live-props (null bila di luar `withLiveProps`).
 */
export function useLiveProps() {
    return useContext(LivePropsContext);
}

/**
 * Ambil updater `applyLiveProps` dari context; null bila tidak tersedia.
 */
export function useApplyLiveProps() {
    const context = useContext(LivePropsContext);

    return context?.applyLiveProps ?? null;
}

/**
 * Bungkus komponen halaman Inertia agar props dapat diperbarui in-place tanpa
 * navigasi Inertia. Saat props Inertia asli berubah (mis. klik Link pagination),
 * salinan lokal disinkronkan ulang memakai ref + useEffect.
 */
export function withLiveProps(Page) {
    if (typeof Page !== 'function') {
        return Page;
    }

    function PageWithLiveProps(props) {
        const page = usePage();
        const inertiaProps = page?.props ?? props;
        const [liveProps, setLiveProps] = useState(() => ({ ...(props ?? {}) }));
        const inertiaPropsRef = useRef(inertiaProps);

        useEffect(() => {
            if (inertiaPropsRef.current !== inertiaProps) {
                inertiaPropsRef.current = inertiaProps;
                setLiveProps({ ...(inertiaProps ?? {}) });
            }
        }, [inertiaProps]);

        const applyLiveProps = useCallback((nextProps) => {
            if (!nextProps || typeof nextProps !== 'object') {
                return;
            }

            setLiveProps((prev) => ({ ...prev, ...nextProps }));
        }, []);

        const value = useMemo(() => ({ props: liveProps, applyLiveProps }), [liveProps, applyLiveProps]);

        return (
            <LivePropsContext.Provider value={value}>
                <Page {...liveProps} />
            </LivePropsContext.Provider>
        );
    }

    PageWithLiveProps.displayName = `WithLiveProps(${Page.displayName || Page.name || 'Page'})`;

    return PageWithLiveProps;
}
