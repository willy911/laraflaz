import { Link, router, useForm, usePage } from '@inertiajs/react';
import { GripVertical, Pencil, Plus, RotateCcw, Trash2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Checkbox } from '../../../components/ui/checkbox.jsx';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../../../components/ui/select.jsx';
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

function buildListQuery(search, rows) {
    const params = new URLSearchParams();
    const normalizedSearch = String(search ?? '').trim();

    if (normalizedSearch !== '') {
        params.set('search', normalizedSearch);
    }

    const normalizedRows = String(rows ?? '').trim();

    if (normalizedRows !== '') {
        params.set('rows', normalizedRows);
    }

    const queryString = params.toString();

    return queryString !== '' ? `?${queryString}` : '';
}

function CategoryCreateDialog({ basePath, listQuery = '', onOpenChange }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        name: '',
    });

    const submit = (event) => {
        event.preventDefault();

        post(`${basePath}${listQuery}`, {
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

function CategoryEditDialog({ editId, basePath, listQuery = '', onClose }) {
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

        patch(`${basePath}/${editId}${listQuery}`, {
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
    const resolvedRowsOptions =
        Array.isArray(rowsOptions) && rowsOptions.length > 0 ? rowsOptions : DEFAULT_ROWS_OPTIONS;
    const filtersRows = String(filters.rows ?? '').trim() || DEFAULT_ROWS;
    const hasRowsInUrl = hasRowsInQuery(page.url);
    const initialSavedRows = readSavedRows(resolvedRowsOptions);
    const initialRows = hasRowsInUrl ? filtersRows : initialSavedRows || filtersRows;
    const { formRef, loading, onSubmit, onChange, submitNow } = useLiveFilterForm({ debounce: 200 });

    const [rowsPerPage, setRowsPerPage] = useState(initialRows);
    const listQuery = buildListQuery(filters.search, rowsPerPage);
    const [createOpen, setCreateOpen] = useState(false);
    const [editOpen, setEditOpen] = useState(false);
    const [editId, setEditId] = useState(null);
    const [selectedIds, setSelectedIds] = useState([]);
    const [processing, setProcessing] = useState(false);
    const [orderedRows, setOrderedRowsState] = useState(rows);
    const [reorderSaving, setReorderSaving] = useState(false);
    const rowsInputRef = useRef(null);
    const rowsHydratedRef = useRef(false);
    const previousFiltersRowsRef = useRef(filtersRows);
    const orderedRowsRef = useRef(rows);
    const savedRowsRef = useRef(rows);
    const rowsRef = useRef(rows);
    const reorderSavingRef = useRef(false);
    const openEditFromPropRef = useRef(false);

    rowsRef.current = rows;

    const rowsKey = rows.map((row) => row.id).join(',');
    const currentUrl = page.url ?? basePath;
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
        orderedRowsRef.current = nextRows;
        setOrderedRowsState(nextRows);
    }, [rowsKey, currentUrl]);

    const setOrderedRows = (nextRows) => {
        const resolved = typeof nextRows === 'function' ? nextRows(orderedRowsRef.current) : nextRows;

        orderedRowsRef.current = resolved;
        setOrderedRowsState(resolved);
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

    const handleRowReorder = (orderedIds) => {
        if (dragDisabled || reorderSavingRef.current) {
            return;
        }

        const currentRows = orderedRowsRef.current;
        const rowsById = new Map(currentRows.map((row) => [String(row.id), row]));
        const nextRows = orderedIds.map((id) => rowsById.get(String(id))).filter(Boolean);

        if (nextRows.length !== currentRows.length) {
            return;
        }

        const sameAsCurrent = nextRows.every((row, index) => row.id === currentRows[index]?.id);

        if (sameAsCurrent) {
            return;
        }

        const previousRows = savedRowsRef.current;
        setOrderedRows(nextRows);

        const finalIds = nextRows.map((row) => row.id);
        const initialIds = previousRows.map((row) => row.id);

        if (finalIds.join(',') !== initialIds.join(',')) {
            persistOrder(nextRows, previousRows);
        }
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
                router.delete(`${basePath}/${category.id}${listQuery}`, { preserveScroll: true });
            },
        });
    };

    const rowSelection = Object.fromEntries(selectedIds.map((id) => [String(id), true]));

    const handleRowSelectionChange = (selection) => {
        const nextIds = Object.keys(selection ?? {})
            .filter((key) => selection[key])
            .map((key) => (/^\d+$/.test(key) ? Number(key) : key));

        setSelectedIds(nextIds);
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
                    `/admin/service-category/bulk-delete${listQuery}`,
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

    const columns = [
        {
            id: 'drag',
            header: () => <span className="sr-only">Urutan</span>,
            cell: ({ row }) => {
                const category = row.original;

                return (
                    <span
                        role="button"
                        tabIndex={dragDisabled ? -1 : 0}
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
                                : 'drag-handle cursor-grab active:cursor-grabbing',
                        )}
                    >
                        <GripVertical className="h-4 w-4" aria-hidden="true" />
                    </span>
                );
            },
            enableSorting: false,
            enableHiding: false,
            width: '40px',
        },
        {
            id: 'select',
            header: ({ table }) => (
                <Checkbox
                    checked={
                        table.getIsAllPageRowsSelected()
                            ? true
                            : table.getIsSomePageRowsSelected()
                              ? 'indeterminate'
                              : false
                    }
                    onCheckedChange={(checked) => table.toggleAllPageRowsSelected(Boolean(checked))}
                    disabled={rows.length === 0 || processing}
                    aria-label="Pilih semua kategori layanan"
                />
            ),
            cell: ({ row }) => (
                <Checkbox
                    checked={row.getIsSelected()}
                    onCheckedChange={(checked) => row.toggleSelected(Boolean(checked))}
                    disabled={processing}
                    aria-label={`Pilih kategori ${row.original.name ?? row.original.id}`}
                />
            ),
            enableSorting: false,
            enableHiding: false,
            width: '40px',
        },
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => displayValue(row.original.id),
            enableSorting: false,
            width: '10%',
        },
        {
            id: 'name',
            accessorKey: 'name',
            headerName: 'Nama',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Nama" />,
            cell: ({ row }) => (
                <span className="font-medium text-foreground">{displayValue(row.original.name)}</span>
            ),
            enableSorting: false,
        },
        {
            id: 'slug',
            accessorKey: 'slug',
            headerName: 'Slug',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Slug" />,
            cell: ({ row }) => displayValue(row.original.slug),
            enableSorting: false,
        },
        {
            id: 'services_count',
            accessorKey: 'services_count',
            headerName: 'Jumlah Layanan',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Jumlah Layanan" />,
            cell: ({ row }) => <Badge variant="secondary">{formatNumber(row.original.services_count)}</Badge>,
            enableSorting: false,
        },
        {
            id: 'actions',
            headerName: 'Aksi',
            header: () => <div className="text-center">Aksi</div>,
            cell: ({ row }) => {
                const category = row.original;

                return (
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
                );
            },
            enableSorting: false,
            enableHiding: false,
            width: '20%',
        },
    ];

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
                        <DataTable
                            columns={columns}
                            data={orderedRows}
                            tableData={categories}
                            isLoading={loading}
                            emptyText="Belum ada kategori layanan."
                            showSearch={false}
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            card={false}
                            storageKey="table_service_categories_index"
                            tableState={{ sorting: [] }}
                            rowSelection={rowSelection}
                            onRowSelectionChange={handleRowSelectionChange}
                            draggableRows
                            onRowReorder={handleRowReorder}
                            getRowId={(row) => String(row.id)}
                        />
                    </CardContent>
                </Card>
            </div>

            {createOpen && (
                <CategoryCreateDialog basePath={basePath} listQuery={listQuery} onOpenChange={setCreateOpen} />
            )}
            {editOpen && editId !== null && (
                <CategoryEditDialog
                    key={editId}
                    editId={editId}
                    basePath={basePath}
                    listQuery={listQuery}
                    onClose={closeEdit}
                />
            )}
        </AdminLayout>
    );
}
