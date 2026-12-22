import { useEffect, useMemo, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { Download, Filter, Loader2, Percent, Receipt, RotateCcw, TrendingUp, Wallet } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { cn, formatInteger, formatRupiah } from '../../../lib/utils.js';

const EMPTY_SUMMARY = {
    revenue: 0,
    modal: 0,
    profit: 0,
    margin: 0,
    transactions: 0,
};

function toNumber(value) {
    if (value === null || value === undefined || value === '') {
        return null;
    }

    const amount = Number(value);

    return Number.isNaN(amount) ? null : amount;
}

function formatMarginPercent(value) {
    const amount = toNumber(value);

    if (amount === null) {
        return '-';
    }

    return `${amount.toFixed(2)}%`;
}

function SummaryCard({ label, value, icon: Icon, valueClassName, iconClassName }) {
    return (
        <Card>
            <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                <CardTitle className="text-sm font-medium text-muted-foreground">{label}</CardTitle>
                <span
                    className={cn(
                        'inline-flex items-center justify-center rounded-lg p-2',
                        iconClassName ?? 'bg-primary/10 text-primary',
                    )}
                >
                    <Icon className="h-4 w-4" aria-hidden="true" />
                </span>
            </CardHeader>
            <CardContent>
                <div className={cn('text-2xl font-bold text-foreground', valueClassName)}>{value}</div>
            </CardContent>
        </Card>
    );
}

export default function ProfitLoss({ report = {}, start = '', end = '' }) {
    const summary = { ...EMPTY_SUMMARY, ...(report?.summary ?? {}) };
    const perDay = Array.isArray(report?.per_day) ? report.per_day : [];

    const [startValue, setStartValue] = useState(start ?? '');
    const [endValue, setEndValue] = useState(end ?? '');
    const [isProcessing, setIsProcessing] = useState(false);

    useEffect(() => {
        setStartValue(start ?? '');
        setEndValue(end ?? '');
    }, [start, end]);

    const exportUrl = useMemo(() => {
        const params = new URLSearchParams();

        if (startValue) {
            params.set('start', startValue);
        }

        if (endValue) {
            params.set('end', endValue);
        }

        const query = params.toString();

        return `/admin/profit-loss/export${query ? `?${query}` : ''}`;
    }, [startValue, endValue]);

    const handleSubmit = (event) => {
        event.preventDefault();
        router.get(
            '/admin/profit-loss',
            { start: startValue, end: endValue },
            {
                preserveState: true,
                preserveScroll: true,
                onStart: () => setIsProcessing(true),
                onFinish: () => setIsProcessing(false),
            },
        );
    };

    const handleReset = () => {
        setStartValue('');
        setEndValue('');
        router.get(
            '/admin/profit-loss',
            {},
            {
                preserveState: true,
                preserveScroll: true,
                onStart: () => setIsProcessing(true),
                onFinish: () => setIsProcessing(false),
            },
        );
    };

    const columns = useMemo(
        () => [
            {
                id: 'date',
                accessorKey: 'date',
                headerName: 'Tanggal',
                header: ({ column }) => <DataTableColumnHeader column={column} title="Tanggal" />,
                cell: ({ row }) => <span className="font-medium">{row.original.date}</span>,
            },
            {
                id: 'orders',
                accessorKey: 'orders',
                headerName: 'Jumlah Pesanan',
                header: ({ column }) => <DataTableColumnHeader column={column} title="Jumlah Pesanan" />,
                cell: ({ row }) => <span className="tabular-nums">{formatInteger(row.original.orders)}</span>,
            },
            {
                id: 'revenue',
                accessorKey: 'revenue',
                headerName: 'Penjualan',
                header: ({ column }) => <DataTableColumnHeader column={column} title="Penjualan" />,
                cell: ({ row }) => <span className="tabular-nums">{formatRupiah(row.original.revenue)}</span>,
            },
            {
                id: 'modal',
                accessorKey: 'modal',
                headerName: 'Modal',
                header: ({ column }) => <DataTableColumnHeader column={column} title="Modal" />,
                cell: ({ row }) => <span className="tabular-nums">{formatRupiah(row.original.modal)}</span>,
            },
            {
                id: 'profit',
                accessorKey: 'profit',
                headerName: 'Laba',
                header: ({ column }) => <DataTableColumnHeader column={column} title="Laba" />,
                cell: ({ row }) => {
                    const profit = toNumber(row.original.profit) ?? 0;

                    return (
                        <span
                            className={cn(
                                'font-semibold tabular-nums',
                                profit > 0
                                    ? 'text-emerald-600 dark:text-emerald-400'
                                    : profit < 0
                                      ? 'text-red-600 dark:text-red-400'
                                      : '',
                            )}
                        >
                            {formatRupiah(row.original.profit)}
                        </span>
                    );
                },
            },
            {
                id: 'margin',
                accessorKey: 'margin',
                headerName: 'Margin (%)',
                header: ({ column }) => <DataTableColumnHeader column={column} title="Margin (%)" />,
                cell: ({ row }) => <span className="tabular-nums">{formatMarginPercent(row.original.margin)}</span>,
            },
        ],
        [],
    );

    const profitValue = toNumber(summary.profit) ?? 0;

    return (
        <AdminLayout title="Laporan Laba Rugi">
            <Head title="Laporan Laba Rugi" />

            <div className="space-y-6">
                <div className="space-y-2">
                    <nav aria-label="Breadcrumb" className="flex items-center gap-1 text-xs text-muted-foreground">
                        <Link href="/admin" className="transition-colors hover:text-foreground">
                            Dashboard
                        </Link>
                        <span aria-hidden="true">/</span>
                        <span className="font-medium text-foreground">Laporan Laba Rugi</span>
                    </nav>

                    <div>
                        <h1 className="flex items-center gap-2 text-2xl font-bold tracking-tight text-foreground">
                            <TrendingUp className="h-6 w-6 text-primary" aria-hidden="true" />
                            Laporan Laba Rugi
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Periode{' '}
                            <span className="font-medium text-foreground">{start || '-'}</span> sampai{' '}
                            <span className="font-medium text-foreground">{end || '-'}</span>.
                        </p>
                    </div>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Tanggal</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={handleSubmit} className="flex flex-wrap items-end gap-3">
                            <div className="grid w-48 gap-2">
                                <Label htmlFor="profit-loss-start">Tanggal Awal</Label>
                                <Input
                                    id="profit-loss-start"
                                    name="start"
                                    type="date"
                                    value={startValue}
                                    onChange={(event) => setStartValue(event.target.value)}
                                />
                            </div>
                            <div className="grid w-48 gap-2">
                                <Label htmlFor="profit-loss-end">Tanggal Akhir</Label>
                                <Input
                                    id="profit-loss-end"
                                    name="end"
                                    type="date"
                                    value={endValue}
                                    onChange={(event) => setEndValue(event.target.value)}
                                />
                            </div>
                            <Button type="submit" size="sm" disabled={isProcessing}>
                                {isProcessing ? (
                                    <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                                ) : (
                                    <Filter className="h-4 w-4" aria-hidden="true" />
                                )}
                                Terapkan
                            </Button>
                            <Button type="button" variant="outline" size="sm" disabled={isProcessing} onClick={handleReset}>
                                <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                Reset
                            </Button>
                            <Button type="button" variant="secondary" size="sm" asChild className="md:ml-auto">
                                <a href={exportUrl}>
                                    <Download className="h-4 w-4" aria-hidden="true" />
                                    Export CSV
                                </a>
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                    <SummaryCard
                        label="Penjualan"
                        value={formatRupiah(summary.revenue)}
                        icon={Receipt}
                        iconClassName="bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-400"
                    />
                    <SummaryCard
                        label="Modal"
                        value={formatRupiah(summary.modal)}
                        icon={Wallet}
                        iconClassName="bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-400"
                    />
                    <SummaryCard
                        label="Laba Bersih"
                        value={formatRupiah(summary.profit)}
                        icon={TrendingUp}
                        valueClassName={
                            profitValue > 0
                                ? 'text-emerald-600 dark:text-emerald-400'
                                : profitValue < 0
                                  ? 'text-red-600 dark:text-red-400'
                                  : ''
                        }
                        iconClassName={
                            profitValue < 0
                                ? 'bg-red-100 text-red-700 dark:bg-red-500/15 dark:text-red-400'
                                : 'bg-primary/10 text-primary'
                        }
                    />
                    <SummaryCard
                        label="Margin"
                        value={formatMarginPercent(summary.margin)}
                        icon={Percent}
                        iconClassName="bg-sky-100 text-sky-700 dark:bg-sky-500/15 dark:text-sky-400"
                    />
                    <SummaryCard
                        label="Jumlah Transaksi"
                        value={formatInteger(summary.transactions)}
                        icon={Receipt}
                        iconClassName="bg-violet-100 text-violet-700 dark:bg-violet-500/15 dark:text-violet-400"
                    />
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Rincian per Hari</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <DataTable
                            columns={columns}
                            data={perDay}
                            getRowId={(row) => row.date}
                            card={false}
                            storageKey="table_admin_profit_loss_per_day"
                            showFilterCard={false}
                            showSearch={false}
                            showFilterToggle={false}
                            showColumnVisibility={false}
                            showToolbar={false}
                            emptyText="Tidak ada data pada periode ini."
                        />
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
