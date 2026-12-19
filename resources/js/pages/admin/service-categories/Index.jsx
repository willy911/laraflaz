import { Link, router, usePage } from '@inertiajs/react';
import { GripVertical, Pencil, Plus, RotateCcw, Trash2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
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

function paginationLabel(label) {
    return String(label ?? '')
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

export default function ServiceCategoriesIndex({ categories, filters = {}, queries = {} }) {
    const page = usePage();
    const confirm = useConfirm();
    const basePath = (page.url ?? '/admin/service-category').split('?')[0];
    const rows = categories?.data ?? [];
    const links = categories?.links ?? [];
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    const [selectedIds, setSelectedIds] = useState([]);
    const [processing, setProcessing] = useState(false);
    const [orderedRows, setOrderedRowsState] = useState(rows);
    const [draggedId, setDraggedIdState] = useState(null);
    const [dragOverId, setDragOverIdState] = useState(null);
    const [reorderSaving, setReorderSaving] = useState(false);
    const selectAllRef = useRef(null);
    const orderedRowsRef = useRef(rows);
    const rowsRef = useRef(rows);
    const draggedIdRef = useRef(null);
    const dragOverIdRef = useRef(null);
    const dragActiveRef = useRef(false);
    const dragPreviousRowsRef = useRef(null);
    const reorderSavingRef = useRef(false);

    rowsRef.current = rows;

    const rowsKey = rows.map((row) => row.id).join(',');
    const currentUrl = page.url ?? basePath;
    const allSelected = rows.length > 0 && rows.every((entry) => selectedIds.includes(entry.id));
    const someSelected = selectedIds.length > 0 && !allSelected;

    useEffect(() => {
        setSelectedIds((previous) => (previous.length === 0 ? previous : []));
        setProcessing(false);
    }, [rowsKey, currentUrl]);

    useEffect(() => {
        if (dragActiveRef.current) {
            return;
        }

        const nextRows = rowsRef.current;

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
        dragPreviousRowsRef.current = null;
        setDraggedId(null);
        setDragOverId(null);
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

    const persistOrder = (nextIds, previousRows) => {
        if (reorderSavingRef.current || processing) {
            return;
        }

        reorderSavingRef.current = true;
        setReorderSaving(true);

        router.post(
            `${basePath}/reorder`,
            { ids: nextIds },
            {
                preserveScroll: true,
                preserveState: true,
                onFinish: () => {
                    reorderSavingRef.current = false;
                    setReorderSaving(false);
                },
                onError: (errors) => {
                    orderedRowsRef.current = previousRows;
                    setOrderedRowsState(previousRows);
                    const first = Object.values(errors ?? {})[0];
                    toast.error(typeof first === 'string' ? first : 'Gagal menyimpan urutan kategori.');
                },
            },
        );
    };

    const handleDragStart = (event, id) => {
        if (processing || reorderSavingRef.current || orderedRowsRef.current.length <= 1) {
            event.preventDefault();
            return;
        }

        dragActiveRef.current = true;
        dragPreviousRowsRef.current = rowsRef.current;
        setDraggedId(id);
        setDragOverId(null);

        if (event.dataTransfer) {
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', String(id));
        }
    };

    const handleDragOver = (event, targetId) => {
        const activeId = draggedIdRef.current;

        if (!activeId || activeId === targetId || processing || reorderSavingRef.current) {
            return;
        }

        event.preventDefault();

        if (event.dataTransfer) {
            event.dataTransfer.dropEffect = 'move';
        }

        if (dragOverIdRef.current !== targetId) {
            setDragOverId(targetId);
            setOrderedRows(moveRow(orderedRowsRef.current, activeId, targetId));
        }
    };

    const handleDrop = (event, targetId) => {
        event.preventDefault();

        const activeId = draggedIdRef.current;

        if (!activeId) {
            return;
        }

        const previousRows = dragPreviousRowsRef.current ?? rowsRef.current;
        const currentRows = orderedRowsRef.current;
        const nextRows = moveRow(currentRows, activeId, targetId);

        if (nextRows !== currentRows) {
            setOrderedRows(nextRows);
        }

        const finalIds = nextRows.map((row) => row.id);
        const initialIds = previousRows.map((row) => row.id);

        clearDragState();

        if (finalIds.join(',') !== initialIds.join(',')) {
            persistOrder(finalIds, previousRows);
        }
    };

    const handleDragEnd = () => {
        // Drag dibatalkan/dilepas di luar baris: kembalikan urutan lokal ke kondisi server.
        if (draggedIdRef.current !== null && dragPreviousRowsRef.current) {
            const previousRows = dragPreviousRowsRef.current;

            orderedRowsRef.current = previousRows;
            setOrderedRowsState(previousRows);
        }

        clearDragState();
    };

    const handleHandleKeyDown = (event, id) => {
        if (event.key !== 'ArrowUp' && event.key !== 'ArrowDown') {
            return;
        }

        const currentRows = orderedRowsRef.current;

        if (processing || reorderSavingRef.current || currentRows.length <= 1) {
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
        const previousRows = rowsRef.current;
        const initialIds = previousRows.map((row) => row.id);

        if (nextIds.join(',') !== initialIds.join(',')) {
            persistOrder(nextIds, previousRows);
        }
    };

    useEffect(() => {
        if (selectAllRef.current) {
            selectAllRef.current.indeterminate = someSelected;
        }
    }, [someSelected]);

    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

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
                    <Button asChild>
                        <Link href={`${basePath}/create`}>
                            <Plus className="h-4 w-4" aria-hidden="true" />
                            Tambah Kategori
                        </Link>
                    </Button>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Kategori</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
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
                            <p className="text-xs text-muted-foreground">Seret ikon untuk mengubah urutan kategori.</p>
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
                                            const dragDisabled = processing || reorderSaving || orderedRows.length <= 1;
                                            const isDragged = draggedId === category.id;
                                            const isDragOver =
                                                Boolean(draggedId) && dragOverId === category.id && draggedId !== category.id;

                                            return (
                                                <TableRow
                                                    key={category.id}
                                                    data-state={selectedIds.includes(category.id) ? 'selected' : undefined}
                                                    onDragOver={(event) => handleDragOver(event, category.id)}
                                                    onDrop={(event) => handleDrop(event, category.id)}
                                                    className={cn(
                                                        isDragged && 'opacity-50',
                                                        isDragOver && 'bg-primary/5 hover:bg-primary/5',
                                                    )}
                                                >
                                                    <TableCell>
                                                        <button
                                                            type="button"
                                                            draggable={!dragDisabled}
                                                            onDragStart={(event) => handleDragStart(event, category.id)}
                                                            onDragEnd={handleDragEnd}
                                                            onKeyDown={(event) => handleHandleKeyDown(event, category.id)}
                                                            onClick={(event) => event.preventDefault()}
                                                            title={
                                                                dragDisabled
                                                                    ? 'Urutan kategori tidak dapat diubah saat ini'
                                                                    : `Seret untuk mengubah urutan kategori ${category.name ?? category.id}`
                                                            }
                                                            aria-label={`Seret untuk mengubah urutan kategori ${category.name ?? category.id}`}
                                                            aria-disabled={dragDisabled}
                                                            className={cn(
                                                                'inline-flex h-8 w-8 items-center justify-center rounded-md text-muted-foreground transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                                                                dragDisabled
                                                                    ? 'cursor-not-allowed opacity-40'
                                                                    : 'cursor-grab active:cursor-grabbing',
                                                            )}
                                                        >
                                                            <GripVertical className="h-4 w-4" aria-hidden="true" />
                                                        </button>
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
                                                            <Button variant="outline" size="icon" asChild>
                                                                <Link
                                                                    href={`${basePath}/${category.id}/edit`}
                                                                    title="Edit"
                                                                    aria-label="Edit"
                                                                >
                                                                    <Pencil className="h-4 w-4" aria-hidden="true" />
                                                                </Link>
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
        </AdminLayout>
    );
}
