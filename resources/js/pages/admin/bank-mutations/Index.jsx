import { Head, Link } from '@inertiajs/react';
import { Filter, RotateCcw } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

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

function StatusBadge({ status }) {
    return <Badge variant="secondary">{displayValue(status)}</Badge>;
}

export default function BankMutationIndex({ logs, filters = {}, types = [], statuses = [] }) {
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ action: '/admin/bank-mutation' });

    const columns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => <span className="font-medium">{row.original.id}</span>,
        },
        {
            id: 'type',
            accessorKey: 'type',
            headerName: 'Tipe',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tipe" />,
            cell: ({ row }) => displayValue(row.original.type),
        },
        {
            id: 'name',
            accessorKey: 'name',
            headerName: 'Nama',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Nama" />,
            cell: ({ row }) => displayValue(row.original.name),
        },
        {
            id: 'transaction_id',
            accessorKey: 'transaction_id',
            headerName: 'ID Transaksi',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID Transaksi" />,
            cell: ({ row }) => (
                <span className="font-mono text-xs text-muted-foreground">
                    {displayValue(row.original.transaction_id)}
                </span>
            ),
        },
        {
            id: 'description',
            accessorKey: 'description',
            headerName: 'Deskripsi',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Deskripsi" />,
            cell: ({ row }) => (
                <span className="block max-w-[320px] whitespace-normal text-muted-foreground">
                    {displayValue(row.original.description)}
                </span>
            ),
        },
        {
            id: 'amount',
            accessorKey: 'amount',
            headerName: 'Jumlah',
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title="Jumlah" className="w-full justify-end" />
            ),
            cell: ({ row }) => (
                <span className="block whitespace-nowrap text-right tabular-nums">
                    {formatRupiah(row.original.amount)}
                </span>
            ),
        },
        {
            id: 'status',
            accessorKey: 'status',
            headerName: 'Status',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Status" />,
            cell: ({ row }) => <StatusBadge status={row.original.status} />,
        },
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'Tanggal',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tanggal" />,
            cell: ({ row }) => (
                <span className="text-muted-foreground">{displayValue(row.original.created_at)}</span>
            ),
        },
    ];

    return (
        <AdminLayout>
            <Head title="Log Mutasi Bank" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Log Mutasi Bank</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {logs?.total ? `${logs.total} mutasi ditemukan.` : 'Riwayat mutasi bank/e-money (read-only).'}
                    </p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Mutasi Bank</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid min-w-56 flex-1 gap-2">
                                <Label htmlFor="bank-search">Cari (nama / ID transaksi / deskripsi)</Label>
                                <Input
                                    id="bank-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Kata kunci"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-40 gap-2">
                                <Label htmlFor="bank-type">Tipe</Label>
                                <select id="bank-type" name="type" defaultValue={filters.type ?? ''} className={SELECT_CLASS}>
                                    <option value="">Semua</option>
                                    {types.map((type) => (
                                        <option key={type} value={type}>
                                            {type}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid w-40 gap-2">
                                <Label htmlFor="bank-status">Status</Label>
                                <select
                                    id="bank-status"
                                    name="status"
                                    defaultValue={filters.status ?? ''}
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
                            <div className="grid w-40 gap-2">
                                <Label htmlFor="bank-date-from">Dari tanggal</Label>
                                <Input
                                    id="bank-date-from"
                                    name="date_from"
                                    type="date"
                                    defaultValue={filters.date_from ?? ''}
                                />
                            </div>
                            <div className="grid w-40 gap-2">
                                <Label htmlFor="bank-date-to">Sampai tanggal</Label>
                                <Input id="bank-date-to" name="date_to" type="date" defaultValue={filters.date_to ?? ''} />
                            </div>
                            <div className="flex items-center gap-2">
                                <Button type="submit">
                                    <Filter aria-hidden="true" />
                                    Filter
                                </Button>
                                <Button variant="outline" asChild>
                                    <Link href="/admin/bank-mutation">
                                        <RotateCcw aria-hidden="true" />
                                        Reset
                                    </Link>
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>

                <DataTable
                    title="Daftar Mutasi Bank"
                    columns={columns}
                    tableData={logs}
                    isLoading={loading}
                    emptyText="Belum ada mutasi bank."
                    showSearch={false}
                    showFilterToggle={false}
                    showRowsPerPage={false}
                    storageKey="table_bank_mutations_index"
                />
            </div>
        </AdminLayout>
    );
}
