import { Head, Link, usePage } from '@inertiajs/react';
import { Copy, Eye, Filter, History, X } from 'lucide-react';
import { useMemo, useRef, useState } from 'react';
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
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../../../components/ui/select.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import TableLoadingOverlay from '../../../components/table-loading-overlay.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import UserLayout from '../../../Layouts/UserLayout.jsx';
import { cn, formatInteger } from '../../../lib/utils.js';
import { ALL_SELECT_VALUE, cleanPageLabel } from '../../guest/_shared.js';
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

function PaginationLinks({ links }) {
    return (
        <nav className="flex flex-wrap items-center gap-1" aria-label="Pagination riwayat refill">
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

export default function RefillHistory({ refills, filters = {}, rowsOptions = [10, 25, 50, 100], statusOptions = [] }) {
    const page = usePage();
    const pathname = (page.url ?? '').split('?')[0] || '/order/refill-history';

    const rows = refills?.data ?? [];
    const links = refills?.links ?? [];

    const [status, setStatus] = useState(filters?.status ?? '');
    const [limit, setLimit] = useState(filters?.rows ? String(filters.rows) : '10');
    const [selected, setSelected] = useState([]);
    const [showFilter, setShowFilter] = useState(false);
    const [detailOpen, setDetailOpen] = useState(false);
    const [detailId, setDetailId] = useState(null);
    const [detail, setDetail] = useState(null);
    const [detailLoading, setDetailLoading] = useState(false);
    const [detailError, setDetailError] = useState(null);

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
                        <TableLoadingOverlay loading={loading}>
                            <div className="overflow-x-auto">
                                <Table className="min-w-[820px]">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead className="w-10">
                                            <input
                                                type="checkbox"
                                                id="select-all"
                                                aria-label="Pilih semua refill"
                                                className="size-4 accent-primary"
                                                checked={allSelected}
                                                onChange={toggleAll}
                                            />
                                        </TableHead>
                                        <TableHead>ID REFILL</TableHead>
                                        <TableHead>ID PESANAN</TableHead>
                                        <TableHead className="w-[30%]">LAYANAN</TableHead>
                                        <TableHead>TARGET</TableHead>
                                        <TableHead>STATUS</TableHead>
                                        <TableHead>TANGGAL/WAKTU</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {rows.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan={7} className="py-8 text-center text-sm text-muted-foreground">
                                                Belum ada riwayat refill.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        rows.map((row) => (
                                            <TableRow key={row.id}>
                                                <TableCell>
                                                    <input
                                                        type="checkbox"
                                                        value={row.id}
                                                        aria-label={`Pilih refill ${row.refill_id}`}
                                                        className="size-4 accent-primary"
                                                        checked={selectedSet.has(row.id)}
                                                        onChange={() => toggleRow(row.id)}
                                                    />
                                                </TableCell>
                                                <TableCell className="font-mono text-sm">
                                                    {displayValue(row.refill_id)}
                                                </TableCell>
                                                <TableCell>
                                                    {row.order_id ? (
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            className="font-mono"
                                                            title="Detail"
                                                            aria-label={`Detail pesanan #${row.order_id}`}
                                                            onClick={() => openDetail(row.order_id)}
                                                        >
                                                            <Eye className="size-4" aria-hidden="true" />
                                                            #{row.order_id}
                                                        </Button>
                                                    ) : (
                                                        '-'
                                                    )}
                                                </TableCell>
                                                <TableCell className="max-w-[240px] truncate">
                                                    {displayValue(row.service)}
                                                </TableCell>
                                                <TableCell>
                                                    <Input
                                                        type="text"
                                                        title="Click to copy"
                                                        id={`target-${row.refill_id}`}
                                                        className="h-8 min-w-[150px]"
                                                        value={row.target ?? ''}
                                                        onClick={() => copyTarget(row.target)}
                                                        readOnly
                                                    />
                                                </TableCell>
                                                <TableCell>
                                                    <StatusBadge status={row.status} />
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    {displayValue(row.created_at)}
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
                                Total data: {formatInteger(refills?.total ?? rows.length)}
                            </span>
                        </div>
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
