import { useEffect, useRef } from 'react';

const SCRIPT_URLS = {
    recaptcha: 'https://www.google.com/recaptcha/api.js?render=explicit&hl=id',
    turnstile: 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit',
};

const loadedScripts = new Map();

function loadScript(url) {
    if (loadedScripts.has(url)) {
        return loadedScripts.get(url);
    }

    const promise = new Promise((resolve) => {
        const existing = document.querySelector(`script[src="${url}"]`);

        if (existing) {
            if (existing.dataset.captchaLoaded === 'true') {
                resolve();
                return;
            }

            existing.addEventListener('load', () => resolve(), { once: true });
            existing.addEventListener('error', () => resolve(), { once: true });
            return;
        }

        const script = document.createElement('script');
        script.src = url;
        script.async = true;
        script.defer = true;
        script.dataset.captchaLoaded = 'false';
        script.addEventListener('load', () => {
            script.dataset.captchaLoaded = 'true';
            resolve();
        });
        script.addEventListener('error', () => {
            loadedScripts.delete(url);
            resolve();
        });
        document.head.appendChild(script);
    });

    loadedScripts.set(url, promise);

    return promise;
}

function getApi(type) {
    if (typeof window === 'undefined') {
        return null;
    }

    return type === 'recaptcha' ? window.grecaptcha : window.turnstile;
}

async function ensureApi(type) {
    const url = SCRIPT_URLS[type];

    if (!url) {
        return null;
    }

    const ready = getApi(type);

    if (ready && typeof ready.render === 'function') {
        return ready;
    }

    await loadScript(url);

    const api = getApi(type);

    if (!api || typeof api.render !== 'function') {
        return null;
    }

    // Turnstile memperingatkan bila turnstile.ready() dipanggil padahal api.js dimuat
    // dengan async/defer. loadScript() sudah menunggu event `load`, jadi render() aman
    // dipanggil langsung setelahnya. ready() hanya dipertahankan untuk reCAPTCHA.
    if (type === 'recaptcha' && typeof api.ready === 'function') {
        await new Promise((resolve) => api.ready(() => resolve()));
    }

    return getApi(type) ?? api;
}

export default function CaptchaWidget({ captcha, onToken, resetKey = 0 }) {
    const containerRef = useRef(null);
    const onTokenRef = useRef(onToken);

    useEffect(() => {
        onTokenRef.current = onToken;
    }, [onToken]);

    const type = captcha?.type;
    const siteKey = captcha?.site_key;
    const enabled = Boolean(captcha?.enabled && siteKey && type);

    useEffect(() => {
        if (!enabled || !containerRef.current) {
            return undefined;
        }

        const container = containerRef.current;
        let cancelled = false;
        let widgetId = null;

        const handleToken = (token) => {
            if (!cancelled) {
                onTokenRef.current?.(typeof token === 'string' ? token : '');
            }
        };

        ensureApi(type)
            .then((api) => {
                if (cancelled || !api || !container.isConnected) {
                    return;
                }

                const renderApi = getApi(type);

                if (!renderApi || typeof renderApi.render !== 'function') {
                    return;
                }

                container.innerHTML = '';

                try {
                    widgetId = renderApi.render(container, {
                        sitekey: siteKey,
                        callback: (token) => handleToken(token),
                        'expired-callback': () => handleToken(''),
                        'error-callback': () => handleToken(''),
                    });
                } catch {
                    widgetId = null;
                }
            })
            .catch(() => {
                widgetId = null;
            });

        return () => {
            cancelled = true;

            if (widgetId !== null) {
                try {
                    if (type === 'recaptcha') {
                        window.grecaptcha?.reset?.(widgetId);
                    } else {
                        window.turnstile?.remove?.(widgetId);
                    }
                } catch {
                    // Abaikan kegagalan cleanup widget (script belum siap dsb).
                }
            }

            container.innerHTML = '';
        };
    }, [enabled, type, siteKey, resetKey]);

    if (!enabled) {
        return null;
    }

    return <div ref={containerRef} />;
}
