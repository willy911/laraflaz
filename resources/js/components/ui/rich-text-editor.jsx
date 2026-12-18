import { useEffect, useId, useRef, useState } from 'react';

import { cn } from '../../lib/utils.js';
import { Textarea } from './textarea.jsx';

const TINYMCE_VERSION = '7.5.1';
const TINYMCE_BASE_URL = `https://cdn.jsdelivr.net/npm/tinymce@${TINYMCE_VERSION}`;
const TINYMCE_SCRIPT_URL = `${TINYMCE_BASE_URL}/tinymce.min.js`;
const TINYMCE_LOAD_TIMEOUT_MS = 15000;

let tinymceLoadPromise = null;

/**
 * Muat TinyMCE dari CDN jsDelivr sekali saja untuk seluruh instance editor.
 * Bila script gagal dimuat, promise ditolak dan pemanggil tetap memakai textarea fallback.
 */
function loadTinymce() {
    if (typeof window === 'undefined') {
        return Promise.reject(new Error('TinyMCE hanya dapat dimuat di browser.'));
    }

    if (window.tinymce) {
        return Promise.resolve(window.tinymce);
    }

    if (tinymceLoadPromise) {
        return tinymceLoadPromise;
    }

    tinymceLoadPromise = new Promise((resolve, reject) => {
        let script = document.querySelector('script[data-rich-text-editor="tinymce"]');
        let settled = false;
        let timeoutId = null;

        const finish = (callback, value) => {
            if (settled) {
                return;
            }

            settled = true;

            if (timeoutId !== null) {
                window.clearTimeout(timeoutId);
            }

            script?.removeEventListener('load', handleLoad);
            script?.removeEventListener('error', handleError);
            callback(value);
        };

        const handleLoad = () => {
            if (window.tinymce) {
                finish(resolve, window.tinymce);
                return;
            }

            script?.remove();
            finish(reject, new Error('TinyMCE tidak tersedia setelah script dimuat.'));
        };

        const handleError = () => {
            script?.remove();
            finish(reject, new Error('Gagal memuat TinyMCE dari CDN.'));
        };

        if (!script) {
            script = document.createElement('script');
            script.src = TINYMCE_SCRIPT_URL;
            script.async = true;
            script.dataset.richTextEditor = 'tinymce';
            script.addEventListener('load', handleLoad);
            script.addEventListener('error', handleError);
            document.head.appendChild(script);
        } else {
            script.addEventListener('load', handleLoad);
            script.addEventListener('error', handleError);
        }

        timeoutId = window.setTimeout(() => {
            script?.remove();
            finish(reject, new Error('Waktu memuat TinyMCE habis.'));
        }, TINYMCE_LOAD_TIMEOUT_MS);
    }).catch((error) => {
        tinymceLoadPromise = null;
        throw error;
    });

    return tinymceLoadPromise;
}

/**
 * Editor teks kaya berbasis TinyMCE (CDN) dengan fallback textarea.
 *
 * Textarea fallback dirender sejak awal sehingga field tetap bisa diedit
 * walaupun CDN belum termuat atau gagal diakses. Setelah TinyMCE siap,
 * textarea disembunyikan dan TinyMCE dipakai; nilai yang dikirim lewat
 * `onChange` selalu berupa string HTML.
 */
export default function RichTextEditor({
    value = '',
    onChange,
    id,
    placeholder = '',
    rows = 6,
    disabled = false,
    className,
    ...props
}) {
    const generatedId = useId();
    const safeGeneratedId = generatedId.replace(/[^a-zA-Z0-9_-]/g, '');
    const fieldId = id ?? `rich-text-editor-${safeGeneratedId}`;
    const targetId = `${fieldId}-tinymce`.replace(/[^a-zA-Z0-9_-]/g, '-');

    const safeValue = typeof value === 'string' ? value : value === null || value === undefined ? '' : String(value);

    const containerRef = useRef(null);
    const editorRef = useRef(null);
    const onChangeRef = useRef(onChange);
    const valueRef = useRef(safeValue);
    const lastValueRef = useRef(safeValue);
    const disabledRef = useRef(Boolean(disabled));
    const placeholderRef = useRef(placeholder ?? '');
    const rowsRef = useRef(rows);
    const [enhanced, setEnhanced] = useState(false);

    // Selalu simpan nilai terbaru agar callback TinyMCE tidak basi.
    onChangeRef.current = onChange;
    valueRef.current = safeValue;
    disabledRef.current = Boolean(disabled);
    placeholderRef.current = placeholder ?? '';
    rowsRef.current = rows;

    useEffect(() => {
        let disposed = false;
        let targetEl = null;

        const initialize = async () => {
            try {
                const tinymce = await loadTinymce();

                if (disposed || editorRef.current || !containerRef.current) {
                    return;
                }

                targetEl = document.createElement('textarea');
                targetEl.id = targetId;
                targetEl.value = valueRef.current;
                containerRef.current.appendChild(targetEl);

                const initialHeight = Math.max(240, (Number(rowsRef.current) || 6) * 28 + 80);

                const editors = await tinymce.init({
                    selector: `#${targetId}`,
                    base_url: TINYMCE_BASE_URL,
                    suffix: '.min',
                    license_key: 'gpl',
                    promotion: false,
                    branding: false,
                    menubar: false,
                    height: initialHeight,
                    placeholder: placeholderRef.current,
                    plugins:
                        'autolink lists link image charmap preview anchor searchreplace visualblocks code fullscreen insertdatetime media table wordcount',
                    toolbar:
                        'undo redo | blocks | bold italic underline strikethrough | alignleft aligncenter alignright alignjustify | bullist numlist outdent indent | link image table | removeformat code',
                    content_style: 'body { font-family: inherit; font-size: 14px; line-height: 1.6; }',
                    setup: (editor) => {
                        const handleEditorChange = () => {
                            if (editorRef.current !== editor) {
                                return;
                            }

                            const html = editor.getContent();

                            if (html === lastValueRef.current) {
                                return;
                            }

                            lastValueRef.current = html;
                            onChangeRef.current?.(html);
                        };

                        editor.on('init', () => {
                            if (disposed) {
                                return;
                            }

                            editorRef.current = editor;
                            lastValueRef.current = valueRef.current;
                            editor.setContent(valueRef.current);

                            if (disabledRef.current) {
                                editor.mode.set('readonly');
                            }

                            editor.on('input change undo redo ExecCommand', handleEditorChange);
                            setEnhanced(true);
                        });

                        editor.on('remove', () => {
                            if (editorRef.current === editor) {
                                editorRef.current = null;
                            }
                        });
                    },
                });

                if (disposed) {
                    const list = Array.isArray(editors) ? editors : editors ? [editors] : [];

                    list.forEach((editor) => {
                        if (editor && !editor.removed) {
                            try {
                                editor.remove();
                            } catch {
                                // Abaikan error pembersihan saat komponen sudah dilepas.
                            }
                        }
                    });
                }
            } catch {
                // Gagal memuat TinyMCE: bersihkan sisa container, textarea fallback tetap dipakai.
                if (!disposed) {
                    const editor = editorRef.current;
                    editorRef.current = null;

                    if (editor && !editor.removed) {
                        try {
                            editor.remove();
                        } catch {
                            // Abaikan error pembersihan.
                        }
                    }

                    if (targetEl?.parentNode) {
                        targetEl.parentNode.removeChild(targetEl);
                    }

                    if (containerRef.current) {
                        while (containerRef.current.firstChild) {
                            containerRef.current.removeChild(containerRef.current.firstChild);
                        }
                    }
                }
            } finally {
                if (disposed) {
                    const editor = editorRef.current;
                    editorRef.current = null;

                    if (editor && !editor.removed) {
                        try {
                            editor.remove();
                        } catch {
                            // Abaikan error pembersihan.
                        }
                    }

                    if (targetEl?.parentNode) {
                        targetEl.parentNode.removeChild(targetEl);
                    }
                }
            }
        };

        initialize();

        return () => {
            disposed = true;

            const editor = editorRef.current;
            editorRef.current = null;

            if (editor && !editor.removed) {
                try {
                    editor.remove();
                } catch {
                    // Abaikan error pembersihan.
                }
            }

            if (targetEl?.parentNode) {
                targetEl.parentNode.removeChild(targetEl);
            }

            if (containerRef.current) {
                while (containerRef.current.firstChild) {
                    containerRef.current.removeChild(containerRef.current.firstChild);
                }
            }
        };
        // targetId stabil selama komponen yang sama tetap terpasang.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [targetId]);

    // Sinkronkan perubahan `value` dari luar (mis. reset form / ganti seksi) ke TinyMCE.
    useEffect(() => {
        const editor = editorRef.current;

        if (!editor || editor.removed || !editor.initialized) {
            return;
        }

        if (safeValue === lastValueRef.current) {
            return;
        }

        lastValueRef.current = safeValue;
        editor.setContent(safeValue);
    }, [safeValue]);

    useEffect(() => {
        const editor = editorRef.current;

        if (!editor || editor.removed || !editor.initialized) {
            return;
        }

        try {
            editor.mode.set(disabled ? 'readonly' : 'design');
        } catch {
            // Mode editor tidak wajib berhasil di semua versi TinyMCE.
        }
    }, [disabled]);

    useEffect(() => {
        const editor = editorRef.current;

        if (!editor || editor.removed || !editor.initialized) {
            return;
        }

        try {
            editor.options.set('placeholder', placeholder ?? '');
        } catch {
            // Opsi placeholder tidak wajib berhasil di semua versi TinyMCE.
        }
    }, [placeholder]);

    return (
        <div className="min-w-0" data-slot="rich-text-editor" data-enhanced={enhanced ? 'true' : 'false'}>
            <Textarea
                id={fieldId}
                rows={rows}
                value={safeValue}
                onChange={(event) => onChangeRef.current?.(event.target.value)}
                placeholder={placeholder}
                disabled={disabled}
                className={cn(enhanced && 'hidden', className)}
                {...props}
            />
            <div
                ref={containerRef}
                className="min-w-0 empty:hidden"
                data-slot="rich-text-editor-tinymce"
            />
        </div>
    );
}
