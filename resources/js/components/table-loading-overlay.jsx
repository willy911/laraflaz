import { Loader2 } from 'lucide-react';
import { cn } from '../lib/utils.js';

/**
 * Pembungkus tabel dengan overlay loading: children dibungkus kontainer
 * `relative`, dan saat `loading` true tampil overlay translucent lembut +
 * spinner + teks "Memuat data..." di atas area tabel. Tabel tetap terlihat
 * (tanpa efek blur). Saat idle overlay tidak dirender sehingga tidak
 * mengganggu interaksi (pointer-events) dengan tabel.
 */
export default function TableLoadingOverlay({ loading = false, children, className }) {
    return (
        <div className={cn('relative', className)}>
            {children}
            {loading && (
                <div
                    role="status"
                    aria-live="polite"
                    className="absolute inset-0 z-10 flex items-center justify-center rounded-md bg-background/40"
                >
                    <span className="inline-flex items-center gap-2 rounded-full border bg-background/90 px-3 py-1.5 text-sm font-medium text-muted-foreground shadow-sm">
                        <Loader2 className="size-4 animate-spin text-primary" aria-hidden="true" />
                        Memuat data...
                    </span>
                </div>
            )}
        </div>
    );
}
