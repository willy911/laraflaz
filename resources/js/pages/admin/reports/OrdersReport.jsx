import { useEffect, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import {
    ArrowLeft,
    CheckCircle2,
    ChevronRight,
    CircleDollarSign,
    Clock,
    Filter,
    Loader2,
    RefreshCw,
    RotateCcw,
    ShoppingBag,
    XCircle,
} from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { cn, formatDateTime, formatInteger, formatRupiah } from '../../../lib/utils.js';

const EMPTY_BUCKET = { total: 0, price: 0 };

function toNumber(value) {
    const num = Number(value);

    return Number.isFinite(num) ? num : 0;
}

function statusVariant(status) {
    const key = String(status ?? '')
        .trim()
        .toLowerCase();

    if (key === 'pending') {
        return 'amber';
    }

    if (key === 'processing' || key === 'in progress' || key === 'in_progress') {
        return 'blue';
    }

    if (key === 'success' || key === 'completed') {
        return 'green';
    }

    if (key === 'error' || key === 'canceled') {
        return 'red';
    }

    if (key === 'partial') {
        return 'secondary';
    }

    return 'outline';
}

function serviceLabel(row) {
    const name = row?.service_name ?? '';
    const parts = [row?.service_id, name]
        .filter((value) => value !== null && value !== undefined && String(value).trim() !== '')
        .map((value) => String(value).trim());

    return parts.length > 0 ? parts.join(' ') : '-';
}

function SummaryCard({ title, detail, caption, icon: Icon, tone }) {
    const toneClass = {
        orange: 'bg-orange-500/10 text-orange-600 dark:text-orange-400',
        amber: 'bg-amber-500/10 text-amber-600 dark:text-amber-400',
        blue: 'bg-blue-500/10 text-blue-600 dark:text-blue-400',
        green: 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-400',
        red: 'bg-red-500/10 text-red-600 dark:text-red-400',
    }[tone];

    const valueClass = {
        orange: 'text-orange-600 dark:text-orange-400',
        amber: 'text-amber-600 dark:text-amber-400',
        blue: 'text-blue-600 dark:text-blue-400',
        green: 'text-emerald-600 dark:text-emerald-400',
        red: 'text-red-600 dark:text-red-400',
    }[tone];

    return (
        <Card>
            <CardContent className="flex items-start justify-between gap-4">
                <div className="min-w-0 space-y-1">
                    <p className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">{title}</p>
                    <p className={cn('truncate text-2xl font-bold tracking-tight', valueClass)}>{detail}</p>
                    {caption ? <p className="text-xs text-muted-foreground">{caption}</p> : null}
                </div>
                <span className={cn('flex h-10 w-10 shrink-0 items-center justify-center rounded-lg', toneClass)}>
                    <Icon className="h-5 w-5" aria-hidden="true" />
                </span>
            </CardContent>
        </Card>
    );
}

export default function OrdersReport({ report = {}, rows = [], from = '', to = '' }) {
    const total = report?.total ?? EMPTY_BUCKET;
    const pending = report?.pending ?? EMPTY_BUCKET;
    const processing = report?.processing ?? EMPTY_BUCKET;
    const completed = report?.completed ?? { ...EMPTY_BUCKET, profit: 0 };
    const failed = report?.failed ?? EMPTY_BUCKET;
    const profit = toNumber(completed.profit);

    const dataRows = Array.isArray(rows) ? rows : [];

    const [fromValue, setFromValue] = useState(from ?? '');
    const [toValue, setToValue] = useState(to ?? '');
    const [isLoading, setIsLoading] = useState(false);

    useEffect(() => {
        setFromValue(from ?? '');
        setToValue(to ?? '');
    }, [from, to]);

    const handleApply = (event) => {
        event.preventDefault();
        router.get(
            '/admin/orders/report',
            { from: fromValue, to: toValue },
            {
                preserveState: true,
                preserveScroll: true,
                onStart: () => setIsLoading(true),
                onFinish: () => setIsLoading(false),
            },
        );
    };

    const summaryCards = [
        {
            key: 'total',
            title: 'Total',
            detail: `${formatRupiah(total.price)}`,
            caption: `${formatInteger(total.total)} pesanan`,
            icon: ShoppingBag,
            tone: 'orange',
        },
        {
            key: 'pending',
            title: 'Menunggu',
            detail: `${formatRupiah(pending.price)}`,
            caption: `${formatInteger(pending.total)} pesanan`,
            icon: Clock,
            tone: 'amber',
        },
        {
            key: 'processing',
            title: 'Sedang Diproses',
            detail: `${formatRupiah(processing.price)}`,
            caption: `${formatInteger(processing.total)} pesanan`,
            icon: RefreshCw,
            tone: 'blue',
        },
        {
            key: 'completed',
            title: 'Selesai',
            detail: `${formatRupiah(completed.price)}`,
            caption: `${formatInteger(completed.total)} pesanan`,
            icon: CheckCircle2,
            tone: 'green',
        },
        {
            key: 'failed',
            title: 'Gagal',
            detail: `${formatRupiah(failed.price)}`,
            caption: `${formatInteger(failed.total)} pesanan`,
            icon: XCircle,
            tone: 'red',
        },
        {
            key: 'profit',
            title: 'Keuntungan Bersih',
            detail: formatRupiah(profit),
            caption: 'dari pesanan selesai',
            icon: CircleDollarSign,
            tone: profit < 0 ? 'red' : 'green',
        },
    ];

    const columns = [
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'Tanggal',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tanggal" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">
                    {formatDateTime(row.original.created_at)}
                </span>
            ),
        },
        {
            id: 'username',
            accessorFn: (row) => row?.user?.username ?? '-',
            headerName: 'Pengguna',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Pengguna" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">{row.original?.user?.username ?? '-'}</span>
            ),
        },
        {
            id: 'service',
            accessorFn: (row) => serviceLabel(row),
            headerName: 'Layanan',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Layanan" />,
            cell: ({ row }) => {
                const serviceId = row.original?.service_id;
                const name = row.original?.service_name ?? '';

                return (
                    <div className="flex min-w-[180px] items-center gap-2">
                        {serviceId !== null && serviceId !== undefined && Number(serviceId) > 0 && (
                            <Badge variant="secondary" className="text-primary shrink-0">
                                {serviceId}
                            </Badge>
                        )}
                        <span
                            className="block max-w-[280px] overflow-hidden text-ellipsis whitespace-nowrap text-muted-foreground"
                            title={name || '-'}
                        >
                            {name || '-'}
                        </span>
                    </div>
                );
            },
            width: '260px',
        },
        {
            id: 'target',
            accessorKey: 'target',
            headerName: 'Target',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Target" />,
            cell: ({ row }) => {
                const target = row.original?.target ? String(row.original.target) : '-';

                return (
                    <div
                        className="max-w-[220px] truncate text-muted-foreground"
                        title={target}
                    >
                        {target}
                    </div>
                );
            },
            width: '220px',
        },
        {
            id: 'quantity',
            accessorKey: 'quantity',
            headerName: 'Jumlah',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Jumlah" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-right text-muted-foreground">
                    {formatInteger(row.original.quantity)}
                </span>
            ),
        },
        {
            id: 'price',
            accessorKey: 'price',
            headerName: 'Harga',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Harga" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-right text-muted-foreground">
                    {formatRupiah(row.original.price)}
                </span>
            ),
        },
        {
            id: 'profit',
            accessorKey: 'profit',
            headerName: 'Keuntungan',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Keuntungan" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-right text-muted-foreground">
                    {formatRupiah(row.original.profit)}
                </span>
            ),
        },
        {
            id: 'status',
            accessorKey: 'status',
            headerName: 'Status',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Status" />,
            cell: ({ row }) => (
                <Badge variant={statusVariant(row.original.status)}>{row.original.status ?? '-'}</Badge>
            ),
            width: '140px',
        },
    ];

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
                        <Link href="/admin/order" className="transition-colors hover:text-foreground">
                            Pesanan
                        </Link>
                        <ChevronRight className="h-3.5 w-3.5" aria-hidden="true" />
                        <span className="font-medium text-foreground">Laporan Pesanan</span>
                    </nav>

                    <div>
                        <h1 className="flex items-center gap-2 text-2xl font-bold tracking-tight text-foreground">
                            <ShoppingBag className="h-6 w-6 text-primary" aria-hidden="true" />
                            Laporan Pesanan
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Laporan pesanan periode{' '}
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
                        <form onSubmit={handleApply} className="flex flex-wrap items-end gap-3">
                            <div className="grid w-48 gap-2">
                                <Label htmlFor="orders-report-from">Tanggal Awal</Label>
                                <Input
                                    id="orders-report-from"
                                    name="from"
                                    type="date"
                                    value={fromValue}
                                    onChange={(event) => setFromValue(event.target.value)}
                                />
                            </div>
                            <div className="grid w-48 gap-2">
                                <Label htmlFor="orders-report-to">Tanggal Akhir</Label>
                                <Input
                                    id="orders-report-to"
                                    name="to"
                                    type="date"
                                    value={toValue}
                                    onChange={(event) => setToValue(event.target.value)}
                                />
                            </div>
                            <Button type="submit" size="sm" disabled={isLoading}>
                                {isLoading ? (
                                    <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                                ) : (
                                    <Filter className="h-4 w-4" aria-hidden="true" />
                                )}
                                Terapkan
                            </Button>
                            <Button type="button" variant="outline" size="sm" asChild>
                                <Link href="/admin/orders/report">
                                    <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                    Reset
                                </Link>
                            </Button>
                            <Button type="button" variant="secondary" size="sm" asChild className="sm:ml-auto">
                                <Link href="/admin/order">
                                    <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                                    Kembali
                                </Link>
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    {summaryCards.map((card) => (
                        <SummaryCard
                            key={card.key}
                            title={card.title}
                            detail={card.detail}
                            caption={card.caption}
                            icon={card.icon}
                            tone={card.tone}
                        />
                    ))}
                </div>

                <DataTable
                    title="Laporan per Transaksi"
                    columns={columns}
                    data={dataRows}
                    showFilterCard={false}
                    emptyText="Tidak ada data pada periode ini."
                    storageKey="table_admin_orders_report"
                />
            </div>
        </AdminLayout>
    );
}
