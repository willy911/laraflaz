import { useEffect, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, ChartLine, ChevronRight, CircleCheck, CircleX, Clock, Filter, RotateCcw, Wallet } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { formatDateTime, formatInteger, formatRupiah } from '../../../lib/utils.js';

const TONE_CLASSES = {
    blue: {
        icon: 'bg-sky-500/10 text-sky-600 dark:text-sky-400',
        value: 'text-sky-600 dark:text-sky-400',
    },
    amber: {
        icon: 'bg-amber-500/10 text-amber-600 dark:text-amber-400',
        value: 'text-amber-600 dark:text-amber-400',
    },
    emerald: {
        icon: 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-400',
        value: 'text-emerald-600 dark:text-emerald-400',
    },
    red: {
        icon: 'bg-red-500/10 text-red-600 dark:text-red-400',
        value: 'text-red-600 dark:text-red-400',
    },
};

const STATUS_BADGE_VARIANTS = {
    pending: 'amber',
    success: 'green',
    canceled: 'red',
    expired: 'red',
    failed: 'red',
};

function StatusBadge({ status }) {
    const key = String(status ?? '').trim().toLowerCase();

    return <Badge variant={STATUS_BADGE_VARIANTS[key] ?? 'outline'}>{status || '-'}</Badge>;
}

function SummaryCard({ title, amount = 0, total = 0, icon: Icon, tone }) {
    const toneClass = TONE_CLASSES[tone] ?? TONE_CLASSES.blue;

    return (
        <Card>
            <CardContent className="flex items-start justify-between gap-4">
                <div className="min-w-0 space-y-1">
                    <p className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">{title}</p>
                    <p className={`truncate text-2xl font-bold tracking-tight ${toneClass.value}`}>
                        {formatRupiah(amount)}
                    </p>
                    <p className="text-xs text-muted-foreground">
                        <span className="font-medium text-foreground">{formatInteger(total)}</span> deposit
                    </p>
                </div>
                <span className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-lg ${toneClass.icon}`}>
                    <Icon className="h-5 w-5" aria-hidden="true" />
                </span>
            </CardContent>
        </Card>
    );
}

const COLUMNS = [
    {
        id: 'created_at',
        accessorKey: 'created_at',
        headerName: 'Tanggal',
        header: ({ column }) => <DataTableColumnHeader column={column} title="Tanggal" />,
        cell: ({ row }) => (
            <span className="whitespace-nowrap text-muted-foreground">{formatDateTime(row.original.created_at)}</span>
        ),
    },
    {
        id: 'username',
        accessorFn: (row) => row.user?.username ?? '',
        headerName: 'Pengguna',
        header: ({ column }) => <DataTableColumnHeader column={column} title="Pengguna" />,
        cell: ({ row }) => (
            <span className="whitespace-nowrap text-muted-foreground">{row.original.user?.username ?? '-'}</span>
        ),
    },
    {
        id: 'payment_method_name',
        accessorKey: 'payment_method_name',
        headerName: 'Metode Pembayaran',
        header: ({ column }) => <DataTableColumnHeader column={column} title="Metode Pembayaran" />,
        cell: ({ row }) => (
            <span className="whitespace-nowrap text-muted-foreground">
                {row.original.payment_method_name ?? '-'}
            </span>
        ),
    },
    {
        id: 'amount',
        accessorKey: 'amount',
        headerName: 'Jumlah',
        header: ({ column }) => <DataTableColumnHeader column={column} title="Jumlah" className="justify-end" />,
        cell: ({ row }) => (
            <span className="whitespace-nowrap text-right font-medium text-foreground">
                {formatRupiah(row.original.amount)}
            </span>
        ),
    },
    {
        id: 'status',
        accessorKey: 'status',
        headerName: 'Status',
        header: ({ column }) => <DataTableColumnHeader column={column} title="Status" />,
        cell: ({ row }) => (
            <span className="whitespace-nowrap">
                <StatusBadge status={row.original.status} />
            </span>
        ),
    },
];

export default function DepositsReport({ report = {}, rows = [], from = '', to = '' }) {
    const reportData = report ?? {};
    const tableRows = Array.isArray(rows) ? rows : [];

    const [fromValue, setFromValue] = useState(from ?? '');
    const [toValue, setToValue] = useState(to ?? '');
    const [loading, setLoading] = useState(false);

    useEffect(() => {
        setFromValue(from ?? '');
        setToValue(to ?? '');
    }, [from, to]);

    const handleSubmit = (event) => {
        event.preventDefault();
        router.get(
            '/admin/deposits/report',
            { from: fromValue, to: toValue },
            {
                preserveState: true,
                preserveScroll: true,
                onStart: () => setLoading(true),
                onFinish: () => setLoading(false),
            },
        );
    };

    const summaryCards = [
        {
            key: 'total',
            label: 'Total',
            data: reportData.total ?? {},
            icon: Wallet,
            tone: 'blue',
        },
        {
            key: 'pending',
            label: 'Menunggu',
            data: reportData.pending ?? {},
            icon: Clock,
            tone: 'amber',
        },
        {
            key: 'success',
            label: 'Berhasil',
            data: reportData.success ?? {},
            icon: CircleCheck,
            tone: 'emerald',
        },
        {
            key: 'failed',
            label: 'Gagal',
            data: reportData.failed ?? {},
            icon: CircleX,
            tone: 'red',
        },
    ];

    return (
        <AdminLayout title="Laporan Deposit">
            <Head title="Laporan Deposit" />

            <div className="space-y-6">
                <div className="space-y-2">
                    <nav aria-label="Breadcrumb" className="flex items-center gap-1 text-xs text-muted-foreground">
                        <Link href="/admin" className="transition-colors hover:text-foreground">
                            Dashboard
                        </Link>
                        <ChevronRight className="h-3.5 w-3.5" aria-hidden="true" />
                        <span>Deposit</span>
                        <ChevronRight className="h-3.5 w-3.5" aria-hidden="true" />
                        <span className="font-medium text-foreground">Laporan Deposit</span>
                    </nav>

                    <div>
                        <h1 className="flex items-center gap-2 text-2xl font-bold tracking-tight text-foreground">
                            <ChartLine className="h-6 w-6 text-primary" aria-hidden="true" />
                            Laporan Deposit
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Laporan deposit periode{' '}
                            <span className="font-medium text-foreground">{from || '-'}</span> sampai{' '}
                            <span className="font-medium text-foreground">{to || '-'}</span>.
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
                                <Label htmlFor="deposits-report-from">Tanggal Awal</Label>
                                <Input
                                    id="deposits-report-from"
                                    name="from"
                                    type="date"
                                    value={fromValue}
                                    onChange={(event) => setFromValue(event.target.value)}
                                />
                            </div>
                            <div className="grid w-48 gap-2">
                                <Label htmlFor="deposits-report-to">Tanggal Akhir</Label>
                                <Input
                                    id="deposits-report-to"
                                    name="to"
                                    type="date"
                                    value={toValue}
                                    onChange={(event) => setToValue(event.target.value)}
                                />
                            </div>
                            <Button type="submit" size="sm" disabled={loading}>
                                <Filter className="h-4 w-4" aria-hidden="true" />
                                {loading ? 'Memuat...' : 'Terapkan'}
                            </Button>
                            <Button type="button" variant="outline" size="sm" asChild>
                                <Link href="/admin/deposits/report">
                                    <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                    Reset
                                </Link>
                            </Button>
                            <Button type="button" variant="secondary" size="sm" asChild>
                                <Link href="/admin/deposit">
                                    <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                                    Kembali
                                </Link>
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    {summaryCards.map((card) => (
                        <SummaryCard
                            key={card.key}
                            title={card.label}
                            amount={card.data.amount ?? 0}
                            total={card.data.total ?? 0}
                            icon={card.icon}
                            tone={card.tone}
                        />
                    ))}
                </div>

                <DataTable
                    title="Laporan per Transaksi"
                    columns={COLUMNS}
                    data={tableRows}
                    showFilterCard={false}
                    emptyText="Tidak ada data pada periode ini."
                    storageKey="table_admin_deposits_report"
                />
            </div>
        </AdminLayout>
    );
}
