import { Link, router, usePage } from '@inertiajs/react';
import { Copy, Eye, Loader2, Pencil, Plus, Power, PowerOff, RotateCcw, Trash2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../../components/ui/dialog.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../../../components/ui/select.jsx';
import { Switch } from '../../../components/ui/switch.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import TableLoadingOverlay from '../../../components/table-loading-overlay.jsx';
import CategoryCombobox from '../../../components/fetch-service/CategoryCombobox.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import ServiceForm from './ServiceForm.jsx';
import { ServiceDetailContent } from './Show.jsx';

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

function formatRupiah(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    const amount = Number(value);

    return Number.isNaN(amount) ? '-' : `Rp ${new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(amount)}`;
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

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

const DEFAULT_ROWS = '15';
const DEFAULT_ROWS_OPTIONS = [10, 15, 25, 50, 100];
const ROWS_STORAGE_KEY = 'flazpedia.admin.service.rows';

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

function Pagination({ links }) {
    if (!links?.length) {
        return null;
    }

    return (
        <nav className="flex flex-wrap items-center gap-1.5" aria-label="Pagination layanan">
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

export default function ServicesIndex({
    services,
    filters = {},
    categories = [],
    providers = [],
    queries = {},
    rowsOptions = DEFAULT_ROWS_OPTIONS,
    openDetailId = null,
    openEditId = null,
}) {
    const page = usePage();
    const confirm = useConfirm();
    const basePath = (page.url ?? '/admin/service').split('?')[0];
    const rows = services?.data ?? [];
    const links = services?.links ?? [];
    const resolvedRowsOptions =
        Array.isArray(rowsOptions) && rowsOptions.length > 0 ? rowsOptions : DEFAULT_ROWS_OPTIONS;
    const filtersRows = String(filters.rows ?? '').trim() || DEFAULT_ROWS;
    const hasRowsInUrl = hasRowsInQuery(page.url);
    const initialSavedRows = readSavedRows(resolvedRowsOptions);
    const initialRows = hasRowsInUrl ? filtersRows : initialSavedRows || filtersRows;
    const { formRef, loading, onSubmit, onChange, submitNow } = useLiveFilterForm({ debounce: 200 });

    const [rowsPerPage, setRowsPerPage] = useState(initialRows);
    const rowsInputRef = useRef(null);
    const rowsHydratedRef = useRef(false);
    const previousFiltersRowsRef = useRef(filtersRows);

    const [categoryFilter, setCategoryFilter] = useState(() => String(filters.category_id ?? ''));
    const categoryMountedRef = useRef(false);
    const categorySubmittedRef = useRef(String(filters.category_id ?? ''));
    const categoryFilterValueRef = useRef(String(filters.category_id ?? ''));

    const [detailOpen, setDetailOpen] = useState(false);
    const [detailLoading, setDetailLoading] = useState(false);
    const [detailError, setDetailError] = useState(null);
    const [detailData, setDetailData] = useState(null);
    const [detailId, setDetailId] = useState(null);
    const detailRequestRef = useRef(0);

    const [editOpen, setEditOpen] = useState(false);
    const [editLoading, setEditLoading] = useState(false);
    const [editError, setEditError] = useState(null);
    const [editData, setEditData] = useState(null);
    const [editId, setEditId] = useState(null);
    const editRequestRef = useRef(0);

    const openDetailFromPropRef = useRef(false);
    const openEditFromPropRef = useRef(false);

    const [selectedIds, setSelectedIds] = useState([]);
    const [bulkLoading, setBulkLoading] = useState(null);
    const selectAllRef = useRef(null);

    const rowIds = rows.map((service) => Number(service.id));
    const selectedSet = new Set(selectedIds);
    const allSelected = rowIds.length > 0 && rowIds.every((id) => selectedSet.has(id));
    const someSelected = rowIds.some((id) => selectedSet.has(id));

    // Pilihan hanya berlaku untuk data halaman yang sedang tampil.
    useEffect(() => {
        setSelectedIds([]);
    }, [services]);

    useEffect(() => {
        if (selectAllRef.current) {
            selectAllRef.current.indeterminate = someSelected && !allSelected;
        }
    }, [someSelected, allSelected]);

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

    const closeDetail = () => {
        detailRequestRef.current += 1;
        setDetailOpen(false);
        setDetailLoading(false);
        setDetailError(null);
        setDetailData(null);
        setDetailId(null);
        clearModalQueryParam('detail');
    };

    const closeEdit = () => {
        editRequestRef.current += 1;
        setEditOpen(false);
        setEditLoading(false);
        setEditError(null);
        setEditData(null);
        setEditId(null);
        clearModalQueryParam('edit');
    };

    const openDetail = async (id) => {
        closeEdit();

        const requestId = detailRequestRef.current + 1;
        detailRequestRef.current = requestId;
        setDetailId(id);
        setDetailOpen(true);
        setDetailLoading(true);
        setDetailError(null);
        setDetailData(null);

        try {
            const res = await fetch(`${basePath}/${id}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });

            if (!res.ok) {
                throw new Error('Gagal memuat detail.');
            }

            const data = await res.json();

            if (detailRequestRef.current !== requestId) {
                return;
            }

            setDetailData(data);
        } catch {
            if (detailRequestRef.current !== requestId) {
                return;
            }

            setDetailError('Gagal memuat detail.');
        } finally {
            if (detailRequestRef.current === requestId) {
                setDetailLoading(false);
            }
        }
    };

    const openEdit = async (id) => {
        closeDetail();

        const requestId = editRequestRef.current + 1;
        editRequestRef.current = requestId;
        setEditId(id);
        setEditOpen(true);
        setEditLoading(true);
        setEditError(null);
        setEditData(null);

        try {
            const res = await fetch(`${basePath}/${id}/edit`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });

            if (!res.ok) {
                throw new Error('Gagal memuat data layanan.');
            }

            const data = await res.json();

            if (editRequestRef.current !== requestId) {
                return;
            }

            setEditData(data);
        } catch {
            if (editRequestRef.current !== requestId) {
                return;
            }

            setEditError('Gagal memuat data layanan.');
        } finally {
            if (editRequestRef.current === requestId) {
                setEditLoading(false);
            }
        }
    };

    const handleCategoryFilterChange = (value) => {
        const next = String(value ?? '');
        categoryFilterValueRef.current = next;
        setCategoryFilter(next);
    };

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

    const applyRows = (value) => {
        const next = String(value);
        saveRowsPreference(next);
        setRowsPerPage(next);

        if (rowsInputRef.current) {
            rowsInputRef.current.value = next;
        }

        submitNow();
    };

    useEffect(() => {
        const incoming = String(filters.category_id ?? '');

        if (incoming !== categoryFilterValueRef.current) {
            categoryFilterValueRef.current = incoming;
            categorySubmittedRef.current = incoming;
            setCategoryFilter(incoming);
        }
    }, [filters.category_id]);

    useEffect(() => {
        if (!categoryMountedRef.current) {
            categoryMountedRef.current = true;
            categorySubmittedRef.current = categoryFilter;

            return;
        }

        if (categorySubmittedRef.current === categoryFilter) {
            return;
        }

        categorySubmittedRef.current = categoryFilter;
        submitNow();
    }, [categoryFilter, submitNow]);

    useEffect(() => {
        if (openDetailFromPropRef.current) {
            return;
        }

        const id = Number(openDetailId);

        if (!Number.isInteger(id) || id <= 0) {
            return;
        }

        openDetailFromPropRef.current = true;
        void openDetail(id);
    }, [openDetailId]);

    useEffect(() => {
        if (openEditFromPropRef.current) {
            return;
        }

        const id = Number(openEditId);

        if (!Number.isInteger(id) || id <= 0) {
            return;
        }

        openEditFromPropRef.current = true;
        void openEdit(id);
    }, [openEditId]);

    const toggleStatus = (service) => {
        const isCurrentlyActive = Number(service.status) === 1;

        confirm({
            title: isCurrentlyActive ? 'Nonaktifkan Layanan' : 'Aktifkan Layanan',
            description: isCurrentlyActive
                ? `Nonaktifkan layanan ${service.name}? Layanan tidak bisa digunakan sampai diaktifkan kembali.`
                : `Aktifkan layanan ${service.name}? Layanan bisa digunakan kembali.`,
            confirmLabel: isCurrentlyActive ? 'Nonaktifkan' : 'Aktifkan',
            confirmVariant: isCurrentlyActive ? 'destructive' : 'default',
            onConfirm: () => {
                router.post(`${basePath}/${service.id}/status`, {}, { preserveScroll: true });
            },
        });
    };

    const destroy = (service) => {
        confirm({
            title: 'Hapus Layanan',
            description: `Hapus layanan ${service.name}? Tindakan ini tidak dapat dibatalkan.`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`${basePath}/${service.id}`, { preserveScroll: true });
            },
        });
    };

    const toggleRowSelection = (id, checked) => {
        setSelectedIds((previous) => {
            if (checked) {
                return previous.includes(id) ? previous : [...previous, id];
            }

            return previous.filter((selected) => selected !== id);
        });
    };

    const toggleSelectAll = (checked) => {
        setSelectedIds(checked ? [...rowIds] : []);
    };

    const copyText = async (text, successMessage, emptyMessage) => {
        if (!text) {
            toast.info(emptyMessage);

            return;
        }

        try {
            await navigator.clipboard.writeText(text);
            toast.success(successMessage);
        } catch {
            toast.error('Gagal menyalin ke clipboard.');
        }
    };

    const copySelectedIds = () => {
        void copyText(selectedIds.join('\n'), `${selectedIds.length} ID layanan disalin.`);
    };

    const copySelectedApiServiceIds = () => {
        const values = rows
            .filter((service) => selectedSet.has(Number(service.id)))
            .map((service) => service.api_service_id)
            .filter((value) => value !== null && value !== undefined && String(value).trim() !== '' && Number(value) > 0)
            .map((value) => String(value));

        void copyText(
            values.join('\n'),
            `${values.length} API Service ID disalin.`,
            'Layanan terpilih tidak memiliki API Service ID.',
        );
    };

    const runBulkAction = (action) => {
        if (selectedIds.length === 0 || bulkLoading) {
            return;
        }

        const count = selectedIds.length;
        let dialogConfig;

        if (action === 'disable') {
            dialogConfig = {
                title: 'Nonaktifkan Layanan',
                description: `Nonaktifkan ${count} layanan terpilih? Layanan tidak bisa digunakan sampai diaktifkan kembali.`,
                confirmLabel: 'Nonaktifkan',
                confirmVariant: 'destructive',
            };
        } else if (action === 'activate') {
            dialogConfig = {
                title: 'Aktifkan Layanan',
                description: `Aktifkan ${count} layanan terpilih? Layanan bisa digunakan kembali.`,
                confirmLabel: 'Aktifkan',
                confirmVariant: 'default',
            };
        } else {
            dialogConfig = {
                title: 'Hapus Layanan',
                description: `Hapus ${count} layanan terpilih? Tindakan ini tidak dapat dibatalkan.`,
                confirmLabel: 'Hapus',
                confirmVariant: 'destructive',
            };
        }

        confirm({
            ...dialogConfig,
            onConfirm: () => {
                setBulkLoading(action);
                router.post(
                    '/admin/service/bulk',
                    { action, ids: selectedIds },
                    {
                        preserveScroll: true,
                        onSuccess: () => {
                            setSelectedIds([]);
                        },
                        onError: () => {
                            toast.error('Aksi massal gagal diproses.');
                        },
                        onFinish: () => {
                            setBulkLoading(null);
                        },
                    },
                );
            },
        });
    };

    return (
        <AdminLayout title="Layanan" breadcrumbs={[{ label: 'Layanan', href: basePath }]}>
            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">Layanan</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {services?.total ? `${formatNumber(services.total)} layanan ditemukan.` : ''}{' '}
                            {queries.total !== undefined && (
                                <>
                                    Total hasil filter: {formatNumber(queries.total)} · Aktif {formatNumber(queries.active)} · Nonaktif{' '}
                                    {formatNumber(queries.inactive)} · Kategori {formatNumber(queries.categories)}
                                </>
                            )}
                        </p>
                    </div>
                    <Button asChild>
                        <Link href={`${basePath}/create`}>
                            <Plus className="h-4 w-4" aria-hidden="true" />
                            Tambah Layanan
                        </Link>
                    </Button>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Layanan</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <input ref={rowsInputRef} type="hidden" name="rows" defaultValue={rowsPerPage} />
                            <div className="grid min-w-52 flex-1 gap-2">
                                <Label htmlFor="service-search">Cari layanan</Label>
                                <Input
                                    id="service-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Cari ID, API Layanan ID, atau nama layanan…"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-48 gap-2">
                                <Label htmlFor="service-category">Kategori</Label>
                                <CategoryCombobox
                                    id="service-category"
                                    options={categories}
                                    value={categoryFilter}
                                    onChange={handleCategoryFilterChange}
                                    allowAllLabel="Semua"
                                    placeholder="Semua"
                                    searchPlaceholder="Cari kategori..."
                                    emptyText="Kategori tidak ditemukan."
                                />
                                <input type="hidden" name="category_id" value={categoryFilter} />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="service-api">API</Label>
                                <select id="service-api" name="api_id" defaultValue={filters.api_id ?? ''} className={SELECT_CLASS}>
                                    <option value="">Semua</option>
                                    {providers.map((provider) => (
                                        <option key={provider.id} value={provider.id}>
                                            {provider.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="service-status">Status</Label>
                                <select id="service-status" name="status" defaultValue={filters.status ?? ''} className={SELECT_CLASS}>
                                    <option value="">Semua</option>
                                    <option value="1">Aktif</option>
                                    <option value="0">Nonaktif</option>
                                </select>
                            </div>
                            {/* Select Radix memicu event change native yang bubble;
                                submit sudah dilakukan eksplisit oleh applyRows sehingga
                                event itu tidak diteruskan ke onChange form. */}
                            <div
                                className="grid w-32 shrink-0 gap-2"
                                onChange={(event) => event.stopPropagation()}
                            >
                                <Label htmlFor="service-rows">Baris</Label>
                                <Select value={String(rowsPerPage)} onValueChange={applyRows}>
                                    <SelectTrigger id="service-rows">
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
                    <CardHeader>
                        <CardTitle>Daftar Layanan</CardTitle>
                    </CardHeader>
                    <CardContent>
                        {selectedIds.length > 0 && (
                            <div className="mb-4 flex flex-wrap items-center gap-2 rounded-md border bg-muted/40 px-3 py-2">
                                <span className="mr-1 text-sm font-medium text-foreground">
                                    {formatNumber(selectedIds.length)} layanan dipilih
                                </span>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={copySelectedIds}
                                    disabled={bulkLoading !== null}
                                >
                                    <Copy className="h-4 w-4" aria-hidden="true" />
                                    Copy ID
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={copySelectedApiServiceIds}
                                    disabled={bulkLoading !== null}
                                >
                                    <Copy className="h-4 w-4" aria-hidden="true" />
                                    Copy API Service ID
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => runBulkAction('activate')}
                                    disabled={bulkLoading !== null}
                                >
                                    {bulkLoading === 'activate' ? (
                                        <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                                    ) : (
                                        <Power className="h-4 w-4" aria-hidden="true" />
                                    )}
                                    Aktifkan Layanan
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => runBulkAction('disable')}
                                    disabled={bulkLoading !== null}
                                >
                                    {bulkLoading === 'disable' ? (
                                        <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                                    ) : (
                                        <PowerOff className="h-4 w-4" aria-hidden="true" />
                                    )}
                                    Nonaktifkan Layanan
                                </Button>
                                <Button
                                    type="button"
                                    variant="destructive"
                                    size="sm"
                                    onClick={() => runBulkAction('delete')}
                                    disabled={bulkLoading !== null}
                                >
                                    {bulkLoading === 'delete' ? (
                                        <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                                    ) : (
                                        <Trash2 className="h-4 w-4" aria-hidden="true" />
                                    )}
                                    Hapus Layanan
                                </Button>
                            </div>
                        )}

                        <TableLoadingOverlay loading={loading}>
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead className="w-10">
                                            <input
                                                ref={selectAllRef}
                                                type="checkbox"
                                                className="size-4 rounded border-input accent-primary"
                                                checked={allSelected}
                                                onChange={(event) => toggleSelectAll(event.target.checked)}
                                                aria-label="Pilih semua layanan di halaman ini"
                                                disabled={rows.length === 0}
                                            />
                                        </TableHead>
                                        <TableHead>ID</TableHead>
                                        <TableHead>API Layanan ID</TableHead>
                                        <TableHead>Kategori</TableHead>
                                        <TableHead>API</TableHead>
                                        <TableHead>Nama</TableHead>
                                        <TableHead>Harga</TableHead>
                                        <TableHead>Keuntungan</TableHead>
                                        <TableHead>Min – Max</TableHead>
                                        <TableHead>Status</TableHead>
                                        <TableHead className="text-center">Aksi</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {rows.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan="11" className="h-24 text-center text-muted-foreground">
                                                Belum ada layanan.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        rows.map((service) => (
                                            <TableRow key={service.id}>
                                                <TableCell>
                                                    <input
                                                        type="checkbox"
                                                        className="size-4 rounded border-input accent-primary"
                                                        checked={selectedSet.has(Number(service.id))}
                                                        onChange={(event) =>
                                                            toggleRowSelection(Number(service.id), event.target.checked)
                                                        }
                                                        aria-label={`Pilih layanan ${service.name}`}
                                                    />
                                                </TableCell>
                                                <TableCell>{displayValue(service.id)}</TableCell>
                                                <TableCell>{displayValue(service.api_service_id)}</TableCell>
                                                <TableCell>{displayValue(service.service_category_name)}</TableCell>
                                                <TableCell>{displayValue(service.api_name)}</TableCell>
                                                <TableCell className="font-medium whitespace-normal text-foreground">{displayValue(service.name)}</TableCell>
                                                <TableCell>{formatRupiah(service.price)}</TableCell>
                                                <TableCell>{formatRupiah(service.profit)}</TableCell>
                                                <TableCell>
                                                    {formatNumber(service.min)} – {formatNumber(service.max)}
                                                </TableCell>
                                                <TableCell>
                                                    <div className="flex items-center gap-2">
                                                        <Switch
                                                            checked={Number(service.status) === 1}
                                                            onCheckedChange={() => toggleStatus(service)}
                                                            aria-label={`Status ${service.name}`}
                                                        />
                                                        <span
                                                            className={`text-xs font-medium ${
                                                                Number(service.status) === 1 ? 'text-emerald-600' : 'text-red-600'
                                                            }`}
                                                        >
                                                            {Number(service.status) === 1 ? 'Aktif' : 'Nonaktif'}
                                                        </span>
                                                    </div>
                                                </TableCell>
                                                <TableCell>
                                                    <div className="flex items-center justify-center gap-1.5">
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="icon"
                                                            onClick={() => openDetail(service.id)}
                                                            title="Detail"
                                                            aria-label="Detail"
                                                        >
                                                            <Eye className="h-4 w-4" aria-hidden="true" />
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="icon"
                                                            onClick={() => openEdit(service.id)}
                                                            title="Edit"
                                                            aria-label="Edit"
                                                        >
                                                            <Pencil className="h-4 w-4" aria-hidden="true" />
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            variant="destructive"
                                                            size="icon"
                                                            onClick={() => destroy(service)}
                                                            title="Hapus"
                                                            aria-label="Hapus"
                                                        >
                                                            <Trash2 className="h-4 w-4" aria-hidden="true" />
                                                        </Button>
                                                    </div>
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>

                            <div className="flex flex-wrap items-center justify-between gap-3 pt-4">
                                <Pagination links={links} />
                                {services?.total !== undefined && (
                                    <span className="text-sm text-muted-foreground">Total data: {formatNumber(services.total)}</span>
                                )}
                            </div>
                        </TableLoadingOverlay>
                    </CardContent>
                </Card>
            </div>

            <Dialog
                open={detailOpen}
                onOpenChange={(open) => {
                    if (open) {
                        setDetailOpen(true);
                    } else {
                        closeDetail();
                    }
                }}
            >
                <DialogContent className="max-w-3xl sm:max-w-3xl max-h-[90vh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>Detail Layanan #{detailId ?? ''}</DialogTitle>
                        <DialogDescription className="sr-only">Informasi detail layanan.</DialogDescription>
                    </DialogHeader>
                    {detailLoading ? (
                        <p className="py-6 text-center text-sm text-muted-foreground">Memuat detail...</p>
                    ) : detailError ? (
                        <Alert variant="destructive">{detailError}</Alert>
                    ) : detailData?.service ? (
                        <ServiceDetailContent service={detailData.service} orderStats={detailData.orderStats} inDialog />
                    ) : null}
                </DialogContent>
            </Dialog>

            <Dialog
                open={editOpen}
                onOpenChange={(open) => {
                    if (open) {
                        setEditOpen(true);
                    } else {
                        closeEdit();
                    }
                }}
            >
                <DialogContent className="max-w-3xl sm:max-w-3xl max-h-[90vh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>Edit Layanan #{editId ?? ''}</DialogTitle>
                        <DialogDescription className="sr-only">Form edit layanan.</DialogDescription>
                    </DialogHeader>
                    {editLoading ? (
                        <p className="py-6 text-center text-sm text-muted-foreground">Memuat data...</p>
                    ) : editError ? (
                        <Alert variant="destructive">{editError}</Alert>
                    ) : editData?.service ? (
                        <ServiceForm
                            key={editId}
                            service={editData.service}
                            categories={editData.categories ?? categories}
                            providers={editData.providers ?? providers}
                            inDialog
                            onSuccess={closeEdit}
                            onCancel={closeEdit}
                        />
                    ) : null}
                </DialogContent>
            </Dialog>
        </AdminLayout>
    );
}
