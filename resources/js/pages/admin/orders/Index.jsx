import { useEffect, useRef, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import {
    Ban,
    ChevronDown,
    Copy,
    Eye,
    FilePenLine,
    Loader2,
    RefreshCw,
    RotateCcw,
    Trash2,
} from 'lucide-react';
import { toast } from 'sonner';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../../components/ui/dialog.jsx';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '../../../components/ui/dropdown-menu.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Progress } from '../../../components/ui/progress.jsx';
import TableLoadingOverlay from '../../../components/table-loading-overlay.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import { formatDateTime, formatInteger, formatRupiah } from '../../../lib/utils.js';
import { OrderDetailContent } from './Show.jsx';

const MAX_MASS_EDIT_ROWS = 50;
const DEFAULT_ROWS_OPTIONS = [10, 15, 25, 50, 100];

function filterValue(value) {
    return value === null || value === undefined ? '' : String(value);
}

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

function serviceLabel(order) {
    const name = order.service_name ?? order.service ?? '';
    const parts = [order.service_id, name]
        .filter((value) => value !== null && value !== undefined && String(value).trim() !== '')
        .map((value) => String(value).trim());

    return parts.length > 0 ? parts.join(' - ') : '-';
}

function paginationLabel(label) {
    return String(label ?? '')
        .replace(/&laquo;/g, '«')
        .replace(/&raquo;/g, '»');
}

// Mapping status_order (Lib.php CI) ke varian Button token tema.
const STATUS_BUTTON_VARIANTS = {
    Pending: 'warning',
    Processing: 'info',
    'In progress': 'info',
    Success: 'success',
    Error: 'destructive',
    Partial: 'secondary',
};

function statusButtonVariant(status) {
    return STATUS_BUTTON_VARIANTS[status] ?? 'secondary';
}

// Status yang trigger-nya menampilkan progress bar biru di belakang label.
const PROGRESS_STATUSES = ['In progress', 'Processing'];

function isProgressStatus(status) {
    return PROGRESS_STATUSES.includes(status);
}

// Progress ala wuzzuser: ((quantity - remains) / quantity) * 100, clamp 0..100.
// Aman untuk remains/quantity null, bukan angka, atau quantity <= 0.
function orderProgress(order) {
    const quantity = Number(order?.quantity);
    const remains = order?.remains;

    if (!Number.isFinite(quantity) || quantity <= 0) {
        return 0;
    }

    if (remains === null || remains === undefined || remains === '' || typeof remains === 'boolean') {
        return 0;
    }

    const numericRemains = Number(remains);

    if (!Number.isFinite(numericRemains)) {
        return 0;
    }

    const progress = ((quantity - numericRemains) / quantity) * 100;

    return Number.isFinite(progress) ? Math.min(100, Math.max(0, progress)) : 0;
}

// Dropdown status inline di kolom Status: trigger berwarna sesuai status,
// daftar item berasal dari prop `statuses`.
function StatusDropdown({ order, statuses = [], updating = false, onSelect }) {
    const showProgress = isProgressStatus(order.status);
    const progress = showProgress ? orderProgress(order) : 0;
    const progressInfo = showProgress
        ? `Progres ${Math.round(progress)}% (sisa ${formatInteger(order.remains)} dari ${formatInteger(order.quantity)})`
        : '';
    const statusText = displayValue(order.status);
    const statusIcon = updating ? (
        <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
    ) : (
        <ChevronDown className="h-4 w-4" aria-hidden="true" />
    );

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    type="button"
                    variant={showProgress ? 'info' : statusButtonVariant(order.status)}
                    size="sm"
                    disabled={updating}
                    title={
                        showProgress ? `Ubah status order #${order.id} · ${progressInfo}` : `Ubah status order #${order.id}`
                    }
                    aria-label={
                        showProgress
                            ? `Ubah status order #${order.id}, status saat ini ${statusText}, ${progressInfo}`
                            : `Ubah status order #${order.id}, status saat ini ${statusText}`
                    }
                    className={
                        showProgress
                            ? 'relative min-w-32 overflow-hidden bg-blue-400/20 bg-none px-2 dark:bg-none'
                            : undefined
                    }
                >
                    {showProgress && (
                        <Progress
                            variant="info"
                            value={progress}
                            className="absolute inset-0 h-full w-full rounded-none"
                            aria-hidden="true"
                        />
                    )}
                    {showProgress ? (
                        <span className="relative z-10 inline-flex items-center gap-1.5">
                            <span>{statusText}</span>
                            {statusIcon}
                        </span>
                    ) : (
                        <>
                            <span>{statusText}</span>
                            {statusIcon}
                        </>
                    )}
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="min-w-40">
                {statuses.map((status) => (
                    <DropdownMenuItem
                        key={status}
                        disabled={updating || status === order.status}
                        onSelect={() => onSelect(order, status)}
                    >
                        {status}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

function Pagination({ links }) {
    if (!links || links.length === 0) {
        return null;
    }

    return (
        <nav className="flex flex-wrap items-center gap-1.5" aria-label="Pagination order">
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

// Select native bergaya shadcn: form live-filter harus tetap mengirim seluruh
// field filter, termasuk opsi kosong "Semua" yang tidak valid sebagai SelectItem Radix.
const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export default function OrderIndex({
    orders,
    filters = {},
    statuses = [],
    categories = [],
    services = [],
    providers = [],
    rowsOptions = [],
}) {
    const confirm = useConfirm();
    const rows = orders?.data ?? [];
    const links = orders?.links ?? [];

    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    const resolvedRowsOptions = (Array.isArray(rowsOptions) && rowsOptions.length > 0
        ? rowsOptions
        : DEFAULT_ROWS_OPTIONS
    ).map(String);
    const selectedRowsPerPage = filterValue(filters.rows ?? '15');
    const rowsChoices = resolvedRowsOptions.includes(selectedRowsPerPage)
        ? resolvedRowsOptions
        : [...resolvedRowsOptions, selectedRowsPerPage];

    const [detailOpen, setDetailOpen] = useState(false);
    const [detailId, setDetailId] = useState(null);
    const [detail, setDetail] = useState(null);
    const [detailLoading, setDetailLoading] = useState(false);
    const [detailError, setDetailError] = useState(null);

    const [statusUpdatingId, setStatusUpdatingId] = useState(null);

    const [selectedIds, setSelectedIds] = useState([]);
    const selectAllRef = useRef(null);

    const rowIds = rows.map((order) => Number(order.id));
    const selectedSet = new Set(selectedIds);
    const allSelected = rowIds.length > 0 && rowIds.every((id) => selectedSet.has(id));
    const someSelected = rowIds.some((id) => selectedSet.has(id));

    // Pilihan hanya berlaku untuk data halaman yang sedang tampil.
    useEffect(() => {
        setSelectedIds([]);
    }, [orders]);

    useEffect(() => {
        if (selectAllRef.current) {
            selectAllRef.current.indeterminate = someSelected && !allSelected;
        }
    }, [someSelected, allSelected]);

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

    const selectedRows = rows.filter((order) => selectedSet.has(Number(order.id)));

    const copySelectedIds = () => {
        const values = selectedRows.map((order) => String(order.id));
        void copyText(values.join('\n'), `${values.length} ID order disalin.`, 'Tidak ada order terpilih.');
    };

    const copySelectedPoids = () => {
        const values = selectedRows
            .map((order) => order.api_order_id)
            .filter((value) => value !== null && value !== undefined)
            .map((value) => String(value).trim())
            .filter((value) => value !== '' && value !== '-');

        void copyText(values.join('\n'), `${values.length} POID disalin.`, 'Order terpilih tidak memiliki POID.');
    };

    const copyTarget = (order) => {
        const value = order.target === null || order.target === undefined ? '' : String(order.target).trim();
        void copyText(value, 'Target disalin.', 'Target kosong.');
    };

    const handleMassEdit = () => {
        if (selectedIds.length === 0) {
            toast.error('Tidak ada data untuk diproses.');

            return;
        }

        if (selectedIds.length > MAX_MASS_EDIT_ROWS) {
            toast.error('Data yang dipilih terlalu banyak, maksimal 50 data.');

            return;
        }

        router.get('/admin/order/mass-edit', { ids: selectedIds.join(',') });
    };

    const handleStatusChange = (order, nextStatus) => {
        if (!order || order.status === nextStatus) {
            return;
        }

        const id = Number(order.id);

        router.post(
            `/admin/order/${order.id}/status`,
            { status: nextStatus },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setStatusUpdatingId(id),
                onFinish: () => setStatusUpdatingId((current) => (current === id ? null : current)),
                onError: (errors) => {
                    const firstError =
                        errors && typeof errors === 'object'
                            ? Object.values(errors).find((value) => typeof value === 'string' && value !== '')
                            : null;

                    toast.error(firstError || 'Gagal mengubah status order.');
                },
            },
        );
    };

    const handleForceRefill = (order) => {
        confirm({
            title: 'Force Refill',
            description: `Force refill order #${order.id}?`,
            confirmLabel: 'Force Refill',
            confirmVariant: 'success',
            onConfirm: () => {
                router.post(`/admin/order/${order.id}/force-refill`, {}, { preserveScroll: true });
            },
        });
    };

    const handleForceCancel = (order) => {
        confirm({
            title: 'Force Cancel',
            description: `Force cancel order #${order.id}?`,
            confirmLabel: 'Force Cancel',
            confirmVariant: 'warning',
            onConfirm: () => {
                router.post(`/admin/order/${order.id}/force-cancel`, {}, { preserveScroll: true });
            },
        });
    };

    const handleDelete = (order) => {
        confirm({
            title: 'Hapus Order',
            description: `Hapus order #${order.id}?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`/admin/order/${order.id}`, { preserveScroll: true });
            },
        });
    };

    const openDetail = async (id) => {
        setDetailId(id);
        setDetail(null);
        setDetailError(null);
        setDetailLoading(true);
        setDetailOpen(true);

        try {
            const response = await fetch(`/admin/order/${id}`, {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error('Gagal memuat detail.');
            }

            const payload = await response.json();
            setDetail(payload);
        } catch (error) {
            setDetailError('Gagal memuat detail.');
        } finally {
            setDetailLoading(false);
        }
    };

    const handleDetailOpenChange = (open) => {
        setDetailOpen(open);
        if (!open) {
            setDetailId(null);
            setDetail(null);
            setDetailError(null);
            setDetailLoading(false);
        }
    };

    return (
        <AdminLayout>
            <Head title="Order Admin" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Pesanan</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {orders?.total ? `${formatInteger(orders.total)} order ditemukan.` : 'Kelola seluruh order pengguna.'}
                    </p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Pesanan</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid min-w-52 flex-1 gap-2">
                                <Label htmlFor="order-search">Cari order</Label>
                                <Input
                                    id="order-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filterValue(filters.search)}
                                    placeholder="Cari ID, username, atau target…"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-48 gap-2">
                                <Label htmlFor="order-category">Kategori</Label>
                                <select
                                    id="order-category"
                                    name="category_id"
                                    defaultValue={filterValue(filters.category_id)}
                                    className={SELECT_CLASS}
                                >
                                    <option value="">Semua</option>
                                    {categories.map((category) => (
                                        <option key={category.id} value={category.id}>
                                            {category.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid w-48 gap-2">
                                <Label htmlFor="order-service">Layanan</Label>
                                <select
                                    id="order-service"
                                    name="service_id"
                                    defaultValue={filterValue(filters.service_id)}
                                    className={SELECT_CLASS}
                                >
                                    <option value="">Semua</option>
                                    {services.map((service) => (
                                        <option key={service.id} value={service.id}>
                                            {service.id} - {service.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="order-api">API</Label>
                                <select
                                    id="order-api"
                                    name="api_id"
                                    defaultValue={filterValue(filters.api_id)}
                                    className={SELECT_CLASS}
                                >
                                    <option value="">Semua</option>
                                    {providers.map((provider) => (
                                        <option key={provider.id} value={provider.id}>
                                            {provider.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="order-status">Status</Label>
                                <select
                                    id="order-status"
                                    name="status"
                                    defaultValue={filterValue(filters.status)}
                                    className={SELECT_CLASS}
                                >
                                    <option value="">Semua</option>
                                    {statuses.map((status) => (
                                        <option key={status} value={status}>
                                            {status}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid w-32 shrink-0 gap-2">
                                <Label htmlFor="order-rows">Baris</Label>
                                <select id="order-rows" name="rows" defaultValue={selectedRowsPerPage} className={SELECT_CLASS}>
                                    {rowsChoices.map((option) => (
                                        <option key={option} value={option}>
                                            {option}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="flex items-center gap-2">
                                <Button type="submit">Filter</Button>
                                <Button variant="outline" asChild>
                                    <Link href="/admin/order">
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
                        <CardTitle>Pesanan</CardTitle>
                    </CardHeader>
                    <CardContent>
                        {selectedIds.length > 0 && (
                            <div className="mb-4 flex flex-wrap items-center gap-2 rounded-md border bg-muted/40 px-3 py-2">
                                <span className="mr-1 text-sm font-medium text-foreground">
                                    {formatInteger(selectedIds.length)} order dipilih
                                </span>
                                <Button type="button" variant="outline" size="sm" onClick={copySelectedIds}>
                                    <Copy className="h-4 w-4" aria-hidden="true" />
                                    Salin ID
                                </Button>
                                <Button type="button" variant="outline" size="sm" onClick={copySelectedPoids}>
                                    <Copy className="h-4 w-4" aria-hidden="true" />
                                    Salin POID
                                </Button>
                                <Button type="button" size="sm" onClick={handleMassEdit}>
                                    <FilePenLine className="h-4 w-4" aria-hidden="true" />
                                    Ubah Massal
                                </Button>
                            </div>
                        )}

                        <TableLoadingOverlay loading={loading}>
                            <Table className="min-w-[1180px]">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead className="w-10">
                                            <input
                                                ref={selectAllRef}
                                                type="checkbox"
                                                className="size-4 rounded border-input accent-primary"
                                                checked={allSelected}
                                                onChange={(event) => toggleSelectAll(event.target.checked)}
                                                aria-label="Pilih semua order di halaman ini"
                                                disabled={rows.length === 0}
                                            />
                                        </TableHead>
                                        <TableHead>ID</TableHead>
                                        <TableHead>POID</TableHead>
                                        <TableHead>API</TableHead>
                                        <TableHead>Tanggal/Waktu</TableHead>
                                        <TableHead>Pengguna</TableHead>
                                        <TableHead>Layanan</TableHead>
                                        <TableHead>Target</TableHead>
                                        <TableHead>Jumlah</TableHead>
                                        <TableHead>Harga</TableHead>
                                        <TableHead className="text-center">Status</TableHead>
                                        <TableHead>Aksi</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {rows.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan="12" className="h-24 text-center text-muted-foreground">
                                                Belum ada order.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        rows.map((order) => (
                                            <TableRow key={order.id} className="align-middle">
                                                <TableCell>
                                                    <input
                                                        type="checkbox"
                                                        className="size-4 rounded border-input accent-primary"
                                                        checked={selectedSet.has(Number(order.id))}
                                                        onChange={(event) =>
                                                            toggleRowSelection(Number(order.id), event.target.checked)
                                                        }
                                                        aria-label={`Pilih order #${order.id}`}
                                                    />
                                                </TableCell>
                                                <TableCell className="font-medium whitespace-nowrap">{order.id}</TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">{displayValue(order.api_order_id)}</TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">{displayValue(order.api_name)}</TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">{formatDateTime(order.created_at)}</TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">
                                                    {order.username ?? (order.user_id ? `#${order.user_id}` : '-')}
                                                </TableCell>
                                                <TableCell className="w-[250px] min-w-[220px] max-w-[280px]">
                                                    <div className="truncate text-muted-foreground" title={serviceLabel(order)}>
                                                        {serviceLabel(order)}
                                                    </div>
                                                </TableCell>
                                                <TableCell className="w-[320px] min-w-[260px] align-middle">
                                                    <div className="flex items-center gap-1.5">
                                                        <div
                                                            className="h-9 min-w-0 flex-1 truncate rounded-md border border-input bg-background px-3 py-2 text-sm leading-5 text-foreground shadow-xs"
                                                            title={order.target ? String(order.target) : undefined}
                                                        >
                                                            {displayValue(order.target)}
                                                        </div>
                                                        {order.target && (
                                                            <Button
                                                                type="button"
                                                                variant="outline"
                                                                size="icon"
                                                                className="size-9 shrink-0"
                                                                onClick={() => copyTarget(order)}
                                                                title="Salin target"
                                                                aria-label={`Salin target order #${order.id}`}
                                                            >
                                                                <Copy className="h-4 w-4" aria-hidden="true" />
                                                            </Button>
                                                        )}
                                                    </div>
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">{formatInteger(order.quantity)}</TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">{formatRupiah(order.price)}</TableCell>
                                                <TableCell className="text-center whitespace-nowrap">
                                                    <StatusDropdown
                                                        order={order}
                                                        statuses={statuses}
                                                        updating={statusUpdatingId === Number(order.id)}
                                                        onSelect={handleStatusChange}
                                                    />
                                                </TableCell>
                                                <TableCell>
                                                    <div className="flex items-center gap-1.5">
                                                        <Button
                                                            type="button"
                                                            variant="info"
                                                            size="icon"
                                                            onClick={() => openDetail(order.id)}
                                                            title="Detail"
                                                            aria-label={`Detail order #${order.id}`}
                                                        >
                                                            <Eye className="h-4 w-4" aria-hidden="true" />
                                                        </Button>
                                                        {order.can_force_refill === true && (
                                                            <Button
                                                                type="button"
                                                                variant="success"
                                                                size="icon"
                                                                onClick={() => handleForceRefill(order)}
                                                                title="Force Refill"
                                                                aria-label={`Force refill order #${order.id}`}
                                                            >
                                                                <RefreshCw className="h-4 w-4" aria-hidden="true" />
                                                            </Button>
                                                        )}
                                                        {order.can_force_cancel === true && (
                                                            <Button
                                                                type="button"
                                                                variant="secondary"
                                                                size="icon"
                                                                onClick={() => handleForceCancel(order)}
                                                                title="Force Cancel"
                                                                aria-label={`Force cancel order #${order.id}`}
                                                            >
                                                                <Ban className="h-4 w-4" aria-hidden="true" />
                                                            </Button>
                                                        )}
                                                        <Button
                                                            type="button"
                                                            variant="destructive"
                                                            size="icon"
                                                            onClick={() => handleDelete(order)}
                                                            title="Hapus"
                                                            aria-label={`Hapus order #${order.id}`}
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
                                {orders?.total !== undefined && (
                                    <span className="text-sm text-muted-foreground">Total data: {formatInteger(orders.total)}</span>
                                )}
                            </div>
                        </TableLoadingOverlay>
                    </CardContent>
                </Card>
            </div>

            <Dialog open={detailOpen} onOpenChange={handleDetailOpenChange}>
                <DialogContent className="max-w-3xl sm:max-w-3xl max-h-[90vh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>Detail Order #{detailId}</DialogTitle>
                        <DialogDescription className="sr-only">Rincian data order #{detailId}.</DialogDescription>
                    </DialogHeader>

                    {detailLoading ? (
                        <p className="text-sm text-muted-foreground">Memuat detail...</p>
                    ) : detailError ? (
                        <Alert variant="destructive">{detailError}</Alert>
                    ) : detail?.order ? (
                        <OrderDetailContent key={detail.order.id} order={detail.order} inDialog />
                    ) : null}
                </DialogContent>
            </Dialog>
        </AdminLayout>
    );
}
