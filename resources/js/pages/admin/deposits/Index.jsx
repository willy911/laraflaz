import { useRef, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { Check, Eye, Filter, RotateCcw, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../../components/ui/dialog.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import { formatDateTime, formatInteger, formatRupiah } from '../../../lib/utils.js';
import { DepositDetailContent } from './Show.jsx';

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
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

// Select native bergaya shadcn: form filter GET harus tetap mengirim field
// `status`/`search`, termasuk opsi kosong "Semua status".
const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export default function DepositIndex({ deposits, filters = {}, statuses = [] }) {
    const confirm = useConfirm();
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

    const columns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => <span className="font-medium whitespace-nowrap">{row.original.id}</span>,
            width: '80px',
        },
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'Tanggal/Waktu',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tanggal/Waktu" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">{formatDateTime(row.original.created_at)}</span>
            ),
        },
        {
            id: 'username',
            accessorKey: 'username',
            headerName: 'Pengguna',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Pengguna" />,
            cell: ({ row }) => {
                const deposit = row.original;

                return (
                    <span className="whitespace-nowrap text-muted-foreground">
                        {deposit.username ?? (deposit.user_id ? `#${deposit.user_id}` : '-')}
                    </span>
                );
            },
        },
        {
            id: 'deposit_method_name',
            accessorKey: 'deposit_method_name',
            headerName: 'Metode Deposit',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Metode Deposit" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">
                    {displayValue(row.original.deposit_method_name)}
                </span>
            ),
        },
        {
            id: 'amount',
            accessorKey: 'amount',
            headerName: 'Jumlah',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Jumlah" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">{formatRupiah(row.original.amount)}</span>
            ),
        },
        {
            id: 'balance',
            accessorKey: 'balance',
            headerName: 'Saldo Didapat',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Saldo Didapat" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">{formatRupiah(row.original.balance)}</span>
            ),
        },
        {
            id: 'status',
            accessorKey: 'status',
            headerName: 'Status',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Status" className="justify-center" />,
            cell: ({ row }) => (
                <div className="whitespace-nowrap text-center">
                    <StatusBadge status={row.original.status} />
                </div>
            ),
            width: '120px',
        },
        {
            id: 'actions',
            headerName: 'Aksi',
            enableSorting: false,
            enableHiding: false,
            header: () => <div>Aksi</div>,
            cell: ({ row }) => {
                const deposit = row.original;

                return (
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
                );
            },
            width: '300px',
        },
    ];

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
                        <DataTable
                            columns={columns}
                            tableData={deposits}
                            isLoading={loading}
                            emptyText="Belum ada deposit."
                            showSearch={false}
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            card={false}
                            storageKey="table_admin_deposits_index"
                        />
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
