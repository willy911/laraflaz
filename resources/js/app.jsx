import '../css/app.css';
import './bootstrap';

import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import { ConfirmDialogProvider } from './components/confirm-dialog.jsx';
import { withFlashToasts } from './components/flash-toasts';
import { withLiveProps } from './components/live-props';
import { Toaster } from './components/ui/sonner';

// Cache modul halaman agar identitas komponen stabil antar navigasi Inertia
// (state halaman tidak hilang) dan jembatan flash/live-props tidak dibuat ulang.
const resolvedPages = new Map();

createInertiaApp({
    title: (title) => title || 'Flazpedia',
    resolve: async (name) => {
        if (!resolvedPages.has(name)) {
            const module = await resolvePageComponent(`./pages/${name}.jsx`, import.meta.glob('./pages/**/*.jsx'));

            resolvedPages.set(name, {
                ...module,
                default: withLiveProps(withFlashToasts(module.default)),
            });
        }

        return resolvedPages.get(name);
    },
    setup({ el, App, props }) {
        createRoot(el).render(
            <ConfirmDialogProvider>
                <App {...props} />
                <Toaster />
            </ConfirmDialogProvider>,
        );
    },
    progress: {
        color: '#4B5563',
    },
});
