import { Loader2 } from 'lucide-react';
import { createContext, useCallback, useContext, useMemo, useState } from 'react';
import { Button } from './ui/button.jsx';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from './ui/dialog.jsx';

const ConfirmDialogContext = createContext(null);

function normalizeOptions(options = {}) {
    return {
        title: options.title ?? 'Konfirmasi',
        description: options.description ?? '',
        confirmLabel: options.confirmLabel ?? 'Konfirmasi',
        cancelLabel: options.cancelLabel ?? 'Batal',
        confirmVariant: options.confirmVariant ?? 'default',
        onConfirm: typeof options.onConfirm === 'function' ? options.onConfirm : undefined,
    };
}

export function ConfirmDialogProvider({ children }) {
    const [dialog, setDialog] = useState(null);
    const [loading, setLoading] = useState(false);

    const confirm = useCallback((options = {}) => {
        setDialog(normalizeOptions(options));
    }, []);

    const close = useCallback(() => {
        if (loading) {
            return;
        }

        setDialog(null);
    }, [loading]);

    const handleConfirm = useCallback(async () => {
        if (!dialog || loading) {
            return;
        }

        setLoading(true);

        try {
            await dialog.onConfirm?.();
        } catch (error) {
            console.error('Gagal menjalankan aksi konfirmasi:', error);
        } finally {
            setLoading(false);
            setDialog(null);
        }
    }, [dialog, loading]);

    const value = useMemo(() => ({ confirm }), [confirm]);

    return (
        <ConfirmDialogContext.Provider value={value}>
            {children}
            <Dialog
                open={dialog !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        close();
                    }
                }}
            >
                {dialog && (
                    <DialogContent showCloseButton={!loading}>
                        <DialogHeader>
                            <DialogTitle>{dialog.title}</DialogTitle>
                            {dialog.description ? <DialogDescription>{dialog.description}</DialogDescription> : null}
                        </DialogHeader>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={close} disabled={loading}>
                                {dialog.cancelLabel}
                            </Button>
                            <Button
                                type="button"
                                variant={dialog.confirmVariant}
                                onClick={handleConfirm}
                                disabled={loading}
                            >
                                {loading && <Loader2 className="size-4 animate-spin" aria-hidden="true" />}
                                {dialog.confirmLabel}
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                )}
            </Dialog>
        </ConfirmDialogContext.Provider>
    );
}

export function useConfirm() {
    const context = useContext(ConfirmDialogContext);

    if (!context) {
        throw new Error('useConfirm harus dipakai di dalam ConfirmDialogProvider.');
    }

    return context.confirm;
}
