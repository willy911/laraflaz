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

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

function StatusBadge({ status }) {
    return <Badge variant="secondary">{displayValue(status)}</Badge>;
}

export default function SmsLogIndex({ logs, filters = {}, statuses = [] }) {
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    const columns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => <span className="font-medium">{row.original.id}</span>,
        },
        {
            id: 'code',
            accessorKey: 'code',
            headerName: 'Kode',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Kode" />,
            cell: ({ row }) => (
                <span className="font-mono text-xs text-muted-foreground">{displayValue(row.original.code)}</span>
            ),
        },
        {
            id: 'operator',
            accessorKey: 'operator',
            headerName: 'Operator',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Operator" />,
            cell: ({ row }) => displayValue(row.original.operator),
        },
        {
            id: 'phone_number_masked',
            accessorKey: 'phone_number_masked',
            headerName: 'Nomor Telepon (tersamar)',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Nomor Telepon (tersamar)" />,
            cell: ({ row }) => (
                <span className="font-mono text-muted-foreground">
                    {displayValue(row.original.phone_number_masked)}
                </span>
            ),
        },
        {
            id: 'msg',
            accessorKey: 'msg',
            headerName: 'Pesan (tersamar)',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Pesan (tersamar)" />,
            cell: ({ row }) => (
                <span className="block max-w-[360px] whitespace-normal text-muted-foreground">
                    {displayValue(row.original.msg)}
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
    ];

    return (
        <AdminLayout>
            <Head title="Log SMS" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Log SMS</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {logs?.total
                            ? `${logs.total} log ditemukan.`
                            : 'Riwayat SMS (read-only). Nomor, kode, dan isi pesan ditampilkan tersamar.'}
                    </p>
                </div>


                <Card>
                    <CardHeader>
                        <CardTitle>Filter Log SMS</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid min-w-56 flex-1 gap-2">
                                <Label htmlFor="sms-search">Cari (operator / nomor / pesan)</Label>
                                <Input
                                    id="sms-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Kata kunci"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="sms-operator">Operator</Label>
                                <Input
                                    id="sms-operator"
                                    name="operator"
                                    type="text"
                                    defaultValue={filters.operator ?? ''}
                                    placeholder="Operator"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="sms-status">Status</Label>
                                <select
                                    id="sms-status"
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
                            <div className="flex items-center gap-2">
                                <Button type="submit">
                                    <Filter aria-hidden="true" />
                                    Filter
                                </Button>
                                <Button variant="outline" asChild>
                                    <Link href="/admin/sms-log">
                                        <RotateCcw aria-hidden="true" />
                                        Reset
                                    </Link>
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>

                <DataTable
                    title="Daftar Log SMS"
                    columns={columns}
                    tableData={logs}
                    isLoading={loading}
                    emptyText="Belum ada log SMS."
                    showSearch={false}
                    showFilterToggle={false}
                    showRowsPerPage={false}
                    storageKey="table_sms_logs_index"
                />
            </div>
        </AdminLayout>
    );
}
