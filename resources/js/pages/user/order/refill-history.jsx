import { Head, usePage } from '@inertiajs/react';
import { Copy, Eye, Filter, History, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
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
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../../../components/ui/select.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import UserLayout from '../../../Layouts/UserLayout.jsx';
import { cn } from '../../../lib/utils.js';
import { ALL_SELECT_VALUE } from '../../guest/_shared.js';
import { OrderDetailContent } from './detail.jsx';

/**
 * Riwayat Refill — presentasi Tailwind + shadcn (pola wuzzuser order/refill):
 * heading halaman, Card berisi tabel, dan pagination Laravel.
 *
 * Kontrak dipertahankan persis dari versi CI:
 * - props { refills, filters, rowsOptions, statusOptions }.
 * - Filter jumlah baris/status/pencarian memakai `useLiveFilterForm` ke
 *   pathname halaman dengan query rows/status/search (nilai default 10 dan
 *   kosong tidak dikirim), debounce, `preserveUrl: true` sehingga URL
 *   browser tidak berubah.
 * - Copy ID refill terpilih (clipboard API + fallback textarea) dan copy
 *   target per baris.
 * - ID pesanan menaut ke /order/history/{order_id}.
 * - Badge status refill: teks UPPERCASE, warna mengikuti Lib::status_order
 *   CI (pending=warning, processing/in progress=info, success=success,
 *   error=danger, partial/canceled=netral).
 */

const SEARCH_DEBOUNCE_MS = 200;

// Warna badge mengikuti Lib::status_order CI (kunci kecil = status refill).
const STATUS_BADGE_CLASS = {
    pending: 'border-amber-200 bg-amber-50 text-amber-700',
    processing: 'border-blue-200 bg-blue-50 text-blue-700',
    'in progress': 'border-blue-200 bg-blue-50 text-blue-700',
    success: 'border-emerald-200 bg-emerald-50 text-emerald-700',
    partial: 'text-muted-foreground',
    canceled: 'text-muted-foreground',
    error: 'border-red-200 bg-red-50 text-red-700',
};

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

function StatusBadge({ status }) {
    const key = String(status ?? '').toLowerCase();

    return (
        <Badge variant="outline" className={cn('uppercase', STATUS_BADGE_CLASS[key] ?? 'text-muted-foreground')}>
            {String(displayValue(status)).toUpperCase()}
        </Badge>
    );
}

export default function RefillHistory({ refills, filters = {}, rowsOptions = [10, 25, 50, 100], statusOptions = [] }) {
    const page = usePage();
    const pathname = (page.url ?? '').split('?')[0] || '/order/refill-history';

    const rows = refills?.data ?? [];
    const rowsKey = rows.map((row) => row.id).join(',');

    const [status, setStatus] = useState(filters?.status ?? '');
    const [limit, setLimit] = useState(filters?.rows ? String(filters.rows) : '10');
    const [selected, setSelected] = useState([]);
    const [showFilter, setShowFilter] = useState(false);
    const [detailOpen, setDetailOpen] = useState(false);
    const [detailId, setDetailId] = useState(null);
    const [detail, setDetail] = useState(null);
    const [detailLoading, setDetailLoading] = useState(false);
    const [detailError, setDetailError] = useState(null);

    useEffect(() => {
        setSelected((previous) => (previous.length === 0 ? previous : []));
    }, [rowsKey]);

    // Hook live-filter: submit via FormData tanpa mengubah URL browser.
    const { formRef, loading, onSubmit, onChange, submitNow } = useLiveFilterForm({
        action: pathname,
        debounce: SEARCH_DEBOUNCE_MS,
    });

    // Nilai rows/status disimpan di hidden input uncontrolled agar langsung
    // terbaca FormData saat submitNow dipanggil pada handler yang sama.
    const rowsInputRef = useRef(null);
    const statusInputRef = useRef(null);

    const applyRows = (value) => {
        const next = String(value);
        setLimit(next);

        if (rowsInputRef.current) {
            rowsInputRef.current.value = next;
        }

        submitNow();
    };

    const applyStatus = (value) => {
        const next = value === ALL_SELECT_VALUE ? '' : value;
        setStatus(next);

        if (statusInputRef.current) {
            statusInputRef.current.value = next;
        }

        submitNow();
    };

    const rowSelection = Object.fromEntries(selected.map((id) => [String(id), true]));

    const handleRowSelectionChange = (selection) => {
        const nextIds = Object.keys(selection ?? {})
            .filter((key) => selection[key])
            .map((key) => (/^\d+$/.test(key) ? Number(key) : key));

        setSelected(nextIds);
    };

    const copyText = async (value) => {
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
    };

    const copyWithToast = async (value) => {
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
    };

    const copySelectedIds = async () => {
        if (selected.length === 0) {
            toast.error('Gagal!', { description: 'Tidak ada data untuk disalin.' });

            return;
        }

        await copyWithToast(selected.join(','));
    };

    const copyTarget = async (target) => {
        await copyWithToast(target);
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
            header: ({ table }) => (
                <Checkbox
                    id="select-all"
                    aria-label="Pilih semua refill"
                    checked={
                        table.getIsAllPageRowsSelected()
                            ? true
                            : table.getIsSomePageRowsSelected()
                              ? 'indeterminate'
                              : false
                    }
                    onCheckedChange={(checked) => table.toggleAllPageRowsSelected(Boolean(checked))}
                    disabled={rows.length === 0}
                />
            ),
            cell: ({ row }) => (
                <Checkbox
                    value={row.original.id}
                    aria-label={`Pilih refill ${row.original.refill_id}`}
                    checked={row.getIsSelected()}
                    onCheckedChange={(checked) => row.toggleSelected(Boolean(checked))}
                />
            ),
            enableSorting: false,
            enableHiding: false,
            width: '40px',
        },
        {
            id: 'refill_id',
            accessorKey: 'refill_id',
            headerName: 'ID REFILL',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID REFILL" />,
            cell: ({ row }) => <span className="font-mono text-sm">{displayValue(row.original.refill_id)}</span>,
        },
        {
            id: 'order_id',
            accessorKey: 'order_id',
            headerName: 'ID PESANAN',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID PESANAN" />,
            cell: ({ row }) => {
                const item = row.original;

                return item.order_id ? (
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="font-mono"
                        title="Detail"
                        aria-label={`Detail pesanan #${item.order_id}`}
                        onClick={() => openDetail(item.order_id)}
                    >
                        <Eye className="size-4" aria-hidden="true" />
                        #{item.order_id}
                    </Button>
                ) : (
                    '-'
                );
            },
        },
        {
            id: 'service',
            accessorKey: 'service',
            headerName: 'LAYANAN',
            header: ({ column }) => <DataTableColumnHeader column={column} title="LAYANAN" />,
            cell: ({ row }) => (
                <span className="block max-w-[240px] truncate">{displayValue(row.original.service)}</span>
            ),
            width: '30%',
        },
        {
            id: 'target',
            accessorKey: 'target',
            headerName: 'TARGET',
            header: ({ column }) => <DataTableColumnHeader column={column} title="TARGET" />,
            cell: ({ row }) => {
                const item = row.original;

                return (
                    <Input
                        type="text"
                        title="Click to copy"
                        id={`target-${item.refill_id}`}
                        className="h-8 min-w-[150px]"
                        value={item.target ?? ''}
                        onClick={() => copyTarget(item.target)}
                        readOnly
                    />
                );
            },
        },
        {
            id: 'status',
            accessorKey: 'status',
            headerName: 'STATUS',
            header: ({ column }) => <DataTableColumnHeader column={column} title="STATUS" />,
            cell: ({ row }) => <StatusBadge status={row.original.status} />,
        },
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'TANGGAL/WAKTU',
            header: ({ column }) => <DataTableColumnHeader column={column} title="TANGGAL/WAKTU" />,
            cell: ({ row }) => <span className="whitespace-nowrap">{displayValue(row.original.created_at)}</span>,
        },
    ];

    return (
        <UserLayout>
            <Head title="Riwayat Refill" />

            <div className="space-y-6">
                <div className="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">Riwayat Refill</h1>
                        <p className="text-sm text-muted-foreground">
                            Daftar permintaan refill pesanan Anda beserta statusnya.
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button onClick={() => setShowFilter(true)}>
                            <Filter className="size-4" aria-hidden="true" />
                            Filter Data
                        </Button>
                    </div>
                </div>

                <Card>
                    <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-2">
                        <CardTitle className="flex items-center gap-2 text-base">
                            <History className="size-4" aria-hidden="true" />
                            Riwayat Refill
                        </CardTitle>
                        <Button
                            variant="default"
                            size="sm"
                            className="bg-blue-600 text-white hover:bg-blue-700"
                            onClick={copySelectedIds}
                        >
                            <Copy className="size-4" aria-hidden="true" />
                            Salin ID Refill
                        </Button>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <DataTable
                            columns={columns}
                            tableData={refills}
                            isLoading={loading}
                            emptyText="Belum ada riwayat refill."
                            showSearch={false}
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            card={false}
                            storageKey="table_user_refill_history"
                            rowSelection={rowSelection}
                            onRowSelectionChange={handleRowSelectionChange}
                        />
                    </CardContent>
                </Card>
            </div>

            <Dialog open={showFilter} onOpenChange={setShowFilter}>
                <DialogContent className="sm:max-w-lg">
                    <form
                        ref={formRef}
                        onSubmit={onSubmit}
                        onChange={onChange}
                        className="space-y-4"
                    >
                        <input ref={rowsInputRef} type="hidden" name="rows" defaultValue={limit} />
                        <input ref={statusInputRef} type="hidden" name="status" defaultValue={status} />
                        <DialogHeader>
                            <DialogTitle className="flex items-center gap-2">
                                <Filter className="size-4" aria-hidden="true" />
                                Filter Data
                            </DialogTitle>
                            <DialogDescription>
                                Atur jumlah baris, status, dan cari ID refill.
                            </DialogDescription>
                        </DialogHeader>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div
                                className="space-y-2"
                                onChange={(event) => event.stopPropagation()}
                            >
                                <Label htmlFor="refill-rows">Jumlah Baris</Label>
                                <Select value={limit} onValueChange={applyRows}>
                                    <SelectTrigger id="refill-rows">
                                        <SelectValue placeholder="Jumlah baris" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {rowsOptions.map((option) => (
                                            <SelectItem key={option} value={String(option)}>
                                                {option}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            <div
                                className="space-y-2"
                                onChange={(event) => event.stopPropagation()}
                            >
                                <Label htmlFor="refill-status">Pilih Status</Label>
                                <Select
                                    value={status === '' ? ALL_SELECT_VALUE : status}
                                    onValueChange={applyStatus}
                                >
                                    <SelectTrigger id="refill-status">
                                        <SelectValue placeholder="Semua" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={ALL_SELECT_VALUE}>Semua</SelectItem>
                                        {statusOptions.map((option) => (
                                            <SelectItem key={`${option.value}`} value={option.value}>
                                                {option.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            <div className="space-y-2 sm:col-span-2">
                                <Label htmlFor="refill-search">Cari ID Refill</Label>
                                <Input
                                    type="text"
                                    id="refill-search"
                                    name="search"
                                    defaultValue={filters?.search ?? ''}
                                    placeholder="Cari ID Refill."
                                    onKeyDown={(event) => {
                                        if (event.key === 'Enter') {
                                            event.preventDefault();
                                            submitNow();
                                        }
                                    }}
                                    autoComplete="off"
                                />
                            </div>
                        </div>

                        <DialogFooter className="flex-col gap-2 sm:flex-row sm:justify-between">
                            <Button variant="outline" onClick={() => setShowFilter(false)}>
                                <X className="size-4" aria-hidden="true" />
                                Tutup
                            </Button>
                            <Button type="submit">
                                <Filter className="size-4" aria-hidden="true" />
                                Filter
                            </Button>
                        </DialogFooter>
                    </form>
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
