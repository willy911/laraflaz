import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowLeft, BarChart3, Server, ShoppingCart } from 'lucide-react';
import { DataTable } from '../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../components/datatable/data-table-column-header.jsx';
import { Badge } from '../../components/ui/badge.jsx';
import { Button } from '../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card.jsx';
import { cn } from '../../lib/utils.js';
import GuestLayout from '../../Layouts/GuestLayout.jsx';
import UserLayout from '../../Layouts/UserLayout.jsx';
import { formatDurationRecent, formatInteger, toPlainText, yesNo } from './_shared.js';

const STATUS_BADGES = [
    { key: 'pending', label: 'Pending', variant: 'amber' },
    { key: 'in_progress', label: 'In Progress', variant: 'blue' },
    { key: 'processing', label: 'Processing', variant: 'green' },
    { key: 'success', label: 'Success', variant: 'green' },
    { key: 'partial', label: 'Partial', variant: 'secondary' },
    { key: 'error', label: 'Error', variant: 'red' },
];

/**
 * Deskripsi layanan dari daftar harga — presentasi Tailwind + shadcn
 * (pola wuzzuser detail card + DataTable label/nilai). Seluruh data yang
 * dikirim controller tetap ditampilkan (termasuk statistik cache dan
 * pesanan terakhir). Handler & URL existing tidak berubah.
 */
export default function ServiceDescription({ service }) {
    const { auth } = usePage().props;
    const isUser = Boolean(auth?.user);
    const Layout = isUser ? UserLayout : GuestLayout;
    const current = service ?? {};
    const description = toPlainText(current.description);
    const stats = current.stats ?? {};
    const totalOrders = Math.max(0, Number(stats.total_orders ?? 0));
    const recent = Array.isArray(current.recent_success) ? current.recent_success : [];

    const rows = [
        {
            key: 'id',
            label: 'ID',
            value: current.id,
        },
        {
            key: 'service',
            label: 'Service',
            value: <span className="whitespace-normal">{current.name}</span>,
        },
        {
            key: 'kategori',
            label: 'Kategori',
            value: <span className="whitespace-normal">{current.category || '-'}</span>,
        },
        {
            key: 'min-maks',
            label: 'Min / Maks',
            value: `${formatInteger(current.min)} / ${formatInteger(current.max)}`,
        },
        {
            key: 'catatan',
            label: 'Catatan',
            value: (
                <span className="whitespace-normal">
                    {description !== '' ? (
                        <span className="whitespace-pre-line">{description}</span>
                    ) : (
                        '-'
                    )}
                </span>
            ),
        },
        {
            key: 'harga',
            label: 'Harga',
            value: (
                <>
                    <Badge variant="blue">Rp {formatInteger(current.price)}</Badge>
                    <span className="ml-1 text-muted-foreground">/ 1K</span>
                </>
            ),
        },
        {
            key: 'type',
            label: 'Type',
            value: current.type || '-',
        },
        {
            key: 'refill',
            label: 'Refill',
            value: (
                <Badge variant={current.is_refill ? 'green' : 'secondary'}>
                    {yesNo(current.is_refill)}
                </Badge>
            ),
        },
        {
            key: 'cancel',
            label: 'Cancel',
            value: (
                <Badge variant={current.is_cancel ? 'green' : 'secondary'}>
                    {yesNo(current.is_cancel)}
                </Badge>
            ),
        },
        {
            key: 'statistik',
            label: 'Statistik Order',
            value: (
                <div className="space-y-2">
                    <p className="flex items-center gap-2 text-sm font-semibold">
                        <BarChart3 className="size-4 text-primary" aria-hidden="true" />
                        Statistik Pesanan
                    </p>
                    <Badge variant="blue">Total Pesanan: {formatInteger(totalOrders)} pesanan</Badge>
                    <div className="space-y-1.5">
                        {STATUS_BADGES.map((badge) => {
                            const count = Math.max(0, Number(stats[badge.key] ?? 0));
                            const percent =
                                totalOrders > 0
                                    ? Math.round((count / totalOrders) * 10000) / 100
                                    : 0;

                            return (
                                <div
                                    key={badge.key}
                                    className="flex flex-wrap items-center justify-between gap-2 text-sm"
                                >
                                    <Badge variant={badge.variant}>{badge.label}</Badge>
                                    <span className="text-muted-foreground">
                                        {percent}% ({formatInteger(count)} pesanan)
                                    </span>
                                </div>
                            );
                        })}
                    </div>
                </div>
            ),
        },
        {
            key: 'pesanan-terakhir',
            label: 'Pesanan Terakhir',
            value: (
                <div className="whitespace-normal">
                    {recent.length > 0 ? (
                        <ul className="list-inside list-disc space-y-1 text-sm text-muted-foreground">
                            {recent.map((row, index) => (
                                <li key={`${row.updated_at}-${index}`}>
                                    Selesai dalam waktu{' '}
                                    {formatDurationRecent(row.duration_seconds)} (Jumlah Pesanan:{' '}
                                    {formatInteger(row.quantity)})
                                </li>
                            ))}
                        </ul>
                    ) : (
                        <span className="text-muted-foreground">-</span>
                    )}
                </div>
            ),
        },
        {
            key: 'average-time',
            label: 'Average Time',
            value: current.average_time || '-',
        },
    ];

    const columns = [
        {
            id: 'label',
            headerName: 'Keterangan',
            enableSorting: false,
            enableHiding: false,
            header: ({ column }) => <DataTableColumnHeader column={column} title="Keterangan" />,
            cell: ({ row }) => <span className="font-medium">{row.original.label}</span>,
            width: '192px',
        },
        {
            id: 'value',
            headerName: 'Nilai',
            enableSorting: false,
            enableHiding: false,
            header: ({ column }) => <DataTableColumnHeader column={column} title="Nilai" />,
            cell: ({ row }) => row.original.value,
        },
    ];

    return (
        <Layout>
            <Head title={current.name ? `Detail Layanan - ${current.name}` : 'Detail Layanan'} />

            <div className={cn('space-y-4', !isUser && 'mx-auto w-full max-w-5xl px-4 py-8')}>
                <div>
                    <Button asChild variant="outline" size="sm">
                        <Link href="/price-list">
                            <ArrowLeft />
                            Kembali ke Daftar Harga
                        </Link>
                    </Button>
                </div>

                <Card className="shadow-sm">
                    <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-2">
                        <CardTitle className="flex items-center gap-2 text-lg font-semibold tracking-tight">
                            <Server className="size-4 text-primary" aria-hidden="true" />
                            {current.id ? <span className="text-muted-foreground">#{current.id}</span> : null}
                            {current.name || 'Detail Layanan'}
                        </CardTitle>
                        <Badge variant="blue">Rp {formatInteger(current.price)} / 1K</Badge>
                    </CardHeader>
                    <CardContent className="space-y-5">
                        <DataTable
                            title={null}
                            columns={columns}
                            data={rows}
                            card={false}
                            storageKey="table_guest_service_description"
                            emptyText="-"
                            defaultPageSize={25}
                            showSearch={false}
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            showColumnVisibility={false}
                            showToolbar={false}
                            getRowId={(row, index) => row?.key ?? String(index)}
                        />

                        <div className="flex justify-end">
                            <Button asChild>
                                <Link href={current.id ? `/order?id=${current.id}` : '/order'}>
                                    <ShoppingCart />
                                    Pesan Layanan
                                </Link>
                            </Button>
                        </div>
                    </CardContent>
                </Card>
            </div>
        </Layout>
    );
}
