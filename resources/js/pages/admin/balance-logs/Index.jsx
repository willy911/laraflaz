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
import { formatDateTime, formatInteger, formatRupiah } from '../../../lib/utils.js';

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

function TypeBadge({ type }) {
    return <Badge variant={type === 'plus' ? 'green' : 'red'}>{displayValue(type)}</Badge>;
}

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export default function BalanceLogIndex({ logs, filters = {}, types = [] }) {
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ action: '/admin/balance-log' });

    const columns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => <span className="whitespace-nowrap font-medium">{row.original.id}</span>,
        },
        {
            id: 'username',
            accessorKey: 'username',
            headerName: 'Pengguna',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Pengguna" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">
                    {row.original.username ?? (row.original.user_id ? `#${row.original.user_id}` : '-')}
                </span>
            ),
        },
        {
            id: 'type',
            accessorKey: 'type',
            headerName: 'Tipe',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tipe" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap">
                    <TypeBadge type={row.original.type} />
                </span>
            ),
        },
        {
            id: 'category',
            accessorKey: 'category',
            headerName: 'Kategori',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Kategori" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground uppercase">
                    {displayValue(row.original.category)}
                </span>
            ),
        },
        {
            id: 'beginning_balance',
            accessorKey: 'beginning_balance',
            headerName: 'Saldo Awal',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Saldo Awal" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">
                    {formatRupiah(row.original.beginning_balance)}
                </span>
            ),
        },
        {
            id: 'last_balance',
            accessorKey: 'last_balance',
            headerName: 'Saldo Akhir',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Saldo Akhir" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">
                    {formatRupiah(row.original.last_balance)}
                </span>
            ),
        },
        {
            id: 'amount',
            accessorKey: 'amount',
            headerName: 'Jumlah',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Jumlah" />,
            cell: ({ row }) => {
                const log = row.original;

                return (
                    <span
                        className={`whitespace-nowrap font-medium ${
                            log.type === 'plus' ? 'text-emerald-600' : 'text-red-600'
                        }`}
                    >
                        {log.type === 'plus' ? '+' : '-'} {formatRupiah(log.amount)}
                    </span>
                );
            },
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
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'Tanggal/Waktu',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tanggal/Waktu" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">
                    {formatDateTime(row.original.created_at)}
                </span>
            ),
        },
    ];

    return (
        <AdminLayout>
            <Head title="Log Penggunaan Saldo" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Log Penggunaan Saldo</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {logs?.total ? `${formatInteger(logs.total)} log ditemukan.` : 'Riwayat perubahan saldo pengguna (read-only).'}
                    </p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Log Saldo</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid w-40 gap-2">
                                <Label htmlFor="balance-user-id">ID User</Label>
                                <Input
                                    id="balance-user-id"
                                    name="user_id"
                                    type="text"
                                    inputMode="numeric"
                                    defaultValue={filters.user_id ?? ''}
                                    placeholder="Contoh: 12"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-40 gap-2">
                                <Label htmlFor="balance-type">Tipe</Label>
                                <select id="balance-type" name="type" defaultValue={filters.type ?? ''} className={SELECT_CLASS}>
                                    <option value="">Semua</option>
                                    {types.map((type) => (
                                        <option key={type} value={type}>
                                            {type}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid w-48 gap-2">
                                <Label htmlFor="balance-category">Kategori</Label>
                                <Input
                                    id="balance-category"
                                    name="category"
                                    type="text"
                                    defaultValue={filters.category ?? ''}
                                    placeholder="Contoh: deposit"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-56 gap-2">
                                <Label htmlFor="balance-search">Cari (username / deskripsi)</Label>
                                <Input
                                    id="balance-search"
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
                                <Link href="/admin/balance-log">
                                    <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                    Reset
                                </Link>
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <DataTable
                    title="Log Penggunaan Saldo"
                    columns={columns}
                    tableData={logs}
                    isLoading={loading}
                    emptyText="Belum ada log saldo."
                    showSearch={false}
                    showFilterToggle={false}
                    showRowsPerPage={false}
                    storageKey="table_balance_logs_index"
                />
            </div>
        </AdminLayout>
    );
}
