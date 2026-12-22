import { Head, Link, useForm } from '@inertiajs/react';
import { Copy, Filter, History, RotateCcw, X } from 'lucide-react';
import { useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';

import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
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
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import UserLayout from '../../../Layouts/UserLayout.jsx';
import { formatRupiah } from '../../../lib/utils.js';
import { displayValue } from '../../guest/_shared.js';
import { DepositDetailContent } from './detail.jsx';

const SEARCH_DEBOUNCE_MS = 200;

const STATUS_SUGGESTIONS = ['Pending', 'Success', 'Canceled'];

// Warna badge mengikuti Lib::status_deposit CI.
const STATUS_VARIANTS = {
    Pending: 'amber',
    Success: 'green',
    Canceled: 'red',
};

function StatusBadge({ status }) {
    return (
        <Badge variant={STATUS_VARIANTS[status] ?? 'secondary'} className="uppercase">
            {String(displayValue(status)).toUpperCase()}
        </Badge>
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

export default function DepositHistory({ deposits, filters }) {
    const rows = deposits?.data ?? [];

    // Hook live-filter: submit via FormData tanpa mengubah URL browser.
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({
        action: '/deposit/history',
        debounce: SEARCH_DEBOUNCE_MS,
    });

    const [showFilter, setShowFilter] = useState(false);
    const [selected, setSelected] = useState([]);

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
            const res = await fetch(`/deposit/history/${id}`, {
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

    const [cancelOpen, setCancelOpen] = useState(false);
    const [cancelDeposit, setCancelDeposit] = useState(null);

    const { data, setData, post, processing, errors, clearErrors } = useForm({
        password: '',
    });

    const openCancel = (deposit) => {
        clearErrors();
        setData('password', '');
        setCancelDeposit(deposit);
        setCancelOpen(true);
    };

    const closeCancel = () => {
        setCancelOpen(false);
        setCancelDeposit(null);
        setData('password', '');
        clearErrors();
    };

    const handleCancelOpenChange = (open) => {
        if (open) {
            setCancelOpen(true);
        } else {
            closeCancel();
        }
    };

    const submitCancel = (event) => {
        event.preventDefault();

        if (!cancelDeposit) {
            return;
        }

        post(`/deposit/${cancelDeposit.id}/cancel`, {
            preserveScroll: true,
            onError: () => setCancelOpen(true),
            onSuccess: () => closeCancel(),
        });
    };

    const rowSelection = useMemo(
        () => Object.fromEntries(selected.map((id) => [String(id), true])),
        [selected],
    );

    const handleRowSelectionChange = (selection) => {
        const nextIds = Object.keys(selection ?? {})
            .filter((key) => selection[key])
            .map((key) => (/^\d+$/.test(key) ? Number(key) : key));

        setSelected(nextIds);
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

    const columns = [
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
                    disabled={rows.length === 0}
                    aria-label="Pilih semua deposit"
                />
            ),
            cell: ({ row }) => (
                <Checkbox
                    checked={row.getIsSelected()}
                    onCheckedChange={(checked) => row.toggleSelected(Boolean(checked))}
                    aria-label={`Pilih deposit ${row.original.id}`}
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
                const deposit = row.original;

                return (
                    <div className="flex items-center gap-2">
                        <span className="font-mono text-sm whitespace-nowrap">{deposit.id}</span>
                        <Button
                            variant="secondary"
                            size="icon"
                            className="size-7"
                            aria-label={`Salin ID deposit ${deposit.id}`}
                            onClick={() => copyRowId(deposit.id)}
                        >
                            <Copy className="size-3.5" aria-hidden="true" />
                        </Button>
                    </div>
                );
            },
        },
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'TANGGAL/WAKTU',
            header: ({ column }) => <DataTableColumnHeader column={column} title="TANGGAL/WAKTU" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap">{displayValue(row.original.created_at)}</span>
            ),
        },
        {
            id: 'deposit_method_name',
            accessorKey: 'deposit_method_name',
            headerName: 'METODE DEPOSIT',
            header: ({ column }) => <DataTableColumnHeader column={column} title="METODE DEPOSIT" />,
            cell: ({ row }) => displayValue(row.original.deposit_method_name),
        },
        {
            id: 'amount',
            accessorKey: 'amount',
            headerName: 'JUMLAH',
            header: ({ column }) => <DataTableColumnHeader column={column} title="JUMLAH" />,
            cell: ({ row }) => formatRupiah(row.original.amount),
        },
        {
            id: 'balance',
            accessorKey: 'balance',
            headerName: 'SALDO DIDAPAT',
            header: ({ column }) => <DataTableColumnHeader column={column} title="SALDO DIDAPAT" />,
            cell: ({ row }) => formatRupiah(row.original.balance),
        },
        {
            id: 'status',
            accessorKey: 'status',
            headerName: 'STATUS',
            header: ({ column }) => <DataTableColumnHeader column={column} title="STATUS" />,
            cell: ({ row }) => <StatusBadge status={row.original.status} />,
        },
        {
            id: 'actions',
            headerName: 'AKSI',
            enableSorting: false,
            enableHiding: false,
            header: () => <div>AKSI</div>,
            cell: ({ row }) => {
                const deposit = row.original;

                return (
                    <div className="flex items-center gap-2">
                        {deposit.status === 'Pending' && (
                            <Button
                                type="button"
                                variant="destructive"
                                size="sm"
                                onClick={() => openCancel(deposit)}
                            >
                                Batal
                            </Button>
                        )}
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => openDetail(deposit.id)}
                        >
                            Detail
                        </Button>
                    </div>
                );
            },
        },
    ];

    return (
        <UserLayout>
            <Head title="Riwayat Deposit" />

            <div className="space-y-6">
                <div className="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">Riwayat Deposit</h1>
                        <p className="text-sm text-muted-foreground">
                            Seluruh permintaan deposit Anda beserta status dan detailnya.
                        </p>
                    </div>
                    <Button onClick={() => setShowFilter(true)}>
                        <Filter className="size-4" aria-hidden="true" />
                        Filter Data
                    </Button>
                </div>

                <Card>
                    <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-2">
                        <CardTitle className="flex items-center gap-2 text-base">
                            <History className="size-4" aria-hidden="true" />
                            Riwayat Deposit
                        </CardTitle>
                        <Button
                            variant="default"
                            size="sm"
                            className="bg-blue-600 text-white hover:bg-blue-700"
                            onClick={copySelectedIds}
                        >
                            <Copy className="size-4" aria-hidden="true" />
                            Salin ID Deposit
                        </Button>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <DataTable
                            columns={columns}
                            tableData={deposits}
                            isLoading={loading}
                            emptyText="Belum ada riwayat deposit."
                            showSearch={false}
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            card={false}
                            storageKey="table_user_deposit_history"
                            rowSelection={rowSelection}
                            onRowSelectionChange={handleRowSelectionChange}
                        />
                    </CardContent>
                </Card>
            </div>

            <Dialog open={showFilter} onOpenChange={setShowFilter}>
                <DialogContent className="sm:max-w-lg">
                    <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="space-y-4">
                        <DialogHeader>
                            <DialogTitle className="flex items-center gap-2">
                                <Filter className="size-4" aria-hidden="true" />
                                Filter Data
                            </DialogTitle>
                            <DialogDescription>Pilih status deposit yang ingin ditampilkan.</DialogDescription>
                        </DialogHeader>

                        <div className="space-y-2">
                            <Label htmlFor="deposit-status">Filter Status</Label>
                            <Input
                                type="text"
                                id="deposit-status"
                                name="status"
                                list="deposit-status-suggestions"
                                defaultValue={filters?.status ?? ''}
                                placeholder="Semua status"
                                autoComplete="off"
                            />
                            <datalist id="deposit-status-suggestions">
                                {STATUS_SUGGESTIONS.map((status) => (
                                    <option key={status} value={status} />
                                ))}
                            </datalist>
                        </div>

                        <DialogFooter className="flex-col gap-2 sm:flex-row sm:justify-between">
                            <Button asChild variant="destructive">
                                <Link href="/deposit/history">
                                    <RotateCcw className="size-4" aria-hidden="true" />
                                    Reset
                                </Link>
                            </Button>
                            <div className="flex gap-2 sm:justify-end">
                                <Button variant="outline" onClick={() => setShowFilter(false)}>
                                    <X className="size-4" aria-hidden="true" />
                                    Tutup
                                </Button>
                                <Button type="submit">
                                    <Filter className="size-4" aria-hidden="true" />
                                    Filter
                                </Button>
                            </div>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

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
                        <DepositDetailContent deposit={detailData.deposit} inDialog />
                    ) : null}
                </DialogContent>
            </Dialog>

            <Dialog open={cancelOpen} onOpenChange={handleCancelOpenChange}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Batalkan Deposit #{cancelDeposit?.id ?? ''}</DialogTitle>
                        <DialogDescription>
                            Masukkan password akun Anda untuk membatalkan permintaan deposit Pending ini.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitCancel} className="space-y-4">
                        <div className="space-y-2">
                            <Label htmlFor="history-cancel-password" isRequired>
                                Password
                            </Label>
                            <Input
                                type="password"
                                id="history-cancel-password"
                                name="password"
                                value={data.password}
                                onChange={(event) => setData('password', event.target.value)}
                                autoComplete="current-password"
                                autoFocus
                            />
                            {errors.password && (
                                <p className="text-sm text-destructive">{errors.password}</p>
                            )}
                            {errors.deposit && (
                                <p className="text-sm text-destructive">{errors.deposit}</p>
                            )}
                        </div>

                        <DialogFooter className="flex justify-end gap-2">
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={closeCancel}
                                disabled={processing}
                            >
                                Tutup
                            </Button>
                            <Button type="submit" variant="destructive" disabled={processing}>
                                {processing ? 'Mohon Tunggu...' : 'Batalkan Deposit'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </UserLayout>
    );
}
