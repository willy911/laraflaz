import { Head, Link, router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, Filter, LogIn, RotateCcw } from 'lucide-react';
import { useState } from 'react';

import { Button, buttonVariants } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../../../components/ui/select.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import UserLayout from '../../../Layouts/UserLayout.jsx';
import { cn, formatInteger } from '../../../lib/utils.js';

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
    const items = Array.isArray(logs) ? logs : (logs?.data ?? []);
    const links = Array.isArray(logs) ? [] : (logs?.links ?? []);
    const hasPagination = links.length > 2;
    const prevLink = links.find((link) => link.label?.includes('Previous') || link.label?.includes('Sebelumnya'));
    const nextLink = links.find((link) => link.label?.includes('Next') || link.label?.includes('Berikutnya'));
    const totalData = Array.isArray(logs) ? items.length : (logs?.total ?? items.length);
    const fromData = Array.isArray(logs) ? (items.length > 0 ? 1 : 0) : (logs?.from ?? (items.length > 0 ? 1 : 0));
    const toData = Array.isArray(logs) ? items.length : (logs?.to ?? items.length);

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
                    <CardContent className="space-y-4">
                        <div className="overflow-x-auto">
                            <Table className="min-w-[720px]">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead scope="col">Tanggal/Waktu</TableHead>
                                        <TableHead scope="col">Alamat IP</TableHead>
                                        <TableHead scope="col">User Agent</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {items.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan={3} className="py-8 text-center text-sm text-muted-foreground">
                                                Belum ada riwayat login.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        items.map((log) => (
                                            <TableRow key={log.id}>
                                                <TableCell className="whitespace-nowrap">
                                                    {formatDate(log.created_at)}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    {log.ip_address || '-'}
                                                </TableCell>
                                                <TableCell className="max-w-[360px] truncate" title={log.user_agent ?? ''}>
                                                    {log.user_agent || '-'}
                                                </TableCell>
                                            </TableRow>
                                        ))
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
