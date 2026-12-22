import { Head, router } from '@inertiajs/react';
import { Filter, RotateCcw, Wallet } from 'lucide-react';
import { useState } from 'react';

import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../../../components/ui/select.jsx';
import UserLayout from '../../../Layouts/UserLayout.jsx';
import { formatRupiah } from '../../../lib/utils.js';

/**
 * Mutasi Saldo — riwayat pemakaian saldo di halaman terpisah dari
 * Pengaturan Akun.
 *
 * Kontrak props dari backend:
 * - logs: paginator Laravel { data, links, total, from, to } (juga aman
 *   bila berupa array biasa).
 * - filters: { rows, start_date, end_date, search, category }.
 * - rowsOptions: [10, 25, 50, 100].
 * - categories: map {'place order':'PLACE ORDER', ...}.
 *
 * Filter dikirim via router.get('/user/log-balance-usage', ...) dengan query
 * bersih (parameter kosong tidak dikirim), preserveScroll + preserveState +
 * replace.
 */
const MONTHS_ID = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

const DEFAULT_ROWS_OPTIONS = [10, 25, 50, 100];

// Radix Select tidak mengizinkan SelectItem bernilai string kosong.
const ALL_CATEGORY = '__all__';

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

function rowToneClass(type) {
    const isPlus = String(type ?? '').toLowerCase() === 'plus';

    return isPlus ? 'bg-emerald-50 dark:bg-emerald-950/30' : 'bg-red-50 dark:bg-red-950/30';
}

export default function BalanceLogs({ logs, filters, rowsOptions, categories }) {
    const isArrayData = Array.isArray(logs);

    const rowOptions = Array.isArray(rowsOptions) && rowsOptions.length > 0 ? rowsOptions : DEFAULT_ROWS_OPTIONS;
    const categoryOptions = categories && typeof categories === 'object' && !Array.isArray(categories)
        ? Object.entries(categories)
        : [];

    const [rows, setRows] = useState(String(filters?.rows ?? 10));
    const [category, setCategory] = useState(filters?.category ?? '');
    const [startDate, setStartDate] = useState(filters?.start_date ?? '');
    const [endDate, setEndDate] = useState(filters?.end_date ?? '');
    const [search, setSearch] = useState(filters?.search ?? '');

    const visit = (values) => {
        router.get('/user/log-balance-usage', cleanParams(values), {
            preserveScroll: true,
            preserveState: true,
            replace: true,
        });
    };

    const handleSubmit = (event) => {
        event.preventDefault();
        visit({
            rows,
            category,
            start_date: startDate,
            end_date: endDate,
            search,
        });
    };

    const handleReset = () => {
        setRows('10');
        setCategory('');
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
            cell: ({ row }) => {
                const log = row.original;

                return (
                    <span className={`-m-2 block p-2 whitespace-nowrap ${rowToneClass(log.type)}`}>
                        {formatDate(log.created_at)}
                    </span>
                );
            },
        },
        {
            id: 'type',
            accessorKey: 'type',
            headerName: 'Tipe',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tipe" />,
            cell: ({ row }) => {
                const log = row.original;

                return (
                    <span className={`-m-2 block p-2 font-bold ${rowToneClass(log.type)}`}>
                        {String(log.type ?? '').toUpperCase() || '-'}
                    </span>
                );
            },
        },
        {
            id: 'category',
            accessorKey: 'category',
            headerName: 'Kategori',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Kategori" />,
            cell: ({ row }) => {
                const log = row.original;

                return (
                    <span className={`-m-2 block p-2 ${rowToneClass(log.type)}`}>
                        {String(log.category ?? '').toUpperCase() || '-'}
                    </span>
                );
            },
        },
        {
            id: 'amount',
            accessorKey: 'amount',
            headerName: 'Jumlah',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Jumlah" />,
            cell: ({ row }) => {
                const log = row.original;
                const isPlus = String(log.type ?? '').toLowerCase() === 'plus';

                return (
                    <span className={`-m-2 block p-2 whitespace-nowrap ${rowToneClass(log.type)}`}>
                        {isPlus ? '+' : '-'} {formatRupiah(log.amount)}
                    </span>
                );
            },
        },
        {
            id: 'description',
            accessorKey: 'description',
            headerName: 'Deskripsi',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Deskripsi" />,
            cell: ({ row }) => {
                const log = row.original;

                return (
                    <span
                        className={`-m-2 block max-w-[320px] truncate p-2 ${rowToneClass(log.type)}`}
                        title={log.description ?? ''}
                    >
                        {log.description || '-'}
                    </span>
                );
            },
        },
    ];

    return (
        <UserLayout>
            <Head title="Mutasi Saldo" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-semibold tracking-tight">Mutasi Saldo</h1>
                    <p className="text-sm text-muted-foreground">
                        Riwayat pemakaian dan penambahan saldo akun Anda.
                    </p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-base">
                            <Filter className="size-4 text-primary" aria-hidden="true" />
                            Filter Mutasi
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={handleSubmit} className="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                            <div className="grid gap-2">
                                <Label htmlFor="balance-logs-rows">Jumlah Baris</Label>
                                <Select value={String(rows)} onValueChange={(value) => setRows(String(value))}>
                                    <SelectTrigger id="balance-logs-rows">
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
                                <Label htmlFor="balance-logs-category">Kategori</Label>
                                <Select
                                    value={category === '' ? ALL_CATEGORY : String(category)}
                                    onValueChange={(value) => setCategory(value === ALL_CATEGORY ? '' : value)}
                                >
                                    <SelectTrigger id="balance-logs-category">
                                        <SelectValue placeholder="Semua Kategori" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={ALL_CATEGORY}>Semua Kategori</SelectItem>
                                        {categoryOptions.map(([value, label]) => (
                                            <SelectItem key={value} value={value}>
                                                {label ?? value}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="balance-logs-start">Tanggal Mulai</Label>
                                <Input
                                    id="balance-logs-start"
                                    name="start_date"
                                    type="date"
                                    value={startDate}
                                    onChange={(event) => setStartDate(event.target.value)}
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="balance-logs-end">Tanggal Akhir</Label>
                                <Input
                                    id="balance-logs-end"
                                    name="end_date"
                                    type="date"
                                    value={endDate}
                                    onChange={(event) => setEndDate(event.target.value)}
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="balance-logs-search">Kata Kunci</Label>
                                <Input
                                    id="balance-logs-search"
                                    name="search"
                                    type="text"
                                    value={search}
                                    placeholder="Cari jumlah atau saldo..."
                                    autoComplete="off"
                                    onChange={(event) => setSearch(event.target.value)}
                                />
                            </div>

                            <div className="flex flex-wrap justify-end gap-2 sm:col-span-2 lg:col-span-5">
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
                            <Wallet className="size-4 text-primary" aria-hidden="true" />
                            Riwayat Mutasi Saldo
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <DataTable
                            columns={columns}
                            {...(isArrayData ? { data: logs } : { tableData: logs })}
                            card={false}
                            emptyText="Belum ada riwayat mutasi saldo."
                            showSearch={false}
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            storageKey="table_user_balance_logs"
                        />
                    </CardContent>
                </Card>
            </div>
        </UserLayout>
    );
}
