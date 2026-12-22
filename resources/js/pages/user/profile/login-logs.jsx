import { Head, router } from '@inertiajs/react';
import { Filter, LogIn, RotateCcw } from 'lucide-react';
import { useState } from 'react';

import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../../../components/ui/select.jsx';
import UserLayout from '../../../Layouts/UserLayout.jsx';

/**
 * Log Login — riwayat login akun di halaman terpisah dari Pengaturan Akun.
 *
 * Kontrak props dari backend:
 * - logs: paginator Laravel { data, links, total, from, to } (juga aman
 *   bila berupa array biasa).
 * - filters: { rows, start_date, end_date, search }.
 * - rowsOptions: [10, 25, 50, 100].
 *
 * Filter dikirim via router.get('/user/log-login', ...) dengan query bersih
 * (parameter kosong tidak dikirim), preserveScroll + preserveState + replace.
 */
const MONTHS_ID = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

const DEFAULT_ROWS_OPTIONS = [10, 25, 50, 100];

/** Meniru Lib::format_datetime CI: "dd Bulan yyyy, HH:mm". */
function formatDate(value) {
    if (!value) {
        return '-';
    }

    const match = String(value).match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/);

    if (!match) {
        return value;
    }

    return `${match[3]} ${MONTHS_ID[Number(match[2]) - 1]} ${match[1]}${match[4] ? `, ${match[4]}:${match[5]}` : ''}`;
}

/** Buang parameter kosong/null/undefined dari query filter. */
function cleanParams(values) {
    const params = {};

    Object.entries(values).forEach(([key, value]) => {
        if (value === null || value === undefined) {
            return;
        }

        const text = String(value).trim();

        if (text !== '') {
            params[key] = text;
        }
    });

    return params;
}

export default function LoginLogs({ logs, filters, rowsOptions }) {
    const isArrayData = Array.isArray(logs);

    const rowOptions = Array.isArray(rowsOptions) && rowsOptions.length > 0 ? rowsOptions : DEFAULT_ROWS_OPTIONS;

    const [rows, setRows] = useState(String(filters?.rows ?? 10));
    const [startDate, setStartDate] = useState(filters?.start_date ?? '');
    const [endDate, setEndDate] = useState(filters?.end_date ?? '');
    const [search, setSearch] = useState(filters?.search ?? '');

    const visit = (values) => {
        router.get('/user/log-login', cleanParams(values), {
            preserveScroll: true,
            preserveState: true,
            replace: true,
        });
    };

    const handleSubmit = (event) => {
        event.preventDefault();
        visit({
            rows,
            start_date: startDate,
            end_date: endDate,
            search,
        });
    };

    const handleReset = () => {
        setRows('10');
        setStartDate('');
        setEndDate('');
        setSearch('');
        visit({});
    };

    const columns = [
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'Tanggal/Waktu',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tanggal/Waktu" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap">{formatDate(row.original.created_at)}</span>
            ),
        },
        {
            id: 'ip_address',
            accessorKey: 'ip_address',
            headerName: 'Alamat IP',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Alamat IP" />,
            cell: ({ row }) => <span className="whitespace-nowrap">{row.original.ip_address || '-'}</span>,
        },
        {
            id: 'user_agent',
            accessorKey: 'user_agent',
            headerName: 'User Agent',
            header: ({ column }) => <DataTableColumnHeader column={column} title="User Agent" />,
            cell: ({ row }) => (
                <span
                    className="block max-w-[360px] truncate"
                    title={row.original.user_agent ?? ''}
                >
                    {row.original.user_agent || '-'}
                </span>
            ),
        },
    ];

    return (
        <UserLayout>
            <Head title="Log Login" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-semibold tracking-tight">Log Login</h1>
                    <p className="text-sm text-muted-foreground">
                        Riwayat login ke akun Anda beserta alamat IP dan perangkat yang digunakan.
                    </p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-base">
                            <Filter className="size-4 text-primary" aria-hidden="true" />
                            Filter Log
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={handleSubmit} className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            <div className="grid gap-2">
                                <Label htmlFor="login-logs-rows">Jumlah Baris</Label>
                                <Select value={String(rows)} onValueChange={(value) => setRows(String(value))}>
                                    <SelectTrigger id="login-logs-rows">
                                        <SelectValue placeholder="Jumlah baris" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {rowOptions.map((option) => (
                                            <SelectItem key={option} value={String(option)}>
                                                {option}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="login-logs-start">Tanggal Mulai</Label>
                                <Input
                                    id="login-logs-start"
                                    name="start_date"
                                    type="date"
                                    value={startDate}
                                    onChange={(event) => setStartDate(event.target.value)}
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="login-logs-end">Tanggal Akhir</Label>
                                <Input
                                    id="login-logs-end"
                                    name="end_date"
                                    type="date"
                                    value={endDate}
                                    onChange={(event) => setEndDate(event.target.value)}
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="login-logs-search">Kata Kunci</Label>
                                <Input
                                    id="login-logs-search"
                                    name="search"
                                    type="text"
                                    value={search}
                                    placeholder="Cari IP atau user agent..."
                                    autoComplete="off"
                                    onChange={(event) => setSearch(event.target.value)}
                                />
                            </div>

                            <div className="flex flex-wrap justify-end gap-2 sm:col-span-2 lg:col-span-4">
                                <Button type="button" variant="outline" onClick={handleReset}>
                                    <RotateCcw className="size-4" aria-hidden="true" />
                                    Reset
                                </Button>
                                <Button type="submit">
                                    <Filter className="size-4" aria-hidden="true" />
                                    Filter
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-base">
                            <LogIn className="size-4 text-primary" aria-hidden="true" />
                            Riwayat Login
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <DataTable
                            columns={columns}
                            {...(isArrayData ? { data: logs } : { tableData: logs })}
                            card={false}
                            emptyText="Belum ada riwayat login."
                            showSearch={false}
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            storageKey="table_user_login_logs"
                        />
                    </CardContent>
                </Card>
            </div>
        </UserLayout>
    );
}
