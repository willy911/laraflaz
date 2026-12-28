import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, Copy } from 'lucide-react';
import { toast } from 'sonner';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { formatDateTime, formatInteger, formatRupiah } from '../../../lib/utils.js';

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

// Kolom tabel detail: label kiri (muted), nilai kanan.
const detailColumns = [
    {
        id: 'label',
        accessorKey: 'label',
        header: '',
        enableSorting: false,
        enableHiding: false,
        width: '50%',
        cell: ({ row }) => (
            <div className="align-top font-medium whitespace-normal text-muted-foreground uppercase">
                {row.original.label}
            </div>
        ),
    },
    {
        id: 'value',
        accessorKey: 'value',
        header: '',
        enableSorting: false,
        enableHiding: false,
        cell: ({ row }) => (
            <div className="align-top break-words whitespace-pre-wrap">{row.original.value}</div>
        ),
    },
];

// Mapping status_order (Lib.php CI) ke variant Badge token tema.
const STATUS_BADGE_VARIANTS = {
    Pending: 'amber',
    Processing: 'blue',
    'In progress': 'blue',
    Success: 'green',
    Error: 'red',
    Partial: 'secondary',
};

function StatusBadge({ status }) {
    return (
        <Badge variant={STATUS_BADGE_VARIANTS[status] ?? 'secondary'} className="uppercase">
            {displayValue(status)}
        </Badge>
    );
}

// Konten detail order bersifat read-only: perubahan status dan aksi admin
// dilakukan dari tabel daftar order (Index), bukan dari halaman detail.
export function OrderDetailContent({ order, inDialog = false }) {
    if (!order) {
        return <p className="text-sm text-muted-foreground">Order tidak ditemukan.</p>;
    }

    const handleCopyTarget = async () => {
        const value = order.target === null || order.target === undefined ? '' : String(order.target).trim();

        if (!value) {
            toast.info('Target kosong.');

            return;
        }

        try {
            await navigator.clipboard.writeText(value);
            toast.success('Target disalin.');
        } catch {
            toast.error('Gagal menyalin ke clipboard.');
        }
    };

    const rows = [
        { label: 'ID', value: order.id },
        { label: 'POID', value: displayValue(order.api_order_id) },
        {
            label: 'Pengguna',
            value: order.username ?? (order.user_id ? `#${order.user_id}` : '-'),
        },
        { label: 'Layanan', value: displayValue(order.service_name ?? order.service) },
        {
            label: 'Target',
            value: (
                <div className="flex items-start gap-1.5">
                    <div className="break-all whitespace-pre-wrap" title={order.target ?? undefined}>
                        {displayValue(order.target)}
                    </div>
                    {order.target && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            className="size-6 shrink-0"
                            onClick={handleCopyTarget}
                            title="Salin target"
                            aria-label="Salin target"
                        >
                            <Copy className="h-4 w-4" aria-hidden="true" />
                        </Button>
                    )}
                </div>
            ),
        },
        { label: 'Jumlah', value: formatInteger(order.quantity) },
        { label: 'Harga', value: formatRupiah(order.price) },
        { label: 'Keuntungan', value: formatRupiah(order.profit) },
        {
            label: 'Status',
            value: <StatusBadge status={order.status} />,
        },
        { label: 'Sumber', value: order.is_api === 1 ? 'API' : 'WEB' },
        { label: 'Pengembalian Dana', value: order.is_refund === 1 ? 'YA' : 'TIDAK' },
        { label: 'Jumlah Awal', value: formatInteger(order.start_count) },
        { label: 'Jumlah Kurang', value: formatInteger(order.remains) },
        { label: 'Kustom Komentar', value: displayValue(order.custom_comments) },
        { label: 'Kustom Link', value: displayValue(order.custom_link) },
        { label: 'API', value: displayValue(order.api_name) },
        { label: 'Log Pesan API', value: displayValue(order.api_log_order) },
        { label: 'Log Status API', value: displayValue(order.api_log_status) },
        { label: 'Tanggal/Waktu Dibuat', value: formatDateTime(order.created_at) },
        { label: 'Pembaruan Terbaru', value: formatDateTime(order.updated_at) },
        {
            label: 'Refill / Cancel',
            value: `Refill: ${order.is_refill === 1 ? 'YA' : 'TIDAK'} · Cancel: ${order.is_cancel === 1 ? 'YA' : 'TIDAK'}`,
        },
        { label: 'Next refill', value: displayValue(order.next_refill) },
        { label: 'Next cancel', value: displayValue(order.next_cancel) },
    ];

    const detailTable = (
        <DataTable
            columns={detailColumns}
            data={rows}
            getRowId={(row, index) => String(row.id ?? index)}
            card={false}
            showSearch={false}
            showFilterToggle={false}
            showRowsPerPage={false}
            showColumnVisibility={false}
            showToolbar={false}
            showPagination={false}
            defaultPageSize={100}
            storageKey={null}
            showRowSelection={false}
        />
    );

    return (
        <div className="space-y-6">
            {!inDialog && (
                <Button variant="outline" size="sm" asChild>
                    <Link href="/admin/order">
                        <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                        Kembali ke daftar order
                    </Link>
                </Button>
            )}

            {inDialog ? (
                detailTable
            ) : (
                <Card>
                    <CardHeader>
                        <CardTitle>Detail Order #{order.id}</CardTitle>
                    </CardHeader>
                    <CardContent>{detailTable}</CardContent>
                </Card>
            )}
        </div>
    );
}

export default function OrderShow({ order }) {
    if (!order) {
        return (
            <AdminLayout>
                <Head title="Detail Order" />
                <p className="text-sm text-muted-foreground">Order tidak ditemukan.</p>
            </AdminLayout>
        );
    }

    return (
        <AdminLayout>
            <Head title={`Order #${order.id}`} />

            <div className="space-y-6">
                <OrderDetailContent order={order} />
            </div>
        </AdminLayout>
    );
}
