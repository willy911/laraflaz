import { Head, Link } from '@inertiajs/react';
import { Filter, RotateCcw } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import { formatDateTime } from '../../../lib/utils.js';

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

export default function LoginUserLogIndex({ logs, filters = {} }) {
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ action: '/admin/login-user-log' });

    const columns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => <span className="font-medium">{row.original.id}</span>,
            width: '70px',
        },
        {
            id: 'pengguna',
            accessorFn: (log) => log.username ?? (log.user_id ? `#${log.user_id}` : '-'),
            headerName: 'Pengguna',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Pengguna" />,
            cell: ({ row }) => row.original.username ?? (row.original.user_id ? `#${row.original.user_id}` : '-'),
        },
        {
            id: 'ip_address',
            accessorKey: 'ip_address',
            headerName: 'Alamat IP',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Alamat IP" />,
            cell: ({ row }) => (
                <span className="font-mono text-xs text-muted-foreground">
                    {displayValue(row.original.ip_address)}
                </span>
            ),
        },
        {
            id: 'user_agent',
            accessorKey: 'user_agent',
            headerName: 'User Agent',
            header: ({ column }) => <DataTableColumnHeader column={column} title="User Agent" />,
            cell: ({ row }) => (
                <span className="block max-w-[420px] whitespace-normal text-muted-foreground">
                    {displayValue(row.original.user_agent)}
                </span>
            ),
        },
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'Tanggal/Waktu',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tanggal/Waktu" />,
            cell: ({ row }) => (
                <span className="text-muted-foreground">{formatDateTime(row.original.created_at)}</span>
            ),
        },
    ];

    return (
        <AdminLayout>
            <Head title="Log Login Pengguna" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Log Login Pengguna</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {logs?.total ? `${logs.total} log ditemukan.` : 'Riwayat login pengguna (read-only).'}
                    </p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Log Login Pengguna</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid min-w-56 flex-1 gap-2">
                                <Label htmlFor="login-user-search">Cari (username / IP)</Label>
                                <Input
                                    id="login-user-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Kata kunci"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="login-user-date-from">Dari tanggal</Label>
                                <Input
                                    id="login-user-date-from"
                                    name="date_from"
                                    type="date"
                                    defaultValue={filters.date_from ?? ''}
                                />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="login-user-date-to">Sampai tanggal</Label>
                                <Input
                                    id="login-user-date-to"
                                    name="date_to"
                                    type="date"
                                    defaultValue={filters.date_to ?? ''}
                                />
                            </div>
                            <div className="flex items-center gap-2">
                                <Button type="submit">
                                    <Filter aria-hidden="true" />
                                    Filter
                                </Button>
                                <Button variant="outline" asChild>
                                    <Link href="/admin/login-user-log">
                                        <RotateCcw aria-hidden="true" />
                                        Reset
                                    </Link>
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Daftar Log Login Pengguna</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <DataTable
                            columns={columns}
                            tableData={logs}
                            isLoading={loading}
                            emptyText="Belum ada log login pengguna."
                            showSearch={false}
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            card={false}
                            storageKey="table_login_user_logs_index"
                        />
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
