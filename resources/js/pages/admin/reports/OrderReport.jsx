import { useEffect, useMemo, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { ChartLine, ChevronRight, Filter, RotateCcw, ShoppingCart, Wallet } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import ReportLineChart from '../../../components/report-line-chart.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { formatInteger, formatRupiah } from '../../../lib/utils.js';

const ORDER_SERIES = [
    { key: 'all', label: 'Semua', color: '#02c0ce' },
    { key: 'pending', label: 'Pending', color: '#f9bc0b' },
    { key: 'progress', label: 'Progress', color: '#9403fc' },
    { key: 'processing', label: 'Processing', color: '#4eb7eb' },
    { key: 'success', label: 'Success', color: '#0acf97' },
    { key: 'error', label: 'Error', color: '#f1556c' },
    { key: 'partial', label: 'Partial', color: '#98a6ad' },
];

function toNumber(value) {
    const num = Number(value);

    return Number.isFinite(num) ? num : 0;
}

function toInteger(value) {
    return Math.trunc(toNumber(value));
}

function SummaryCard({ title, rupiah, total, caption, icon: Icon, tone }) {
    const toneClass = {
        red: 'bg-red-500/10 text-red-600 dark:text-red-400',
        green: 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-400',
    }[tone];

    const valueClass = {
        red: 'text-red-600 dark:text-red-400',
        green: 'text-emerald-600 dark:text-emerald-400',
    }[tone];

    return (
        <Card>
            <CardContent className="flex items-start justify-between gap-4">
                <div className="min-w-0 space-y-1">
                    <p className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">{title}</p>
                    <p className={`truncate text-2xl font-bold tracking-tight ${valueClass}`}>{formatRupiah(rupiah)}</p>
                    <p className="text-xs text-muted-foreground">
                        <span className="font-medium text-foreground">{formatInteger(total)}</span> transaksi
                        {caption ? ` · ${caption}` : ''}
                    </p>
                </div>
                <span className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-lg ${toneClass}`}>
                    <Icon className="h-5 w-5" aria-hidden="true" />
                </span>
            </CardContent>
        </Card>
    );
}

export default function OrderReport({ widget = {}, chart = [], start = '', end = '' }) {
    const rows = Array.isArray(chart) ? chart : [];
    const gross = widget?.gross ?? {};
    const net = widget?.net ?? {};

    const [startValue, setStartValue] = useState(start);
    const [endValue, setEndValue] = useState(end);

    useEffect(() => {
        setStartValue(start);
        setEndValue(end);
    }, [start, end]);

    const statusTotals = useMemo(() => {
        const totals = {};

        ORDER_SERIES.forEach((item) => {
            totals[item.key] = rows.reduce((sum, row) => sum + toNumber(row?.[item.key]), 0);
        });

        return totals;
    }, [rows]);

    const hasChartData = rows.length > 0 && ORDER_SERIES.some((item) => statusTotals[item.key] > 0);

    const handleSubmit = (event) => {
        event.preventDefault();
        router.get(
            '/admin/order/report',
            { start: startValue, end: endValue },
            { preserveState: true, preserveScroll: true },
        );
    };

    return (
        <AdminLayout title="Laporan Pesanan">
            <Head title="Laporan Pesanan" />

            <div className="space-y-6">
                <div className="space-y-2">
                    <nav aria-label="Breadcrumb" className="flex items-center gap-1 text-xs text-muted-foreground">
                        <Link href="/admin" className="transition-colors hover:text-foreground">
                            Dashboard
                        </Link>
                        <ChevronRight className="h-3.5 w-3.5" aria-hidden="true" />
                        <span>Pesanan</span>
                        <ChevronRight className="h-3.5 w-3.5" aria-hidden="true" />
                        <span className="font-medium text-foreground">Laporan Pesanan</span>
                    </nav>

                    <div>
                        <h1 className="flex items-center gap-2 text-2xl font-bold tracking-tight text-foreground">
                            <ChartLine className="h-6 w-6 text-primary" aria-hidden="true" />
                            Laporan Pesanan
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Laporan pesanan periode{' '}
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
                                <Label htmlFor="order-report-start">Tanggal Awal</Label>
                                <Input
                                    id="order-report-start"
                                    name="start"
                                    type="date"
                                    value={startValue}
                                    onChange={(event) => setStartValue(event.target.value)}
                                />
                            </div>
                            <div className="grid w-48 gap-2">
                                <Label htmlFor="order-report-end">Tanggal Akhir</Label>
                                <Input
                                    id="order-report-end"
                                    name="end"
                                    type="date"
                                    value={endValue}
                                    onChange={(event) => setEndValue(event.target.value)}
                                />
                            </div>
                            <Button type="submit" size="sm">
                                <Filter className="h-4 w-4" aria-hidden="true" />
                                Filter
                            </Button>
                            <Button type="button" variant="outline" size="sm" asChild>
                                <Link href="/admin/order/report">
                                    <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                    Reset
                                </Link>
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <div className="grid gap-4 lg:grid-cols-2">
                    <SummaryCard
                        title="Gross / Omzet"
                        rupiah={toNumber(gross.rupiah)}
                        total={toInteger(gross.total)}
                        caption="Total Penghasilan Kotor"
                        icon={Wallet}
                        tone="red"
                    />
                    <SummaryCard
                        title="Net / Profit"
                        rupiah={toNumber(net.rupiah)}
                        total={toInteger(net.total)}
                        caption="Total Penghasilan Bersih"
                        icon={ShoppingCart}
                        tone="green"
                    />
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-base">
                            <ChartLine className="h-4 w-4 text-primary" aria-hidden="true" />
                            Grafik Laporan Pesanan
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        {hasChartData ? (
                            <ReportLineChart data={rows} series={ORDER_SERIES} xKey="date" height={300} />
                        ) : (
                            <div
                                className="flex h-48 items-center justify-center rounded-lg border border-dashed border-border bg-muted/20 text-center text-sm text-muted-foreground"
                                role="status"
                            >
                                Belum ada data pesanan pada periode ini.
                            </div>
                        )}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Ringkasan Status</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <div className="grid grid-cols-1 gap-3 min-[420px]:grid-cols-2 sm:grid-cols-4 xl:grid-cols-7">
                            {ORDER_SERIES.map((item) => (
                                <div
                                    key={item.key}
                                    className="min-w-0 rounded-lg border border-border bg-muted/20 px-3 py-2"
                                >
                                    <div className="flex items-center gap-1.5 text-xs text-muted-foreground">
                                        <span
                                            className="inline-block h-2 w-2 shrink-0 rounded-full"
                                            style={{ backgroundColor: item.color }}
                                            aria-hidden="true"
                                        />
                                        <span className="truncate">{item.label}</span>
                                    </div>
                                    <p className="mt-1 text-lg font-semibold break-words text-foreground">
                                        {formatInteger(statusTotals[item.key] ?? 0)}
                                    </p>
                                </div>
                            ))}
                        </div>
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
