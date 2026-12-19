import { useRef, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { Check, Eye, Filter, RotateCcw, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../../components/ui/dialog.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import TableLoadingOverlay from '../../../components/table-loading-overlay.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import { formatDateTime, formatInteger, formatRupiah } from '../../../lib/utils.js';
import { DepositDetailContent } from './Show.jsx';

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

// Mapping status_deposit (Lib.php CI) ke variant Badge token tema.
const STATUS_BADGE_VARIANTS = {
    Pending: 'amber',
    Success: 'green',
    Canceled: 'red',
};

function StatusBadge({ status }) {
    return (
        <Badge variant={STATUS_BADGE_VARIANTS[status] ?? 'secondary'} className="uppercase">
            {displayValue(status)}
        </Badge>
    );
}

function Pagination({ links }) {
    if (!links || links.length === 0) {
        return null;
    }

    return (
        <nav className="flex flex-wrap items-center gap-1.5" aria-label="Pagination deposit">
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

// Select native bergaya shadcn: form filter GET harus tetap mengirim field
// `status`/`search`, termasuk opsi kosong "Semua status".
const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export default function DepositIndex({ deposits, filters = {}, statuses = [] }) {
    const confirm = useConfirm();
    const rows = deposits?.data ?? [];
    const links = deposits?.links ?? [];

    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    const [detailOpen, setDetailOpen] = useState(false);
    const [detailLoading, setDetailLoading] = useState(false);
    const [detailError, setDetailError] = useState(null);
    const [detailData, setDetailData] = useState(null);
    const [detailId, setDetailId] = useState(null);
    const detailRequestRef = useRef(0);

    const closeDetail = () => {
        detailRequestRef.current += 1;
        setDetailOpen(false);
        setDetailLoading(false);
        setDetailError(null);
        setDetailData(null);
        setDetailId(null);
    };

    const openDetail = async (id) => {
        const requestId = detailRequestRef.current + 1;
        detailRequestRef.current = requestId;
        setDetailId(id);
        setDetailOpen(true);
        setDetailLoading(true);
        setDetailError(null);
        setDetailData(null);

        try {
            const res = await fetch(`/admin/deposit/${id}`, {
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

    const handleConfirm = (deposit) => {
        confirm({
            title: 'Konfirmasi Deposit',
            description: `Konfirmasi deposit #${deposit.id} sebesar ${formatRupiah(deposit.balance)}?`,
            confirmLabel: 'Konfirmasi',
            confirmVariant: 'default',
            onConfirm: () => {
                router.post(`/admin/deposit/${deposit.id}/confirm`, {}, { preserveScroll: true });
            },
        });
    };

    const handleDelete = (deposit) => {
        confirm({
            title: 'Hapus Deposit',
            description: `Hapus deposit #${deposit.id}?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`/admin/deposit/${deposit.id}`, { preserveScroll: true });
            },
        });
    };

    return (
        <AdminLayout>
            <Head title="Deposit Admin" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Deposit</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {deposits?.total ? `${formatInteger(deposits.total)} deposit ditemukan.` : 'Kelola deposit pengguna.'}
                    </p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Deposit</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid w-48 gap-2">
                                <Label htmlFor="deposit-status">Status</Label>
                                <select id="deposit-status" name="status" defaultValue={filters.status ?? ''} className={SELECT_CLASS}>
                                    <option value="">Semua status</option>
                                    {statuses.map((status) => (
                                        <option key={status} value={status}>
                                            {status}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid w-64 gap-2">
                                <Label htmlFor="deposit-search">Cari (ID / username / metode)</Label>
                                <Input
                                    id="deposit-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Kata kunci"
                                    autoComplete="off"
                                />
                            </div>
                            <Button type="submit" size="sm">
                                <Filter className="h-4 w-4" aria-hidden="true" />
                                Filter
                            </Button>
                            <Button type="button" variant="outline" size="sm" asChild>
                                <Link href="/admin/deposit">
                                    <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                    Reset
                                </Link>
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Deposit</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <TableLoadingOverlay loading={loading}>
                            <Table className="min-w-[900px]">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>ID</TableHead>
                                        <TableHead>Tanggal/Waktu</TableHead>
                                        <TableHead>Pengguna</TableHead>
                                        <TableHead>Metode Deposit</TableHead>
                                        <TableHead>Jumlah</TableHead>
                                        <TableHead>Saldo Didapat</TableHead>
                                        <TableHead className="text-center">Status</TableHead>
                                        <TableHead>Aksi</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {rows.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan="8" className="h-24 text-center text-muted-foreground">
                                                Belum ada deposit.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        rows.map((deposit) => (
                                            <TableRow key={deposit.id} className="align-top">
                                                <TableCell className="font-medium whitespace-nowrap">{deposit.id}</TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">{formatDateTime(deposit.created_at)}</TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">
                                                    {deposit.username ?? (deposit.user_id ? `#${deposit.user_id}` : '-')}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">{displayValue(deposit.deposit_method_name)}</TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">{formatRupiah(deposit.amount)}</TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">{formatRupiah(deposit.balance)}</TableCell>
                                                <TableCell className="text-center whitespace-nowrap">
                                                    <StatusBadge status={deposit.status} />
                                                </TableCell>
                                                <TableCell>
                                                    <div className="flex items-center gap-1.5">
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            onClick={() => handleConfirm(deposit)}
                                                            disabled={deposit.status !== 'Pending'}
                                                            title={
                                                                deposit.status === 'Pending'
                                                                    ? 'Konfirmasi'
                                                                    : 'Hanya deposit Pending yang dapat dikonfirmasi'
                                                            }
                                                        >
                                                            <Check className="h-4 w-4" aria-hidden="true" />
                                                            Konfirmasi
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() => openDetail(deposit.id)}
                                                            title="Detail"
                                                            aria-label="Detail"
                                                        >
                                                            <Eye className="h-4 w-4" aria-hidden="true" />
                                                            Detail
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            variant="destructive"
                                                            size="sm"
                                                            onClick={() => handleDelete(deposit)}
                                                            title="Hapus"
                                                        >
                                                            <Trash2 className="h-4 w-4" aria-hidden="true" />
                                                            Hapus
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
                                {deposits?.total !== undefined && (
                                    <span className="text-sm text-muted-foreground">Total data: {formatInteger(deposits.total)}</span>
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
                        <DialogTitle>Detail Deposit #{detailId ?? ''}</DialogTitle>
                        <DialogDescription className="sr-only">Informasi detail deposit.</DialogDescription>
                    </DialogHeader>
                    {detailLoading ? (
                        <p className="py-6 text-center text-sm text-muted-foreground">Memuat detail...</p>
                    ) : detailError ? (
                        <Alert variant="destructive">{detailError}</Alert>
                    ) : detailData ? (
                        <DepositDetailContent
                            deposit={detailData.deposit}
                            statuses={detailData.statuses ?? []}
                            inDialog
                        />
                    ) : null}
                </DialogContent>
            </Dialog>
        </AdminLayout>
    );
}
