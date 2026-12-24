import { usePage } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { useApplyLiveProps } from '../components/live-props.jsx';

const VERSION_RELOAD_KEY = 'flazpedia.live-filter.version-reload';

/**
 * Versi aset Inertia untuk header `X-Inertia-Version`. Utamakan dari
 * `usePage().version`; bila tidak ada, fallback ke JSON `data-page` di DOM.
 */
function resolveInertiaVersion(pageVersion) {
    if (pageVersion !== undefined && pageVersion !== null && String(pageVersion) !== '') {
        return String(pageVersion);
    }

    try {
        const raw = document.getElementById('app')?.dataset?.page;

        if (!raw) {
            return '';
        }

        const parsed = JSON.parse(raw);
        const version = parsed?.version;

        return version !== undefined && version !== null ? String(version) : '';
    } catch {
        return '';
    }
}

/**
 * Susun URL GET dengan query params string non-empty.
 */
function buildUrl(action, params) {
    const base = action || window.location.pathname;
    const query = new URLSearchParams();

    Object.entries(params).forEach(([key, value]) => {
        query.append(key, value);
    });

    const queryString = query.toString();

    if (!queryString) {
        return base;
    }

    return `${base}${base.includes('?') ? '&' : '?'}${queryString}`;
}

/**
 * Hook live-filter reusable: form uncontrolled (field wajib punya `name`)
 * yang mengambil ulang props lewat fetch JSON Inertia TANPA kunjungan
 * Inertia, sehingga URL browser tetap dan tidak ada progress bar global.
 * Nilai field dikumpulkan via `FormData`; hanya nilai string non-empty yang
 * dikirim sebagai query. Props hasil respons digabung in-place lewat
 * `applyLiveProps` dari `withLiveProps`.
 *
 * @param {object} [options]
 * @param {string[]} [options.only] prop parsial Inertia yang ingin dimuat ulang
 * @param {number} [options.debounce] jeda (ms) sebelum submit otomatis
 * @param {string} [options.action] endpoint tujuan; default pathname saat ini
 * @param {() => object} [options.extraParams] parameter tambahan yang di-merge
 *   setelah FormData (nilai `''`/null/undefined menghapus key terkait)
 * @returns {{formRef: React.RefObject<HTMLFormElement>, loading: boolean, onSubmit: (event?: Event) => void, onChange: (event?: Event) => void, submitNow: () => void, submitParams: (params: object) => void}}
 */
export default function useLiveFilterForm({ only = [], debounce = 250, action, extraParams } = {}) {
    const formRef = useRef(null);
    const timerRef = useRef(null);
    const abortRef = useRef(null);
    const sequenceRef = useRef(0);
    const reloadAttemptedRef = useRef(false);
    const [loading, setLoading] = useState(false);
    const optionsRef = useRef({ only, debounce, action, extraParams });

    optionsRef.current = { only, debounce, action, extraParams };

    const page = usePage();
    const pageVersionRef = useRef(page?.version);
    const componentRef = useRef(page?.component);

    pageVersionRef.current = page?.version;
    componentRef.current = page?.component;

    const applyLiveProps = useApplyLiveProps();
    const applyLivePropsRef = useRef(applyLiveProps);

    applyLivePropsRef.current = applyLiveProps;

    const clearTimer = useCallback(() => {
        if (timerRef.current !== null) {
            clearTimeout(timerRef.current);
            timerRef.current = null;
        }
    }, []);

    const runRequest = useCallback((rawParams) => {
        const params = {};

        if (rawParams && typeof rawParams === 'object') {
            Object.entries(rawParams).forEach(([key, value]) => {
                if (value === null || value === undefined) {
                    return;
                }

                if (typeof value === 'string') {
                    if (value !== '') {
                        params[key] = value;
                    }

                    return;
                }

                if (typeof value === 'number' || typeof value === 'boolean') {
                    const normalized = String(value);

                    if (normalized !== '') {
                        params[key] = normalized;
                    }
                }
            });
        }

        const current = optionsRef.current;
        const onlyFields = (Array.isArray(current.only) ? current.only : []).filter(
            (field) => typeof field === 'string' && field !== '',
        );
        const version = resolveInertiaVersion(pageVersionRef.current);
        const headers = {
            Accept: 'text/html, application/xhtml+xml',
            'X-Inertia': 'true',
            'X-Inertia-Version': version,
            'X-Requested-With': 'XMLHttpRequest',
        };

        if (onlyFields.length > 0 && componentRef.current) {
            headers['X-Inertia-Partial-Component'] = componentRef.current;
            headers['X-Inertia-Partial-Data'] = onlyFields.join(',');
        }

        const url = buildUrl(current.action, params);

        sequenceRef.current += 1;
        const requestId = sequenceRef.current;
        abortRef.current?.abort();
        const controller = new AbortController();

        abortRef.current = controller;
        setLoading(true);

        const isLatest = () => sequenceRef.current === requestId && !controller.signal.aborted;

        (async () => {
            try {
                const response = await fetch(url, {
                    method: 'GET',
                    headers,
                    credentials: 'same-origin',
                    signal: controller.signal,
                });

                if (!isLatest()) {
                    return;
                }

                if (response.status === 409) {
                    // Versi aset berubah: Inertia meminta reload penuh; lakukan sekali saja.
                    if (!reloadAttemptedRef.current) {
                        reloadAttemptedRef.current = true;

                        let alreadyTried = false;

                        try {
                            const stored = window.sessionStorage.getItem(VERSION_RELOAD_KEY);

                            if (stored !== null && stored === version) {
                                alreadyTried = true;
                            } else {
                                window.sessionStorage.setItem(VERSION_RELOAD_KEY, version);
                            }
                        } catch {
                            // sessionStorage tidak tersedia: cukup guard per-mount.
                        }

                        if (!alreadyTried) {
                            window.location.reload();
                        }
                    }

                    return;
                }

                if (!response.ok) {
                    return;
                }

                let data = null;

                try {
                    data = await response.json();
                } catch {
                    return;
                }

                if (!isLatest()) {
                    return;
                }

                if (!data || typeof data !== 'object' || !data.props || typeof data.props !== 'object') {
                    return;
                }

                applyLivePropsRef.current?.(data.props);
                reloadAttemptedRef.current = false;
            } catch (error) {
                if (error?.name === 'AbortError') {
                    return;
                }
                // Gagal jaringan/non-JSON: biarkan data lama tanpa toast berulang.
            } finally {
                if (sequenceRef.current === requestId) {
                    if (abortRef.current === controller) {
                        abortRef.current = null;
                    }

                    setLoading(false);
                }
            }
        })();
    }, []);

    const submit = useCallback(() => {
        const form = formRef.current;

        if (!form) {
            return;
        }

        const formData = new FormData(form);
        const params = {};

        formData.forEach((value, key) => {
            if (typeof value === 'string' && value !== '') {
                params[key] = value;
            }
        });

        const extra =
            typeof optionsRef.current.extraParams === 'function'
                ? optionsRef.current.extraParams()
                : null;

        if (extra && typeof extra === 'object') {
            Object.entries(extra).forEach(([key, value]) => {
                if (value === null || value === undefined || value === '') {
                    delete params[key];

                    return;
                }

                if (typeof value === 'string') {
                    params[key] = value;

                    return;
                }

                if (typeof value === 'number' || typeof value === 'boolean') {
                    params[key] = String(value);
                }
            });
        }

        runRequest(params);
    }, [runRequest]);

    const submitParams = useCallback(
        (params) => {
            clearTimer();
            runRequest(params);
        },
        [clearTimer, runRequest],
    );

    const submitNow = useCallback(() => {
        clearTimer();
        submit();
    }, [clearTimer, submit]);

    const onSubmit = useCallback(
        (event) => {
            event?.preventDefault?.();
            clearTimer();
            submit();
        },
        [clearTimer, submit],
    );

    const onChange = useCallback(
        (event) => {
            const target = event?.target;

            // Abaikan event yang berasal dari tombol submit/button.
            if (
                target &&
                (target.tagName === 'BUTTON' ||
                    (typeof target.closest === 'function' &&
                        target.closest('button, [type="submit"]')))
            ) {
                return;
            }

            clearTimer();
            timerRef.current = setTimeout(() => {
                timerRef.current = null;
                submit();
            }, optionsRef.current.debounce);
        },
        [clearTimer, submit],
    );

    useEffect(() => {
        const form = formRef.current;

        if (!form) {
            return undefined;
        }

        form.setAttribute('data-live-filter-form', '');

        return () => {
            form.removeAttribute('data-live-filter-form');
        };
    }, []);

    useEffect(
        () => () => {
            clearTimer();
            sequenceRef.current += 1;
            abortRef.current?.abort();
            abortRef.current = null;
        },
        [clearTimer],
    );

    return { formRef, loading, onSubmit, onChange, submitNow, submitParams };
}
