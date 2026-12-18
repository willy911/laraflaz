import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, Package } from 'lucide-react';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import UserLayout from '../../../Layouts/UserLayout.jsx';

function formatRupiah(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    const amount = Number(value);

    if (Number.isNaN(amount)) {
        return '-';
    }

    return `Rp ${new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(amount)}`;
}

function formatNumber(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    const amount = Number(value);

    if (Number.isNaN(amount)) {
        return '-';
    }

    return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(amount);
}

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

function yesNo(value) {
    return Number(value) === 1 ? 'Ya' : 'Tidak';
}

// Warna badge mengikuti Lib::status_order CI: warning -> amber, info -> biru,
// success -> hijau, danger -> merah, selain itu netral (secondary).
const STATUS_COLORS = {
    Pending: 'amber',
    Processing: 'blue',
    'In progress': 'blue',
    'In Progress': 'blue',
    Success: 'green',
    Error: 'red',
};

function Field({ label, children }) {
    return (
        <div className="space-y-1">
            <dt className="text-xs font-medium text-muted-foreground">{label}</dt>
            <dd className="text-sm break-words">{children}</dd>
        </div>
    );
}

export function OrderDetailContent({ order, inDialog = false }) {
    const statusColor = STATUS_COLORS[order?.status] ?? 'secondary';

    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex items-center gap-2 text-base">
                    <Package className="size-4" /> #{displayValue(order?.id)}
                </CardTitle>
            </CardHeader>
            <CardContent className="space-y-6">
                <dl className="grid gap-x-6 gap-y-4 md:grid-cols-2">
                    <Field label="ID Order">{displayValue(order?.id)}</Field>
                    <Field label="Pesanan via API">{yesNo(order?.is_api)}</Field>

                    <Field label="Layanan">
                        {order?.service_id
                            ? `${order.service_id} - ${displayValue(order.service)}`
                            : displayValue(order?.service)}
                    </Field>
                    <Field label="Pengembalian Dana">{yesNo(order?.is_refund)}</Field>

                    <Field label="Target">{displayValue(order?.target)}</Field>
                    <Field label="Jumlah Awal">{formatNumber(order?.start_count)}</Field>

                    <Field label="Jumlah">{formatNumber(order?.quantity)}</Field>
                    <Field label="Jumlah Kurang">{formatNumber(order?.remains)}</Field>

                    <Field label="Harga">{formatRupiah(order?.price)}</Field>
                    <Field label="Tgl. Dibuat">{displayValue(order?.created_at)}</Field>

                    <Field label="Status">
                        <Badge variant={statusColor}>
                            {String(displayValue(order?.status)).toUpperCase()}
                        </Badge>
                    </Field>
                    <Field label="Tgl. Pembaruan">{displayValue(order?.updated_at)}</Field>
                </dl>

                <div className="space-y-1">
                    <p className="text-xs font-medium text-muted-foreground">Data Lain</p>
                    <div className="max-h-[100px] overflow-auto rounded-md border bg-muted/30 p-3 text-sm break-words whitespace-pre-line">
                        {order?.custom_comments ? order.custom_comments : '-'}
                    </div>
                </div>

                {!inDialog && (
                    <div className="flex justify-end border-t pt-4">
                        <Button asChild variant="outline">
                            <Link href="/order/history">
                                <ArrowLeft /> Kembali
                            </Link>
                        </Button>
                    </div>
                )}
            </CardContent>
        </Card>
    );
}

export default function OrderDetail({ order }) {
    return (
        <UserLayout>
            <Head title={`Detail Pesanan #${displayValue(order?.id)}`} />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-semibold tracking-tight">Detail Pesanan</h1>
                    <p className="text-sm text-muted-foreground">
                        Order ID #{displayValue(order?.id)}
                    </p>
                </div>

                <OrderDetailContent order={order} />
            </div>
        </UserLayout>
    );
}
