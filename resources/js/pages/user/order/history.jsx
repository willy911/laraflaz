import { Head, Link, router } from '@inertiajs/react';
import { CheckCircle2, Clock, Copy, History, Info, Loader2, RotateCcw, Search, X, XCircle } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';
import { Alert, AlertDescription, AlertTitle } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button, buttonVariants } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '../../../components/ui/dialog.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Popover, PopoverContent, PopoverTrigger } from '../../../components/ui/popover.jsx';
import { Progress } from '../../../components/ui/progress.jsx';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../../../components/ui/select.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import { Tooltip, TooltipContent, TooltipTrigger } from '../../../components/ui/tooltip.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import TableLoadingOverlay from '../../../components/table-loading-overlay.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import UserLayout from '../../../Layouts/UserLayout.jsx';
import { cn, formatInteger, formatRupiah } from '../../../lib/utils.js';
import { cleanPageLabel } from '../../guest/_shared.js';
import { OrderDetailContent } from './detail.jsx';

/**
 * Riwayat Pesanan — presentasi Tailwind + shadcn (pola wuzzuser order/report):
 * heading halaman, tombol aksi, Card berisi tabel, dan pagination Laravel.
 *
 * Kontrak dipertahankan persis dari versi CI:
 * - props { orders, filters }; data baris dari orders.data, links dari
 *   orders.links, jumlah dari orders.total.
 * - Filter inline (search + status) memakai `useLiveFilterForm` ke
 *   /order/history dengan name="search" dan name="status" (live debounce,
 *   defaultValue dari filters.search/filters.status, status via Select
 *   shadcn dengan sentinel 'all' untuk "Semua status"). Reset mengosongkan
 *   kedua filter lalu submitNow.
 * - Copy ID per baris, copy ID terpilih, dan tombol copy target eksplisit
 *   (clipboard API + fallback textarea).
 * - Tombol detail menuju /order/history/{id}.
 * - Status: processing/in_progress tampil sebagai progress bar (pola
 *   wuzzuser) dengan tooltip sisa/jumlah/persen; status lain tampil sebagai
 *   Badge berikon dengan label status.
 */

const SEARCH_DEBOUNCE_MS = 300;

const STATUS_OPTIONS = ['Pending', 'Processing', 'In Progress', 'Success', 'Partial', 'Error', 'Canceled'];

const STATUS_META = {
    pending: { label: 'Pending', variant: 'amber', icon: Clock },
    processing: { label: 'Processing', variant: 'blue', icon: Loader2, progress: true },
    in_progress: { label: 'In Progress', variant: 'blue', icon: Loader2, progress: true },
    success: { label: 'Success', variant: 'green', icon: CheckCircle2 },
    partial: { label: 'Partial', variant: 'secondary', icon: XCircle },
    error: { label: 'Error', variant: 'red', icon: XCircle },
    canceled: { label: 'Canceled', variant: 'red', icon: XCircle },
};

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

function clampProgress(value) {
    const numeric = Number(value);

    if (!Number.isFinite(numeric)) {
        return 0;
    }

    return Math.min(100, Math.max(0, numeric));
}

function resolveStatusKey(status) {
    const normalized = String(status ?? '')
        .trim()
        .toLowerCase()
        .replace(/[\s-]+/g, '_');

    if (normalized === 'completed') {
        return 'success';
    }

    if (normalized === 'cancel') {
        return 'canceled';
    }

    return normalized;
}

/**
 * Parse datetime dari backend. Format utama `YYYY-MM-DD HH:mm:ss`, tetapi
 * toleran terhadap ISO string (dengan `T`/zona waktu) dan variasi spasi.
 */
function parseDateTime(value) {
    if (value === null || value === undefined || value === '') {
        return null;
    }

    if (value instanceof Date) {
        return Number.isNaN(value.getTime()) ? null : value;
    }

    const raw = String(value).trim();

    if (raw === '') {
        return null;
    }

    const normalized = raw.includes('T') ? raw : raw.replace(/\s+/, 'T');
    let parsed = new Date(normalized);

    if (!Number.isNaN(parsed.getTime())) {
        return parsed;
    }

    const match = raw.match(/^(\d{4})-(\d{1,2})-(\d{1,2})[ T](\d{1,2}):(\d{2})(?::(\d{2}))?/);

    if (!match) {
        return null;
    }

    const [, year, month, day, hour, minute, second = '0'] = match;
    parsed = new Date(Number(year), Number(month) - 1, Number(day), Number(hour), Number(minute), Number(second));

    return Number.isNaN(parsed.getTime()) ? null : parsed;
}

function formatCountdownText(label, nextValue) {
    const target = parseDateTime(nextValue);

    if (!target) {
        return `${label} belum tersedia.`;
    }

    const diff = target.getTime() - Date.now();

    if (diff <= 0) {
        return `${label} belum tersedia.`;
    }

    const totalMinutes = Math.ceil(diff / 60000);
    const days = Math.floor(totalMinutes / 1440);
    const hours = Math.floor((totalMinutes % 1440) / 60);
    const minutes = totalMinutes % 60;

    return `${label} akan tersedia dalam ${days} Hari, ${hours} Jam, ${minutes} Menit.`;
}

/** Status yang membuat tombol Cancel hilang sepenuhnya (case-insensitive). */
const CANCEL_HIDDEN_STATUSES = new Set(['error', 'partial', 'success']);

function StatusBadge({ status, quantity, remains }) {
    const statusKey = resolveStatusKey(status);
    const meta = STATUS_META[statusKey];

    if (!meta) {
        return (
            <div data-status={statusKey} className="inline-flex">
                <Badge variant="outline" className="h-6 uppercase">
                    {String(displayValue(status)).toUpperCase()}
                </Badge>
            </div>
        );
    }

    const Icon = meta.icon;

    if (meta.progress) {
        const total = Number(quantity) || 0;
        const remaining = Number(remains) || 0;
        const progress = total > 0 ? clampProgress(((total - remaining) / total) * 100) : 0;

        return (
            <div data-status={statusKey} className="inline-flex">
                <Tooltip>
                    <TooltipTrigger asChild>
                        <div className="relative w-[140px] cursor-default">
                            <Progress variant="info" value={progress} className="h-6 rounded-md" />
                            <span className="text-primary-foreground pointer-events-none absolute inset-0 flex items-center justify-center gap-1 text-xs font-medium">
                                <Icon className="size-4 animate-spin" aria-hidden="true" />
                                {meta.label}
                            </span>
                        </div>
                    </TooltipTrigger>
                    <TooltipContent>
                        <p>
                            {`Sisa ${formatInteger(remaining)} dari ${formatInteger(total)} (${formatInteger(Math.round(progress))}%)`}
                        </p>
                    </TooltipContent>
                </Tooltip>
            </div>
        );
    }

    return (
        <div data-status={statusKey} className="inline-flex">
            <Badge variant={meta.variant} className="h-6 gap-1 px-2.5 text-xs">
                <Icon aria-hidden="true" />
                {meta.label}
            </Badge>
        </div>
    );
}

function CountdownPopoverBody({ label, nextValue, fallbackMessage }) {
    const [, setTick] = useState(0);

    useEffect(() => {
        const timer = window.setInterval(() => setTick((value) => value + 1), 1000);

        return () => window.clearInterval(timer);
    }, []);

    const target = parseDateTime(nextValue);
    const hasCountdown = target !== null && target.getTime() > Date.now();
    const message = hasCountdown || !fallbackMessage ? formatCountdownText(label, nextValue) : fallbackMessage;

    return <p>{message}</p>;
}

function OrderActions({ order, actionLoading, onRefill, onCancel }) {
    const [openPopover, setOpenPopover] = useState(null);
    const statusKey = resolveStatusKey(order.status);
    const showRefill = Boolean(order.is_refill);
    const showCancel = Boolean(order.is_cancel) && !CANCEL_HIDDEN_STATUSES.has(statusKey);
    const refillAvailable = order.refill_available === true;
    const cancelAvailable = order.cancel_available === true;
    const refillLoading = actionLoading === `refill-${order.id}`;
    const cancelLoading = actionLoading === `cancel-${order.id}`;
    const rowBusy = refillLoading || cancelLoading;
    const refillFallbackMessage =
        statusKey === 'success' ? 'Refill belum tersedia.' : 'Refill tersedia setelah pesanan Success.';

    if (!showRefill && !showCancel) {
        return <span className="text-muted-foreground">-</span>;
    }

    return (
        <div className="flex flex-wrap items-center gap-1.5">
            {showRefill &&
                (refillAvailable ? (
                    <Button
                        type="button"
                        size="sm"
                        className="bg-sky-600 text-white hover:bg-sky-700"
                        disabled={rowBusy}
                        onClick={() => onRefill(order)}
                    >
                        {refillLoading ? (
                            <Loader2 className="size-4 animate-spin" aria-hidden="true" />
                        ) : (
                            <RotateCcw className="size-4" aria-hidden="true" />
                        )}
                        Refill
                    </Button>
                ) : (
                    <Popover
                        open={openPopover === 'refill'}
                        onOpenChange={(open) => setOpenPopover(open ? 'refill' : null)}
                    >
                        <PopoverTrigger asChild>
                            <span className="inline-flex cursor-not-allowed">
                                <Button
                                    type="button"
                                    variant="secondary"
                                    size="sm"
                                    disabled
                                    className="pointer-events-none"
                                >
                                    <RotateCcw className="size-4" aria-hidden="true" />
                                    Refill
                                </Button>
                            </span>
                        </PopoverTrigger>
                        <PopoverContent align="start" className="w-64 p-3 text-xs">
                            <CountdownPopoverBody
                                label="Refill"
                                nextValue={order.next_refill}
                                fallbackMessage={refillFallbackMessage}
                            />
                        </PopoverContent>
                    </Popover>
                ))}

            {showCancel &&
                (cancelAvailable ? (
                    <Button
                        type="button"
                        size="sm"
                        className="bg-sky-600 text-white hover:bg-sky-700"
                        disabled={rowBusy}
                        onClick={() => onCancel(order)}
                    >
                        {cancelLoading ? (
                            <Loader2 className="size-4 animate-spin" aria-hidden="true" />
                        ) : (
                            <XCircle className="size-4" aria-hidden="true" />
                        )}
                        Cancel
                    </Button>
                ) : (
                    <Popover
                        open={openPopover === 'cancel'}
                        onOpenChange={(open) => setOpenPopover(open ? 'cancel' : null)}
                    >
                        <PopoverTrigger asChild>
                            <span className="inline-flex cursor-not-allowed">
                                <Button
                                    type="button"
                                    variant="secondary"
                                    size="sm"
                                    disabled
                                    className="pointer-events-none"
                                >
                                    <XCircle className="size-4" aria-hidden="true" />
                                    Cancel
                                </Button>
                            </span>
                        </PopoverTrigger>
                        <PopoverContent align="start" className="w-64 p-3 text-xs">
                            <CountdownPopoverBody label="Cancel" nextValue={order.next_cancel} />
                        </PopoverContent>
                    </Popover>
                ))}
        </div>
    );
}

async function copyText(value) {
    const text = String(value ?? '');

    if (text === '') {
        return false;
    }

    try {
        if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(text);

            return true;
        }
    } catch {
        // Clipboard API bisa ditolak browser; jatuh ke textarea legacy.
    }

    const helper = document.createElement('textarea');
    helper.value = text;
    helper.setAttribute('readonly', 'readonly');
    document.body.appendChild(helper);

    try {
        helper.select();

        return document.execCommand('copy');
    } catch {
        return false;
    } finally {
        document.body.removeChild(helper);
    }
}

async function copyWithToast(value) {
    const text = String(value ?? '');

    if (text === '') {
        toast.error('Gagal!', { description: 'Tidak ada data untuk disalin.' });

        return;
    }

    const copied = await copyText(text);

    if (copied) {
        toast.success('Berhasil!', { description: 'Data berhasil disalin.' });
    } else {
        toast.error('Gagal!', { description: 'Gagal menyalin ke clipboard.' });
    }
}

function PaginationLinks({ links }) {
    return (
        <nav className="flex flex-wrap items-center gap-1" aria-label="Pagination riwayat order">
            {links.map((link, index) =>
                link.url ? (
                    <Link
                        key={`${index}-${link.label}`}
                        href={link.url}
                        aria-current={link.active ? 'page' : undefined}
                        className={cn(
                            buttonVariants({ variant: link.active ? 'default' : 'outline', size: 'sm' }),
                            'min-w-8',
                        )}
                    >
                        {cleanPageLabel(link.label)}
                    </Link>
                ) : (
                    <span
                        key={`${index}-${link.label}`}
                        aria-disabled="true"
                        className={cn(
                            buttonVariants({ variant: 'ghost', size: 'sm' }),
                            'pointer-events-none min-w-8 opacity-50',
                        )}
                    >
                        {cleanPageLabel(link.label)}
                    </span>
                ),
            )}
        </nav>
    );
}

export default function OrderHistory({ orders, filters }) {
    const confirm = useConfirm();
    const rows = orders?.data ?? [];
    const links = orders?.links ?? [];

    // Hook live-filter: submit via FormData tanpa mengubah URL browser.
    const { formRef, loading, onSubmit, onChange, submitNow } = useLiveFilterForm({
        action: '/order/history',
        debounce: SEARCH_DEBOUNCE_MS,
    });

    const searchInputRef = useRef(null);
    const statusInputRef = useRef(null);
    const [statusFilter, setStatusFilter] = useState(filters?.status ?? '');

    const handleFilterKeyDown = (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            submitNow();
        }
    };

    const handleStatusChange = (value) => {
        const next = value === 'all' ? '' : value;
        setStatusFilter(next);

        if (statusInputRef.current) {
            statusInputRef.current.value = next;
        }

        submitNow();
    };

    const resetFilters = () => {
        if (searchInputRef.current) {
            searchInputRef.current.value = '';
        }

        setStatusFilter('');

        if (statusInputRef.current) {
            statusInputRef.current.value = '';
        }

        submitNow();
    };

    const [actionLoading, setActionLoading] = useState(null);
    const [showRefillInfo, setShowRefillInfo] = useState(false);
    const [selected, setSelected] = useState([]);
    const [detailOpen, setDetailOpen] = useState(false);
    const [detailId, setDetailId] = useState(null);
    const [detail, setDetail] = useState(null);
    const [detailLoading, setDetailLoading] = useState(false);
    const [detailError, setDetailError] = useState(null);

    const selectedSet = useMemo(() => new Set(selected), [selected]);
    const allSelected = rows.length > 0 && rows.every((row) => selectedSet.has(row.id));

    const toggleRow = (id) => {
        setSelected((current) =>
            current.includes(id) ? current.filter((item) => item !== id) : [...current, id],
        );
    };

    const toggleAll = () => {
        setSelected(allSelected ? [] : rows.map((row) => row.id));
    };

    const copySelectedIds = async () => {
        if (selected.length === 0) {
            toast.error('Gagal!', { description: 'Tidak ada data untuk disalin.' });

            return;
        }

        await copyWithToast(selected.join(','));
    };

    const copyRowId = async (id) => {
        await copyWithToast(id);
    };

    const copyTarget = async (target) => {
        await copyWithToast(target);
    };

    const submitOrderAction = (order, action, endpoint) => {
        const loadingKey = `${action}-${order.id}`;
        const isRefill = action === 'refill';

        confirm({
            title: isRefill ? 'Konfirmasi Refill' : 'Konfirmasi Cancel',
            description: isRefill
                ? `Ajukan refill untuk pesanan #${order.id}? Permintaan refill akan diproses oleh sistem.`
                : `Batalkan pesanan #${order.id}? Pesanan tidak dapat dibatalkan setelah diproses.`,
            confirmLabel: isRefill ? 'Refill' : 'Cancel',
            cancelLabel: isRefill ? 'Tutup' : 'Batal',
            confirmVariant: isRefill ? 'default' : 'destructive',
            onConfirm: () =>
                new Promise((resolve) => {
                    setActionLoading(loadingKey);
                    router.post(
                        endpoint,
                        {},
                        {
                            preserveScroll: true,
                            onFinish: () => {
                                setActionLoading((current) => (current === loadingKey ? null : current));
                                resolve();
                            },
                        },
                    );
                }),
        });
    };

    const confirmRefill = (order) => {
        submitOrderAction(order, 'refill', `/order/refill/${order.id}`);
    };

    const confirmCancel = (order) => {
        submitOrderAction(order, 'cancel', `/order/cancel/${order.id}`);
    };

    const openDetail = async (id) => {
        setDetailId(id);
        setDetail(null);
        setDetailError(null);
        setDetailLoading(true);
        setDetailOpen(true);

        try {
            const response = await fetch(`/order/history/${id}`, {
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
        <UserLayout>
            <Head title="Riwayat Pesanan" />

            <div className="space-y-6">
                <div className="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">Riwayat Pesanan</h1>
                        <p className="text-sm text-muted-foreground">
                            Seluruh pesanan Anda beserta status dan detailnya.
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            variant="default"
                            className="bg-amber-500 text-white hover:bg-amber-600"
                            onClick={() => setShowRefillInfo(true)}
                        >
                            <Info className="size-4" aria-hidden="true" />
                            Informasi Refill
                        </Button>
                    </div>
                </div>

                <Card>
                    <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-2">
                        <CardTitle className="flex items-center gap-2 text-base">
                            <History className="size-4" aria-hidden="true" />
                            Riwayat Pesanan
                        </CardTitle>
                        <div className="flex flex-wrap items-center gap-2">
                            <Button
                                variant="default"
                                size="sm"
                                className="bg-blue-600 text-white hover:bg-blue-700"
                                onClick={copySelectedIds}
                            >
                                <Copy className="size-4" aria-hidden="true" />
                                Salin ID Pesanan
                            </Button>
                        </div>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <form
                            ref={formRef}
                            onSubmit={onSubmit}
                            className="grid gap-3 md:grid-cols-[minmax(0,1fr)_220px_auto] md:items-end"
                        >
                            <div className="flex flex-col gap-2">
                                <Label htmlFor="order-search">Cari Pesanan</Label>
                                <div className="relative">
                                    <Search
                                        className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                                        aria-hidden="true"
                                    />
                                    <Input
                                        id="order-search"
                                        name="search"
                                        type="text"
                                        ref={searchInputRef}
                                        className="pl-9"
                                        defaultValue={filters?.search ?? ''}
                                        placeholder="Cari ID, layanan, atau target..."
                                        autoComplete="off"
                                        onChange={onChange}
                                        onKeyDown={handleFilterKeyDown}
                                    />
                                </div>
                            </div>

                            <div className="flex flex-col gap-2">
                                <Label htmlFor="order-status">Status</Label>
                                <Select
                                    value={statusFilter === '' ? 'all' : statusFilter}
                                    onValueChange={handleStatusChange}
                                >
                                    <SelectTrigger id="order-status" className="w-full">
                                        <SelectValue placeholder="Semua status" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="all">Semua status</SelectItem>
                                        {STATUS_OPTIONS.map((status) => (
                                            <SelectItem key={status} value={status}>
                                                {status}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <input ref={statusInputRef} type="hidden" name="status" defaultValue={filters?.status ?? ''} />
                            </div>

                            <Button type="button" variant="destructive" onClick={resetFilters}>
                                <RotateCcw className="size-4" aria-hidden="true" />
                                Reset
                            </Button>
                        </form>

                        <TableLoadingOverlay loading={loading}>
                            <div className="overflow-x-auto">
                                <Table className="min-w-[1040px]">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead className="w-10">
                                            <input
                                                type="checkbox"
                                                id="select-all"
                                                aria-label="Pilih semua pesanan"
                                                className="size-4 accent-primary"
                                                checked={allSelected}
                                                onChange={toggleAll}
                                            />
                                        </TableHead>
                                        <TableHead>ID</TableHead>
                                        <TableHead className="w-[15%]">LAYANAN</TableHead>
                                        <TableHead>TARGET</TableHead>
                                        <TableHead>JUMLAH</TableHead>
                                        <TableHead>HARGA</TableHead>
                                        <TableHead>STATUS</TableHead>
                                        <TableHead>TANGGAL</TableHead>
                                        <TableHead>AKSI</TableHead>
                                        <TableHead>DETAIL</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {rows.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan={10} className="py-8 text-center text-sm text-muted-foreground">
                                                Belum ada riwayat order.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        rows.map((order) => (
                                            <TableRow key={order.id}>
                                                <TableCell>
                                                    <input
                                                        type="checkbox"
                                                        value={order.id}
                                                        aria-label={`Pilih pesanan ${order.id}`}
                                                        className="size-4 accent-primary"
                                                        checked={selectedSet.has(order.id)}
                                                        onChange={() => toggleRow(order.id)}
                                                    />
                                                </TableCell>
                                                <TableCell>
                                                    <div className="flex items-center gap-2">
                                                        <span className="font-mono text-sm">{order.id}</span>
                                                        <Button
                                                            variant="secondary"
                                                            size="icon"
                                                            className="size-7"
                                                            aria-label={`Salin ID pesanan ${order.id}`}
                                                            onClick={() => copyRowId(order.id)}
                                                        >
                                                            <Copy className="size-3.5" aria-hidden="true" />
                                                        </Button>
                                                    </div>
                                                </TableCell>
                                                <TableCell className="max-w-[220px] truncate">
                                                    {order.service_id ? `${order.service_id} - ` : ''}
                                                    {displayValue(order.service)}
                                                </TableCell>
                                                <TableCell>
                                                    <div className="flex items-center gap-2">
                                                        <Input
                                                            type="text"
                                                            id={`target-${order.id}`}
                                                            className="h-8 min-w-[150px]"
                                                            value={order.target ?? ''}
                                                            readOnly
                                                        />
                                                        <Button
                                                            type="button"
                                                            variant="secondary"
                                                            size="icon"
                                                            className="size-8 shrink-0"
                                                            aria-label={`Salin target pesanan ${order.id}`}
                                                            onClick={() => copyTarget(order.target)}
                                                        >
                                                            <Copy className="size-3.5" aria-hidden="true" />
                                                        </Button>
                                                    </div>
                                                </TableCell>
                                                <TableCell>{formatInteger(order.quantity)}</TableCell>
                                                <TableCell>{formatRupiah(order.price)}</TableCell>
                                                <TableCell>
                                                    <StatusBadge
                                                        status={order.status}
                                                        quantity={order.quantity}
                                                        remains={order.remains}
                                                    />
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    {displayValue(order.created_at)}
                                                </TableCell>
                                                <TableCell>
                                                    <OrderActions
                                                        order={order}
                                                        actionLoading={actionLoading}
                                                        onRefill={confirmRefill}
                                                        onCancel={confirmCancel}
                                                    />
                                                </TableCell>
                                                <TableCell>
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() => openDetail(order.id)}
                                                    >
                                                        Detail
                                                    </Button>
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>
                            </div>
                        </TableLoadingOverlay>

                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div>{links.length > 0 && <PaginationLinks links={links} />}</div>
                            <span className="text-sm text-muted-foreground">
                                Total data: {formatInteger(orders?.total ?? rows.length)}
                            </span>
                        </div>
                    </CardContent>
                </Card>
            </div>

            <Dialog open={showRefillInfo} onOpenChange={setShowRefillInfo}>
                <DialogContent className="sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <Info className="size-4" aria-hidden="true" />
                            Informasi Refill
                        </DialogTitle>
                        <DialogDescription>Informasi untuk layanan refill.</DialogDescription>
                    </DialogHeader>

                    <Alert className="border-amber-200 bg-amber-50 text-amber-900">
                        <Info className="size-4" aria-hidden="true" />
                        <AlertTitle>Informasi Untuk Layanan Refill</AlertTitle>
                        <AlertDescription className="text-amber-900/90">
                            <ul className="list-inside list-disc space-y-1">
                                <li>
                                    Hanya <b>
                                        <em>tombol refill</em>
                                    </b>{' '}
                                    yang berwarna <b>
                                        <em>abu-abu / biru</em>
                                    </b>{' '}
                                    yang bisa dilakukan refill.
                                </li>
                                <li>
                                    Gunakan <b>
                                        <em>tombol refill</em>
                                    </b>{' '}
                                    ini hanya ketika pesanan Anda mengalami drop.
                                </li>
                                <li>
                                    Anda dapat menggunakan <b>
                                        <em>tombol refill</em>
                                    </b>{' '}
                                    kembali setelah 24 jam terakhir kali Anda menggunakannya.
                                </li>
                                <li>
                                    Jika <b>
                                        <em>tombol refill</em>
                                    </b>{' '}
                                    berwarna merah artinya <b>
                                        <em>tombol refill</em>
                                    </b>{' '}
                                    belum bisa digunakan.
                                </li>
                                <li>
                                    Jika <b>
                                        <em>tombol refill</em>
                                    </b>{' '}
                                    berwarna biru namun responnya adalah <em>"Refill not allowed"</em> artinya fitur
                                    refill pada pesanan tersebut belum bisa digunakan, namun Anda bisa mencoba kembali
                                    secara berkala.
                                </li>
                                <li>
                                    Anda harus menunggu selama 1-3 hari setelah pesanan Anda <em>Success</em> untuk dapat
                                    menggunakan fitur refill.
                                </li>
                            </ul>
                        </AlertDescription>
                    </Alert>

                    <DialogFooter>
                        <Button variant="destructive" onClick={() => setShowRefillInfo(false)}>
                            <X className="size-4" aria-hidden="true" />
                            Tutup
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={detailOpen} onOpenChange={handleDetailOpenChange}>
                <DialogContent className="max-w-3xl sm:max-w-3xl max-h-[90vh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>Detail Pesanan #{detailId}</DialogTitle>
                        <DialogDescription className="sr-only">
                            Rincian data pesanan #{detailId}.
                        </DialogDescription>
                    </DialogHeader>

                    {detailLoading ? (
                        <p className="text-sm text-muted-foreground">Memuat detail...</p>
                    ) : detailError ? (
                        <Alert variant="destructive">
                            <AlertTitle>Gagal</AlertTitle>
                            <AlertDescription>{detailError}</AlertDescription>
                        </Alert>
                    ) : detail?.order ? (
                        <OrderDetailContent key={detail.order.id} order={detail.order} inDialog />
                    ) : null}
                </DialogContent>
            </Dialog>
        </UserLayout>
    );
}
