import { Link, router, useForm, usePage } from '@inertiajs/react';
import { GripVertical, Pencil, Plus, RotateCcw, Trash2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../../../components/ui/select.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import TableLoadingOverlay from '../../../components/table-loading-overlay.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import { cn } from '../../../lib/utils.js';

function flashMessage(value) {
    if (typeof value === 'string') {
        return value;
    }

    return value?.msg ?? value?.message ?? null;
}

function formatNumber(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    const amount = Number(value);

    return Number.isNaN(amount) ? '-' : new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(amount);
}

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

const DEFAULT_ROWS = '15';
const DEFAULT_ROWS_OPTIONS = [10, 15, 25, 50, 100];
const ROWS_STORAGE_KEY = 'flazpedia.admin.service-category.rows';

function readSavedRows(validOptions) {
    if (typeof window === 'undefined') {
        return '';
    }

    try {
        const saved = String(window.localStorage.getItem(ROWS_STORAGE_KEY) ?? '').trim();

        if (saved === '') {
            return '';
        }

        const allowed = (Array.isArray(validOptions) ? validOptions : []).map(String);

        return allowed.includes(saved) ? saved : '';
    } catch {
        return '';
    }
}

function saveRowsPreference(value) {
    if (typeof window === 'undefined') {
        return;
    }

    try {
        window.localStorage.setItem(ROWS_STORAGE_KEY, String(value));
    } catch {
        // localStorage tidak tersedia/diblokir: preferensi baris tidak dipersist.
    }
}

function hasRowsInQuery(url) {
    const rawUrl = String(url ?? '');
    const queryIndex = rawUrl.indexOf('?');

    if (queryIndex === -1) {
        return false;
    }

    const query = rawUrl.slice(queryIndex + 1).split('#')[0];

    return new URLSearchParams(query).has('rows');
}

function paginationLabel(label) {
    const raw = String(label ?? '').trim();

    if (raw === 'pagination.previous') {
        return 'Sebelumnya';
    }

    if (raw === 'pagination.next') {
        return 'Berikutnya';
    }

    return raw
        .replace(/&laquo;/g, '«')
        .replace(/&raquo;/g, '»');
}

function Pagination({ links }) {
    if (!links?.length) {
        return null;
    }

    return (
        <nav className="flex flex-wrap items-center gap-1.5" aria-label="Pagination kategori layanan">
            {links.map((link, index) =>
                link.url ? (
                    <Button key={`${index}-${link.label}`} asChild variant={link.active ? 'default' : 'outline'} size="sm">
                        <Link href={link.url} aria-current={link.active ? 'page' : undefined} preserveScroll>
                            {paginationLabel(link.label)}
                        </Link>
                    </Button>
                ) : (
                    <Button key={`${index}-${link.label}`} type="button" variant="outline" size="sm" disabled>
                        {paginationLabel(link.label)}
                    </Button>
                ),
            )}
        </nav>
    );
}

function CategoryCreateDialog({ basePath, onOpenChange }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        name: '',
    });

    const submit = (event) => {
        event.preventDefault();

        post(basePath, {
            preserveScroll: true,
            onSuccess: () => {
                reset();
                onOpenChange(false);
            },
        });
    };

    return (
        <Dialog
            open={true}
            onOpenChange={(next) => {
                if (!next) {
                    onOpenChange(false);
                }
            }}
        >
            <DialogContent className="w-full sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>Tambah Kategori Layanan</DialogTitle>
                    <DialogDescription>Slug dibuat otomatis dari nama.</DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="grid gap-4">
                    <div className="grid gap-2">
                        <Label htmlFor="category-create-name" isRequired>
                            Nama
                        </Label>
                        <Input
                            id="category-create-name"
                            type="text"
                            value={data.name}
                            onChange={(event) => setData('name', event.target.value)}
                            autoComplete="off"
                            autoFocus
                            required
                        />
                        {errors.name && <p className="text-sm text-destructive">{errors.name}</p>}
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                            disabled={processing}
                        >
                            Batal
                        </Button>
                        <Button type="submit" disabled={processing}>
                            {processing ? 'Menyimpan…' : 'Simpan'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function CategoryEditDialog({ editId, basePath, onClose }) {
    const { data, setData, patch, processing, errors } = useForm({
        name: '',
    });
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);
    const [slug, setSlug] = useState('');

    useEffect(() => {
        const controller = new AbortController();
        let active = true;

        setLoading(true);
        setError(null);
        setSlug('');

        const loadCategory = async () => {
            try {
                const response = await fetch(`${basePath}/${editId}/edit`, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });

                if (!response.ok) {
                    throw new Error('Gagal memuat data kategori.');
                }

                const payload = await response.json();

                if (!active) {
                    return;
                }

                const category = payload?.category ?? null;

                setSlug(category?.slug ?? '');
                setData('name', category?.name ?? '');
                setLoading(false);
            } catch (fetchError) {
                if (!active || fetchError?.name === 'AbortError') {
                    return;
                }

                setError('Gagal memuat data kategori.');
                setLoading(false);
            }
        };

        void loadCategory();

        return () => {
            active = false;
            controller.abort();
        };
    }, [basePath, editId, setData]);

    const submit = (event) => {
        event.preventDefault();

        patch(`${basePath}/${editId}`, {
            preserveScroll: true,
            onSuccess: onClose,
        });
    };

    return (
        <Dialog
            open={true}
            onOpenChange={(next) => {
                if (!next) {
                    onClose();
                }
            }}
        >
            <DialogContent className="w-full sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>Edit Kategori Layanan #{editId}</DialogTitle>
                    <DialogDescription>
                        {loading
                            ? 'Memuat data kategori.'
                            : error
                              ? 'Data kategori gagal dimuat.'
                              : `Slug saat ini: ${slug || '-'}`}
                    </DialogDescription>
                </DialogHeader>
                {loading ? (
                    <p className="py-6 text-center text-sm text-muted-foreground">Memuat data...</p>
                ) : error ? (
                    <Alert variant="destructive">Gagal memuat data kategori.</Alert>
                ) : (
                    <form onSubmit={submit} className="grid gap-4">
                        <div className="grid gap-2">
                            <Label htmlFor="category-edit-name" isRequired>
                                Nama
                            </Label>
                            <Input
                                id="category-edit-name"
                                type="text"
                                value={data.name}
                                onChange={(event) => setData('name', event.target.value)}
                                autoComplete="off"
                                autoFocus
                                required
                            />
                            {errors.name && <p className="text-sm text-destructive">{errors.name}</p>}
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={onClose} disabled={processing}>
                                Batal
                            </Button>
                            <Button type="submit" disabled={processing}>
                                {processing ? 'Menyimpan…' : 'Simpan'}
                            </Button>
                        </DialogFooter>
                    </form>
                )}
            </DialogContent>
        </Dialog>
    );
}

export default function ServiceCategoriesIndex({
    categories,
    filters = {},
    queries = {},
    rowsOptions = DEFAULT_ROWS_OPTIONS,
    openEditId = null,
}) {
    const page = usePage();
    const confirm = useConfirm();
    const basePath = (page.url ?? '/admin/service-category').split('?')[0];
    const rows = categories?.data ?? [];
    const links = categories?.links ?? [];
    const resolvedRowsOptions =
        Array.isArray(rowsOptions) && rowsOptions.length > 0 ? rowsOptions : DEFAULT_ROWS_OPTIONS;
    const filtersRows = String(filters.rows ?? '').trim() || DEFAULT_ROWS;
    const hasRowsInUrl = hasRowsInQuery(page.url);
    const initialSavedRows = readSavedRows(resolvedRowsOptions);
    const initialRows = hasRowsInUrl ? filtersRows : initialSavedRows || filtersRows;
    const { formRef, loading, onSubmit, onChange, submitNow } = useLiveFilterForm({ debounce: 200 });

    const [rowsPerPage, setRowsPerPage] = useState(initialRows);
    const [createOpen, setCreateOpen] = useState(false);
    const [editOpen, setEditOpen] = useState(false);
    const [editId, setEditId] = useState(null);
    const [selectedIds, setSelectedIds] = useState([]);
    const [processing, setProcessing] = useState(false);
    const [orderedRows, setOrderedRowsState] = useState(rows);
    const [draggedId, setDraggedIdState] = useState(null);
    const [dragOverId, setDragOverIdState] = useState(null);
    const [reorderSaving, setReorderSaving] = useState(false);
    const selectAllRef = useRef(null);
    const rowsInputRef = useRef(null);
    const rowsHydratedRef = useRef(false);
    const previousFiltersRowsRef = useRef(filtersRows);
    const orderedRowsRef = useRef(rows);
    const savedRowsRef = useRef(rows);
    const rowsRef = useRef(rows);
    const draggedIdRef = useRef(null);
    const dragOverIdRef = useRef(null);
    const dragActiveRef = useRef(false);
    const pointerIdRef = useRef(null);
    const reorderSavingRef = useRef(false);
    const openEditFromPropRef = useRef(false);

    rowsRef.current = rows;

    const rowsKey = rows.map((row) => row.id).join(',');
    const currentUrl = page.url ?? basePath;
    const allSelected = rows.length > 0 && rows.every((entry) => selectedIds.includes(entry.id));
    const someSelected = selectedIds.length > 0 && !allSelected;
    const dragDisabled = processing || reorderSaving || orderedRows.length <= 1;

    useEffect(() => {
        if (!rowsHydratedRef.current || previousFiltersRowsRef.current === filtersRows) {
            return;
        }

        previousFiltersRowsRef.current = filtersRows;
        setRowsPerPage(filtersRows);

        if (rowsInputRef.current) {
            rowsInputRef.current.value = filtersRows;
        }
    }, [filtersRows]);

    useEffect(() => {
        if (rowsHydratedRef.current) {
            return;
        }

        rowsHydratedRef.current = true;

        const urlHasRows = hasRowsInQuery(page.url);
        const savedRows = readSavedRows(resolvedRowsOptions);
        const targetRows = urlHasRows ? filtersRows : savedRows || filtersRows;

        if (urlHasRows) {
            saveRowsPreference(filtersRows);
        }

        setRowsPerPage(targetRows);

        if (rowsInputRef.current) {
            rowsInputRef.current.value = targetRows;
        }

        if (targetRows !== filtersRows) {
            submitNow();
        }
    }, [filtersRows, page.url, resolvedRowsOptions, submitNow]);

    useEffect(() => {
        setSelectedIds((previous) => (previous.length === 0 ? previous : []));
        setProcessing(false);
    }, [rowsKey, currentUrl]);

    useEffect(() => {
        const nextRows = rowsRef.current;

        savedRowsRef.current = nextRows;

        if (dragActiveRef.current) {
            return;
        }

        orderedRowsRef.current = nextRows;
        setOrderedRowsState(nextRows);
    }, [rowsKey, currentUrl]);

    const setOrderedRows = (nextRows) => {
        const resolved = typeof nextRows === 'function' ? nextRows(orderedRowsRef.current) : nextRows;

        orderedRowsRef.current = resolved;
        setOrderedRowsState(resolved);
    };

    const setDraggedId = (id) => {
        draggedIdRef.current = id;
        setDraggedIdState(id);
    };

    const setDragOverId = (id) => {
        dragOverIdRef.current = id;
        setDragOverIdState(id);
    };

    const clearDragState = () => {
        dragActiveRef.current = false;
        pointerIdRef.current = null;
        setDraggedId(null);
        setDragOverId(null);
    };

    const applyRows = (value) => {
        const next = String(value);
        saveRowsPreference(next);
        setRowsPerPage(next);

        if (rowsInputRef.current) {
            rowsInputRef.current.value = next;
        }

        submitNow();
    };

    const moveRow = (list, activeId, targetId) => {
        const fromIndex = list.findIndex((row) => row.id === activeId);
        const toIndex = list.findIndex((row) => row.id === targetId);

        if (fromIndex === -1 || toIndex === -1 || fromIndex === toIndex) {
            return list;
        }

        const next = [...list];
        const [moved] = next.splice(fromIndex, 1);
        next.splice(toIndex, 0, moved);

        return next;
    };

    const persistOrder = async (nextRows, previousRows) => {
        if (reorderSavingRef.current || processing) {
            return;
        }

        reorderSavingRef.current = true;
        setReorderSaving(true);

        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
        const rollbackOrder = () => {
            orderedRowsRef.current = previousRows;
            setOrderedRowsState(previousRows);
            savedRowsRef.current = previousRows;
        };

        try {
            const response = await fetch(`${basePath}/reorder`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': csrfToken,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ ids: nextRows.map((row) => row.id) }),
            });
            const data = await response.json().catch(() => null);

            if (response.ok && data?.status === true) {
                savedRowsRef.current = nextRows;
                toast.success(data.message ?? 'Urutan kategori berhasil disimpan.');
                return;
            }

            rollbackOrder();
            const message =
                data?.errors?.ids?.[0] ??
                data?.message ??
                (response.status === 419
                    ? 'Sesi telah berakhir. Muat ulang halaman lalu coba lagi.'
                    : 'Gagal menyimpan urutan kategori.');
            toast.error(message);
        } catch {
            rollbackOrder();
            toast.error('Gagal menyimpan urutan kategori.');
        } finally {
            reorderSavingRef.current = false;
            setReorderSaving(false);
        }
    };

    const completeReorder = (activeId, targetId) => {
        const currentRows = orderedRowsRef.current;
        const nextRows = activeId != null && targetId != null ? moveRow(currentRows, activeId, targetId) : currentRows;
        const previousRows = savedRowsRef.current;

        clearDragState();

        if (nextRows === currentRows) {
            return;
        }

        const finalIds = nextRows.map((row) => row.id);
        const initialIds = previousRows.map((row) => row.id);

        if (finalIds.join(',') === initialIds.join(',')) {
            return;
        }

        setOrderedRows(nextRows);
        persistOrder(nextRows, previousRows);
    };

    const handlePointerDown = (event, id) => {
        if (dragDisabled || reorderSavingRef.current || event.button !== 0) {
            return;
        }

        event.preventDefault();
        event.currentTarget.focus?.();

        dragActiveRef.current = true;
        pointerIdRef.current = event.pointerId;
        setDraggedId(id);
        setDragOverId(null);

        try {
            event.currentTarget.setPointerCapture?.(event.pointerId);
        } catch {
            // Pointer capture tidak tersedia: handler tetap menerima event selama pointer di atas handle.
        }
    };

    const handlePointerMove = (event) => {
        if (!dragActiveRef.current) {
            return;
        }

        if (pointerIdRef.current !== null && event.pointerId !== pointerIdRef.current) {
            return;
        }

        const rowElements = document.querySelectorAll('[data-category-row-id]');

        if (rowElements.length === 0) {
            return;
        }

        const rowsById = new Map(orderedRowsRef.current.map((row) => [String(row.id), row.id]));
        let targetAttr = null;
        let firstAttr = null;
        let lastAttr = null;

        rowElements.forEach((element) => {
            const rect = element.getBoundingClientRect();
            const attr = element.getAttribute('data-category-row-id');

            if (firstAttr === null) {
                firstAttr = attr;
            }

            lastAttr = attr;

            if (event.clientY >= rect.top && event.clientY <= rect.bottom) {
                targetAttr = attr;
            }
        });

        if (targetAttr === null) {
            const firstRect = rowElements[0].getBoundingClientRect();
            const lastRect = rowElements[rowElements.length - 1].getBoundingClientRect();

            if (event.clientY < firstRect.top) {
                targetAttr = firstAttr;
            } else if (event.clientY > lastRect.bottom) {
                targetAttr = lastAttr;
            } else {
                // Pointer berada di celah antar baris: pilih baris terdekat.
                let nearestDistance = Number.POSITIVE_INFINITY;

                rowElements.forEach((element) => {
                    const rect = element.getBoundingClientRect();
                    const distance = Math.min(Math.abs(event.clientY - rect.top), Math.abs(event.clientY - rect.bottom));

                    if (distance < nearestDistance) {
                        nearestDistance = distance;
                        targetAttr = element.getAttribute('data-category-row-id');
                    }
                });
            }
        }

        const nextId = rowsById.has(String(targetAttr)) ? rowsById.get(String(targetAttr)) : null;

        if (nextId === null) {
            return;
        }

        // Jangan reorder array/DOM saat drag berlangsung: hanya tandai target.
        if (dragOverIdRef.current !== nextId) {
            setDragOverId(nextId);
        }
    };

    const handlePointerUp = (event) => {
        if (!dragActiveRef.current) {
            return;
        }

        if (pointerIdRef.current !== null && event.pointerId !== pointerIdRef.current) {
            return;
        }

        try {
            event.currentTarget.releasePointerCapture?.(event.pointerId);
        } catch {
            // Abaikan bila capture sudah tidak aktif.
        }

        const activeId = draggedIdRef.current;
        const targetId = dragOverIdRef.current;

        completeReorder(activeId, targetId);
    };

    const handlePointerCancel = (event) => {
        if (!dragActiveRef.current) {
            return;
        }

        if (pointerIdRef.current !== null && event.pointerId !== pointerIdRef.current) {
            return;
        }

        try {
            event.currentTarget.releasePointerCapture?.(event.pointerId);
        } catch {
            // Abaikan bila capture sudah tidak aktif.
        }

        clearDragState();
    };

    const handleHandleKeyDown = (event, id) => {
        if (event.key !== 'ArrowUp' && event.key !== 'ArrowDown') {
            return;
        }

        const currentRows = orderedRowsRef.current;

        if (dragDisabled || processing || reorderSavingRef.current || currentRows.length <= 1) {
            return;
        }

        const index = currentRows.findIndex((row) => row.id === id);

        if (index === -1) {
            return;
        }

        const targetIndex = event.key === 'ArrowUp' ? index - 1 : index + 1;

        if (targetIndex < 0 || targetIndex >= currentRows.length) {
            return;
        }

        event.preventDefault();

        const nextRows = [...currentRows];
        const [moved] = nextRows.splice(index, 1);
        nextRows.splice(targetIndex, 0, moved);
        setOrderedRows(nextRows);

        const nextIds = nextRows.map((row) => row.id);
        const previousRows = savedRowsRef.current;
        const initialIds = previousRows.map((row) => row.id);

        if (nextIds.join(',') !== initialIds.join(',')) {
            persistOrder(nextRows, previousRows);
        }
    };

    useEffect(() => {
        if (selectAllRef.current) {
            selectAllRef.current.indeterminate = someSelected;
        }
    }, [someSelected]);

    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    const clearModalQueryParam = (key) => {
        if (typeof window === 'undefined') {
            return;
        }

        const url = new URL(window.location.href);

        if (!url.searchParams.has(key)) {
            return;
        }

        url.searchParams.delete(key);
        window.history.replaceState(window.history.state, '', `${url.pathname}${url.search}${url.hash}`);
    };

    const openCreate = () => {
        setEditOpen(false);
        setEditId(null);
        setCreateOpen(true);
        clearModalQueryParam('edit');
    };

    const openEdit = (id) => {
        setCreateOpen(false);
        setEditId(id);
        setEditOpen(true);
    };

    const closeEdit = () => {
        setEditOpen(false);
        setEditId(null);
        clearModalQueryParam('edit');
    };

    useEffect(() => {
        if (openEditFromPropRef.current) {
            return;
        }

        const id = Number(openEditId);

        if (!Number.isInteger(id) || id <= 0) {
            return;
        }

        openEditFromPropRef.current = true;
        openEdit(id);
    }, [openEditId]);

    const destroy = (category) => {
        confirm({
            title: 'Hapus Kategori Layanan',
            description: `Hapus kategori ${category.name}? Semua layanan dalam kategori ini juga ikut terhapus.`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`${basePath}/${category.id}`, { preserveScroll: true });
            },
        });
    };

    const toggleAll = (checked) => {
        setSelectedIds(checked ? rows.map((entry) => entry.id) : []);
    };

    const toggleRow = (id, checked) => {
        setSelectedIds((previous) => {
            if (checked) {
                return previous.includes(id) ? previous : [...previous, id];
            }

            return previous.filter((value) => value !== id);
        });
    };

    const bulkDestroy = () => {
        if (processing || reorderSaving || selectedIds.length === 0) {
            return;
        }

        confirm({
            title: 'Hapus Kategori Layanan',
            description: `Hapus ${selectedIds.length} kategori terpilih? Semua layanan dalam kategori ini juga ikut terhapus.`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.post(
                    '/admin/service-category/bulk-delete',
                    { ids: selectedIds },
                    {
                        preserveScroll: true,
                        onStart: () => setProcessing(true),
                        onFinish: () => setProcessing(false),
                        onSuccess: () => setSelectedIds([]),
                        onError: (errors) => {
                            const first = Object.values(errors ?? {})[0];
                            toast.error(typeof first === 'string' ? first : 'Gagal menghapus kategori terpilih.');
                        },
                    },
                );
            },
        });
    };

    return (
        <AdminLayout title="Kategori Layanan" breadcrumbs={[{ label: 'Kategori Layanan', href: basePath }]}>
            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">Kategori Layanan</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {categories?.total ? `${formatNumber(categories.total)} kategori ditemukan.` : ''}{' '}
                            {queries.total !== undefined && (
                                <>
                                    Total kategori: {formatNumber(queries.total)} · Layanan terikat: {formatNumber(queries.services)} · Kategori
                                    terpakai: {formatNumber(queries.with_services)}
                                </>
                            )}
                        </p>
                    </div>
                    <Button type="button" onClick={openCreate}>
                        <Plus className="h-4 w-4" aria-hidden="true" />
                        Tambah Kategori
                    </Button>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Kategori</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <input ref={rowsInputRef} type="hidden" name="rows" defaultValue={rowsPerPage} />
                            <div className="grid min-w-52 flex-1 gap-2">
                                <Label htmlFor="category-search">Cari nama kategori</Label>
                                <Input
                                    id="category-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Ketik nama kategori…"
                                    autoComplete="off"
                                />
                            </div>
                            {/* Select Radix memicu event change native yang bubble;
                                submit sudah dilakukan eksplisit oleh applyRows sehingga
                                event itu tidak diteruskan ke onChange form. */}
                            <div
                                className="grid w-32 shrink-0 gap-2"
                                onChange={(event) => event.stopPropagation()}
                            >
                                <Label htmlFor="category-rows">Baris</Label>
                                <Select value={String(rowsPerPage)} onValueChange={applyRows}>
                                    <SelectTrigger id="category-rows">
                                        <SelectValue placeholder="Per Halaman" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {resolvedRowsOptions.map((option) => (
                                            <SelectItem key={option} value={String(option)}>
                                                {option}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="flex items-center gap-2">
                                <Button type="submit">Filter</Button>
                                <Button variant="outline" asChild>
                                    <Link href={basePath}>
                                        <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                        Reset
                                    </Link>
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-3">
                        <div className="space-y-1">
                            <CardTitle>Daftar Kategori Layanan</CardTitle>
                            <p className="text-xs text-muted-foreground">
                                Seret ikon atau gunakan tombol panah atas/bawah pada handle untuk mengubah urutan kategori.
                            </p>
                        </div>
                        {selectedIds.length > 0 && (
                            <div className="flex items-center gap-2">
                                <span className="text-sm text-muted-foreground">{selectedIds.length} dipilih</span>
                                <Button
                                    type="button"
                                    variant="destructive"
                                    size="sm"
                                    onClick={bulkDestroy}
                                    disabled={processing || reorderSaving}
                                >
                                    <Trash2 className="h-4 w-4" aria-hidden="true" />
                                    {processing ? 'Menghapus…' : 'Hapus'}
                                </Button>
                            </div>
                        )}
                    </CardHeader>
                    <CardContent>
                        <TableLoadingOverlay loading={loading}>
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead className="w-10">
                                            <span className="sr-only">Urutan</span>
                                        </TableHead>
                                        <TableHead className="w-10">
                                            <input
                                                ref={selectAllRef}
                                                type="checkbox"
                                                className="h-4 w-4 cursor-pointer align-middle accent-primary disabled:cursor-not-allowed"
                                                checked={allSelected}
                                                onChange={(event) => toggleAll(event.target.checked)}
                                                disabled={rows.length === 0 || processing}
                                                aria-label="Pilih semua kategori layanan"
                                            />
                                        </TableHead>
                                        <TableHead className="w-[10%]">ID</TableHead>
                                        <TableHead>Nama</TableHead>
                                        <TableHead>Slug</TableHead>
                                        <TableHead>Jumlah Layanan</TableHead>
                                        <TableHead className="w-[20%] text-center">Aksi</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {orderedRows.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan="7" className="h-24 text-center text-muted-foreground">
                                                Belum ada kategori layanan.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        orderedRows.map((category) => {
                                            const isDragged = draggedId === category.id;
                                            const isDragOver =
                                                Boolean(draggedId) && dragOverId === category.id && draggedId !== category.id;

                                            return (
                                                <TableRow
                                                    key={category.id}
                                                    data-category-row-id={String(category.id)}
                                                    data-state={selectedIds.includes(category.id) ? 'selected' : undefined}
                                                    className={cn(
                                                        isDragged && 'opacity-50',
                                                        isDragOver && 'bg-primary/5 hover:bg-primary/5',
                                                    )}
                                                >
                                                    <TableCell>
                                                        <span
                                                            role="button"
                                                            tabIndex={dragDisabled ? -1 : 0}
                                                            onPointerDown={(event) => handlePointerDown(event, category.id)}
                                                            onPointerMove={handlePointerMove}
                                                            onPointerUp={handlePointerUp}
                                                            onPointerCancel={handlePointerCancel}
                                                            onKeyDown={(event) => handleHandleKeyDown(event, category.id)}
                                                            title={
                                                                dragDisabled
                                                                    ? 'Urutan kategori tidak dapat diubah saat ini'
                                                                    : `Seret atau tekan panah atas/bawah untuk mengubah urutan kategori ${category.name ?? category.id}`
                                                            }
                                                            aria-label={
                                                                dragDisabled
                                                                    ? `Urutan kategori ${category.name ?? category.id} tidak dapat diubah saat ini`
                                                                    : `Ubah urutan kategori ${category.name ?? category.id} dengan seret atau tombol panah atas/bawah`
                                                            }
                                                            aria-disabled={dragDisabled}
                                                            aria-roledescription="pegangan urutan"
                                                            className={cn(
                                                                'inline-flex h-8 w-8 touch-none select-none items-center justify-center rounded-md text-muted-foreground transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                                                                dragDisabled
                                                                    ? 'cursor-not-allowed opacity-40'
                                                                    : 'cursor-grab active:cursor-grabbing',
                                                            )}
                                                        >
                                                            <GripVertical className="h-4 w-4" aria-hidden="true" />
                                                        </span>
                                                    </TableCell>
                                                    <TableCell>
                                                        <input
                                                            type="checkbox"
                                                            className="h-4 w-4 cursor-pointer align-middle accent-primary disabled:cursor-not-allowed"
                                                            checked={selectedIds.includes(category.id)}
                                                            onChange={(event) => toggleRow(category.id, event.target.checked)}
                                                            disabled={processing}
                                                            aria-label={`Pilih kategori ${category.name ?? category.id}`}
                                                        />
                                                    </TableCell>
                                                    <TableCell>{displayValue(category.id)}</TableCell>
                                                    <TableCell className="font-medium text-foreground">
                                                        {displayValue(category.name)}
                                                    </TableCell>
                                                    <TableCell>{displayValue(category.slug)}</TableCell>
                                                    <TableCell>
                                                        <Badge variant="secondary">{formatNumber(category.services_count)}</Badge>
                                                    </TableCell>
                                                    <TableCell>
                                                        <div className="flex items-center justify-center gap-1.5">
                                                            <Button
                                                                type="button"
                                                                variant="outline"
                                                                size="icon"
                                                                onClick={() => openEdit(category.id)}
                                                                title="Edit"
                                                                aria-label="Edit"
                                                            >
                                                                <Pencil className="h-4 w-4" aria-hidden="true" />
                                                            </Button>
                                                            <Button
                                                                type="button"
                                                                variant="destructive"
                                                                size="icon"
                                                                onClick={() => destroy(category)}
                                                                title="Hapus"
                                                                aria-label="Hapus"
                                                            >
                                                                <Trash2 className="h-4 w-4" aria-hidden="true" />
                                                            </Button>
                                                        </div>
                                                    </TableCell>
                                                </TableRow>
                                            );
                                        })
                                    )}
                                </TableBody>
                            </Table>

                            <div className="flex flex-wrap items-center justify-between gap-3 pt-4">
                                <Pagination links={links} />
                                {categories?.total !== undefined && (
                                    <span className="text-sm text-muted-foreground">Total data: {formatNumber(categories.total)}</span>
                                )}
                            </div>
                        </TableLoadingOverlay>
                    </CardContent>
                </Card>
            </div>

            {createOpen && <CategoryCreateDialog basePath={basePath} onOpenChange={setCreateOpen} />}
            {editOpen && editId !== null && (
                <CategoryEditDialog key={editId} editId={editId} basePath={basePath} onClose={closeEdit} />
            )}
        </AdminLayout>
    );
}
