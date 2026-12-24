import { Head } from '@inertiajs/react';
import {
    CheckCircle2,
    Clock,
    Copy,
    Eye,
    History,
    Info,
    Loader2,
    RotateCcw,
    Search,
    X,
    XCircle,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Alert, AlertDescription, AlertTitle } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Checkbox } from '../../../components/ui/checkbox.jsx';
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
import { Tooltip, TooltipContent, TooltipTrigger } from '../../../components/ui/tooltip.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import UserLayout from '../../../Layouts/UserLayout.jsx';
import { formatInteger, formatRupiah } from '../../../lib/utils.js';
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
 * - Kolom aksi baris berisi ikon (pola wuzzuser): ikon mata biru untuk
 *   membuka modal detail (detail dimuat dari /order/history/{id}), ikon
 *   refill hijau (atau hijau pucat + popover countdown saat cooldown),
 *   dan ikon cancel merah bila status/flag mengizinkan. Detail tetap
 *   ditampilkan dalam Dialog modal tanpa tombol aksi di dalamnya.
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

// Aturan visibilitas tombol aksi:
// - Order yang sudah direfund (is_refund != 0) tidak boleh aksi apa pun.
// - Refill mengikuti perilaku legacy: tampil selama layanan mendukung refill
//   (is_refill), tanpa syarat status. Kelayakan cooldown ditentukan backend
//   lewat refill_available/next_refill (tombol disabled + popover countdown).
// - Cancel tidak untuk status final/terminal (selaras dengan
//   OrderActionService::actionAllowed).
const CANCEL_BLOCKED_STATUSES = ['success', 'completed', 'error', 'partial', 'canceled', 'cancelled'];

function resolveActionVisibility(order) {
    const status = String(order?.status ?? '')
        .trim()
        .toLowerCase();
    const isRefunded = Number(order?.is_refund ?? 0) !== 0;

    return {
        showRefill: !isRefunded && Boolean(order?.is_refill),
        showCancel: !isRefunded && Boolean(order?.is_cancel) && !CANCEL_BLOCKED_STATUSES.includes(status),
    };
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

function formatCountdownText(label, nextValue, fallbackMessage = null) {
    const target = parseDateTime(nextValue);
    const unavailableMessage = fallbackMessage ?? `${label} belum tersedia.`;

    if (!target) {
        return unavailableMessage;
    }

    const diff = target.getTime() - Date.now();

    if (diff <= 0) {
        return unavailableMessage;
    }

    const totalSeconds = Math.max(1, Math.ceil(diff / 1000));
    const days = Math.floor(totalSeconds / 86400);
    const hours = Math.floor((totalSeconds % 86400) / 3600);
    const minutes = Math.floor((totalSeconds % 3600) / 60);
    const seconds = totalSeconds % 60;
    const parts = [];

    if (days > 0) {
        parts.push(`${days} hari`);
    }

    parts.push(`${hours} jam`, `${minutes} menit`, `${seconds} detik`);

    return `${label} tersedia dalam ${parts.join(' ')}`;
}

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

    return <p>{formatCountdownText(label, nextValue, fallbackMessage)}</p>;
}

const GREEN_TOOLTIP_CLASS = 'bg-green-500 text-white hover:bg-green-500/90';
const GREEN_ARROW_CLASS =
    'bg-green-500 fill-green-500 z-50 size-2.5 translate-y-[calc(-50%_-_2px)] rotate-45 rounded-[2px]';
const RED_TOOLTIP_CLASS = 'bg-red-500 text-white hover:bg-red-500/90';
const RED_ARROW_CLASS =
    'bg-red-500 fill-red-500 z-50 size-2.5 translate-y-[calc(-50%_-_2px)] rotate-45 rounded-[2px]';

function RowActions({ order, actionLoading, onRefill, onCancel, onDetail }) {
    const [openPopover, setOpenPopover] = useState(null);
    const { showRefill, showCancel } = resolveActionVisibility(order);
    const refillAvailable = order.refill_available === true;
    const cancelAvailable = order.cancel_available === true;
    const refillLoading = actionLoading === `refill-${order.id}`;
    const cancelLoading = actionLoading === `cancel-${order.id}`;
    const rowBusy = refillLoading || cancelLoading;

    return (
        <div className="flex items-center justify-center gap-1.5">
            <Tooltip>
                <TooltipTrigger asChild>
                    <Button
                        type="button"
                        size="icon"
                        className="size-7 bg-sky-600 text-white hover:bg-sky-700"
                        aria-label={`Lihat detail pesanan ${order.id}`}
                        onClick={() => onDetail(order)}
                    >
                        <Eye className="size-4" aria-hidden="true" />
                    </Button>
                </TooltipTrigger>
                <TooltipContent>
                    <p>Lihat Detail</p>
                </TooltipContent>
            </Tooltip>

            {showRefill &&
                (refillAvailable ? (
                    <Tooltip>
                        <TooltipTrigger asChild>
                            <Button
                                type="button"
                                variant="success"
                                size="icon"
                                className="size-7"
                                disabled={rowBusy}
                                aria-label={`Refill pesanan ${order.id}`}
                                onClick={() => onRefill(order)}
                            >
                                {refillLoading ? (
                                    <Loader2 className="size-4 animate-spin" aria-hidden="true" />
                                ) : (
                                    <RotateCcw className="size-4" aria-hidden="true" />
                                )}
                            </Button>
                        </TooltipTrigger>
                        <TooltipContent className={GREEN_TOOLTIP_CLASS} arrowClassName={GREEN_ARROW_CLASS}>
                            <p>Isi ulang</p>
                        </TooltipContent>
                    </Tooltip>
                ) : (
                    <Popover
                        open={openPopover === 'refill'}
                        onOpenChange={(open) => setOpenPopover(open ? 'refill' : null)}
                    >
                        <PopoverTrigger asChild>
                            <span className="inline-flex cursor-not-allowed">
                                <Button
                                    type="button"
                                    variant="success"
                                    size="icon"
                                    disabled
                                    className="pointer-events-none size-7"
                                    aria-label={`Refill pesanan ${order.id} belum tersedia`}
                                >
                                    <RotateCcw className="size-4" aria-hidden="true" />
                                </Button>
                            </span>
                        </PopoverTrigger>
                        <PopoverContent
                            align="center"
                            className="w-auto max-w-xs border-green-500 bg-green-500 p-2 text-xs text-white"
                        >
                            <CountdownPopoverBody
                                label="Isi ulang"
                                nextValue={order.next_refill}
                                fallbackMessage="Refill belum tersedia."
                            />
                        </PopoverContent>
                    </Popover>
                ))}

            {showCancel &&
                (cancelAvailable ? (
                    <Tooltip>
                        <TooltipTrigger asChild>
                            <Button
                                type="button"
                                variant="destructive"
                                size="icon"
                                className="size-7"
                                disabled={rowBusy}
                                aria-label={`Cancel pesanan ${order.id}`}
                                onClick={() => onCancel(order)}
                            >
                                {cancelLoading ? (
                                    <Loader2 className="size-4 animate-spin" aria-hidden="true" />
                                ) : (
                                    <XCircle className="size-4" aria-hidden="true" />
                                )}
                            </Button>
                        </TooltipTrigger>
                        <TooltipContent className={RED_TOOLTIP_CLASS} arrowClassName={RED_ARROW_CLASS}>
                            <p>Cancel</p>
                        </TooltipContent>
                    </Tooltip>
                ) : (
                    <Popover
                        open={openPopover === 'cancel'}
                        onOpenChange={(open) => setOpenPopover(open ? 'cancel' : null)}
                    >
                        <PopoverTrigger asChild>
                            <span className="inline-flex cursor-not-allowed">
                                <Button
                                    type="button"
                                    variant="destructive"
                                    size="icon"
                                    disabled
                                    className="pointer-events-none size-7"
                                    aria-label={`Cancel pesanan ${order.id} belum tersedia`}
                                >
                                    <XCircle className="size-4" aria-hidden="true" />
                                </Button>
                            </span>
                        </PopoverTrigger>
                        <PopoverContent
                            align="center"
                            className="w-auto max-w-xs border-red-500 bg-red-500 p-2 text-xs text-white"
                        >
                            <CountdownPopoverBody
                                label="Cancel"
                                nextValue={order.next_cancel}
                                fallbackMessage="Cancel belum tersedia."
                            />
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

export default function OrderHistory({ orders, filters }) {
    const confirm = useConfirm();
    const rows = orders?.data ?? [];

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
        const successFallback = isRefill
            ? 'Refill berhasil diproses'
            : 'Cancel berhasil diproses, Mohon tunggu 10-20 Menit';
        const errorFallback = isRefill ? 'Gagal memproses refill.' : 'Gagal memproses cancel.';

        confirm({
            title: isRefill ? 'Konfirmasi Refill' : 'Konfirmasi Cancel',
            description: isRefill
                ? `Ajukan refill untuk pesanan #${order.id}? Permintaan refill akan diproses oleh sistem.`
                : `Batalkan pesanan #${order.id}? Pesanan tidak dapat dibatalkan setelah diproses.`,
            confirmLabel: isRefill ? 'Refill' : 'Cancel',
            cancelLabel: isRefill ? 'Tutup' : 'Batal',
            confirmVariant: isRefill ? 'default' : 'destructive',
            onConfirm: async () => {
                setActionLoading(loadingKey);

                const csrfToken =
                    document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

                try {
                    const response = await fetch(endpoint, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                        },
                        body: JSON.stringify({}),
                    });

                    let payload = {};

                    try {
                        payload = await response.json();
                    } catch {
                        payload = {};
                    }

                    if (response.ok && payload?.status !== false) {
                        toast.success('Berhasil!', {
                            description: payload?.message || successFallback,
                        });
                    } else {
                        toast.error('Gagal!', {
                            description: payload?.message || errorFallback,
                        });
                    }
                } catch {
                    toast.error('Gagal!', { description: errorFallback });
                } finally {
                    setActionLoading((current) => (current === loadingKey ? null : current));
                }
            },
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

    const columns = [
        {
            id: 'select',
            header: () => (
                <Checkbox
                    id="select-all"
                    aria-label="Pilih semua pesanan"
                    checked={allSelected}
                    onCheckedChange={toggleAll}
                />
            ),
            cell: ({ row }) => (
                <Checkbox
                    value={row.original.id}
                    aria-label={`Pilih pesanan ${row.original.id}`}
                    checked={selectedSet.has(row.original.id)}
                    onCheckedChange={() => toggleRow(row.original.id)}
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
            cell: ({ row }) => {
                const order = row.original;

                return (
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
                );
            },
        },
        {
            id: 'service',
            accessorKey: 'service',
            headerName: 'LAYANAN',
            header: ({ column }) => <DataTableColumnHeader column={column} title="LAYANAN" />,
            cell: ({ row }) => {
                const order = row.original;

                return (
                    <span className="block max-w-[220px] truncate">
                        {order.service_id ? `${order.service_id} - ` : ''}
                        {displayValue(order.service)}
                    </span>
                );
            },
            width: '15%',
        },
        {
            id: 'target',
            accessorKey: 'target',
            headerName: 'TARGET',
            header: ({ column }) => <DataTableColumnHeader column={column} title="TARGET" />,
            cell: ({ row }) => {
                const order = row.original;

                return (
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
                );
            },
        },
        {
            id: 'quantity',
            accessorKey: 'quantity',
            headerName: 'JUMLAH',
            header: ({ column }) => <DataTableColumnHeader column={column} title="JUMLAH" />,
            cell: ({ row }) => formatInteger(row.original.quantity),
        },
        {
            id: 'price',
            accessorKey: 'price',
            headerName: 'HARGA',
            header: ({ column }) => <DataTableColumnHeader column={column} title="HARGA" />,
            cell: ({ row }) => formatRupiah(row.original.price),
        },
        {
            id: 'status',
            accessorKey: 'status',
            headerName: 'STATUS',
            header: ({ column }) => <DataTableColumnHeader column={column} title="STATUS" />,
            cell: ({ row }) => {
                const order = row.original;

                return (
                    <StatusBadge status={order.status} quantity={order.quantity} remains={order.remains} />
                );
            },
        },
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'TANGGAL',
            header: ({ column }) => <DataTableColumnHeader column={column} title="TANGGAL" />,
            cell: ({ row }) => <span className="whitespace-nowrap">{displayValue(row.original.created_at)}</span>,
        },
        {
            id: 'actions',
            header: () => null,
            enableSorting: false,
            enableHiding: false,
            width: '96px',
            cell: ({ row }) => {
                const order = row.original;

                return (
                    <RowActions
                        order={order}
                        actionLoading={actionLoading}
                        onRefill={confirmRefill}
                        onCancel={confirmCancel}
                        onDetail={() => openDetail(order.id)}
                    />
                );
            },
        },
    ];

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

                        <DataTable
                            columns={columns}
                            tableData={orders}
                            isLoading={loading}
                            emptyText="Belum ada riwayat order."
                            showSearch={false}
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            showFilterCard={false}
                            card={false}
                        />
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
