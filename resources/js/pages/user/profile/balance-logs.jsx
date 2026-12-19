import { Head, Link, router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, Filter, RotateCcw, Wallet } from 'lucide-react';
import { useState } from 'react';

import { Button, buttonVariants } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../../../components/ui/select.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import UserLayout from '../../../Layouts/UserLayout.jsx';
import { cn, formatInteger, formatRupiah } from '../../../lib/utils.js';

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

export default function BalanceLogs({ logs, filters, rowsOptions, categories }) {
    const items = Array.isArray(logs) ? logs : (logs?.data ?? []);
    const links = Array.isArray(logs) ? [] : (logs?.links ?? []);
    const hasPagination = links.length > 2;
    const prevLink = links.find((link) => link.label?.includes('Previous') || link.label?.includes('Sebelumnya'));
    const nextLink = links.find((link) => link.label?.includes('Next') || link.label?.includes('Berikutnya'));
    const totalData = Array.isArray(logs) ? items.length : (logs?.total ?? items.length);
    const fromData = Array.isArray(logs) ? (items.length > 0 ? 1 : 0) : (logs?.from ?? (items.length > 0 ? 1 : 0));
    const toData = Array.isArray(logs) ? items.length : (logs?.to ?? items.length);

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
                    <CardContent className="space-y-4">
                        <div className="overflow-x-auto">
                            <Table className="min-w-[860px]">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead scope="col">Tanggal/Waktu</TableHead>
                                        <TableHead scope="col">Tipe</TableHead>
                                        <TableHead scope="col">Kategori</TableHead>
                                        <TableHead scope="col">Jumlah</TableHead>
                                        <TableHead scope="col">Deskripsi</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {items.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan={5} className="py-8 text-center text-sm text-muted-foreground">
                                                Belum ada riwayat mutasi saldo.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        items.map((log) => {
                                            const isPlus = String(log.type ?? '').toLowerCase() === 'plus';

                                            return (
                                                <TableRow
                                                    key={log.id}
                                                    className={
                                                        isPlus
                                                            ? 'bg-emerald-50 dark:bg-emerald-950/30'
                                                            : 'bg-red-50 dark:bg-red-950/30'
                                                    }
                                                >
                                                    <TableCell className="whitespace-nowrap">
                                                        {formatDate(log.created_at)}
                                                    </TableCell>
                                                    <TableCell className="font-bold">
                                                        {String(log.type ?? '').toUpperCase() || '-'}
                                                    </TableCell>
                                                    <TableCell>
                                                        {String(log.category ?? '').toUpperCase() || '-'}
                                                    </TableCell>
                                                    <TableCell className="whitespace-nowrap">
                                                        {isPlus ? '+' : '-'} {formatRupiah(log.amount)}
                                                    </TableCell>
                                                    <TableCell className="max-w-[320px] truncate" title={log.description ?? ''}>
                                                        {log.description || '-'}
                                                    </TableCell>
                                                </TableRow>
                                            );
                                        })
                                    )}
                                </TableBody>
                            </Table>
                        </div>

                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                {hasPagination && (
                                    <div className="flex items-center gap-2">
                                        {prevLink?.url ? (
                                            <Link
                                                href={prevLink.url}
                                                className={cn(buttonVariants({ variant: 'outline', size: 'sm' }))}
                                            >
                                                <ChevronLeft className="size-4" aria-hidden="true" />
                                                Sebelumnya
                                            </Link>
                                        ) : (
                                            <span
                                                aria-disabled="true"
                                                className={cn(
                                                    buttonVariants({ variant: 'outline', size: 'sm' }),
                                                    'pointer-events-none opacity-50',
                                                )}
                                            >
                                                <ChevronLeft className="size-4" aria-hidden="true" />
                                                Sebelumnya
                                            </span>
                                        )}
                                        {nextLink?.url ? (
                                            <Link
                                                href={nextLink.url}
                                                className={cn(buttonVariants({ variant: 'outline', size: 'sm' }))}
                                            >
                                                Berikutnya
                                                <ChevronRight className="size-4" aria-hidden="true" />
                                            </Link>
                                        ) : (
                                            <span
                                                aria-disabled="true"
                                                className={cn(
                                                    buttonVariants({ variant: 'outline', size: 'sm' }),
                                                    'pointer-events-none opacity-50',
                                                )}
                                            >
                                                Berikutnya
                                                <ChevronRight className="size-4" aria-hidden="true" />
                                            </span>
                                        )}
                                    </div>
                                )}
                            </div>
                            <span className="text-sm text-muted-foreground">
                                Menampilkan {formatInteger(fromData)} sampai {formatInteger(toData)} dari {formatInteger(totalData)} data.
                            </span>
                        </div>
                    </CardContent>
                </Card>
            </div>
        </UserLayout>
    );
}
