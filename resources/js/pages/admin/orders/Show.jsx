import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, Copy } from 'lucide-react';
import { toast } from 'sonner';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Table, TableBody, TableCell, TableRow } from '../../../components/ui/table.jsx';
import { formatDateTime, formatInteger, formatRupiah } from '../../../lib/utils.js';

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

// Baris detail: label kiri (muted), nilai kanan.
function DetailRow({ label, children }) {
    return (
        <TableRow>
            <TableCell className="w-1/2 align-top font-medium whitespace-normal text-muted-foreground uppercase">{label}</TableCell>
            <TableCell className="align-top break-words whitespace-pre-wrap">{children}</TableCell>
        </TableRow>
    );
}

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

            <Card>
                <CardHeader>
                    <CardTitle>Detail Order #{order.id}</CardTitle>
                </CardHeader>
                <CardContent>
                    <Table>
                        <TableBody>
                            <DetailRow label="ID">{order.id}</DetailRow>
                            <DetailRow label="POID">{displayValue(order.api_order_id)}</DetailRow>
                            <DetailRow label="Pengguna">
                                {order.username ?? (order.user_id ? `#${order.user_id}` : '-')}
                            </DetailRow>
                            <DetailRow label="Layanan">{displayValue(order.service_name ?? order.service)}</DetailRow>
                            <DetailRow label="Target">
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
                            </DetailRow>
                            <DetailRow label="Jumlah">{formatInteger(order.quantity)}</DetailRow>
                            <DetailRow label="Harga">{formatRupiah(order.price)}</DetailRow>
                            <DetailRow label="Keuntungan">{formatRupiah(order.profit)}</DetailRow>
                            <DetailRow label="Status">
                                <StatusBadge status={order.status} />
                            </DetailRow>
                            <DetailRow label="Sumber">{order.is_api === 1 ? 'API' : 'WEB'}</DetailRow>
                            <DetailRow label="Pengembalian Dana">{order.is_refund === 1 ? 'YA' : 'TIDAK'}</DetailRow>
                            <DetailRow label="Jumlah Awal">{formatInteger(order.start_count)}</DetailRow>
                            <DetailRow label="Jumlah Kurang">{formatInteger(order.remains)}</DetailRow>
                            <DetailRow label="Kustom Komentar">{displayValue(order.custom_comments)}</DetailRow>
                            <DetailRow label="Kustom Link">{displayValue(order.custom_link)}</DetailRow>
                            <DetailRow label="API">{displayValue(order.api_name)}</DetailRow>
                            <DetailRow label="Log Pesan API">{displayValue(order.api_log_order)}</DetailRow>
                            <DetailRow label="Log Status API">{displayValue(order.api_log_status)}</DetailRow>
                            <DetailRow label="Tanggal/Waktu Dibuat">{formatDateTime(order.created_at)}</DetailRow>
                            <DetailRow label="Pembaruan Terbaru">{formatDateTime(order.updated_at)}</DetailRow>
                            <DetailRow label="Refill / Cancel">
                                {`Refill: ${order.is_refill === 1 ? 'YA' : 'TIDAK'} · Cancel: ${order.is_cancel === 1 ? 'YA' : 'TIDAK'}`}
                            </DetailRow>
                            <DetailRow label="Next refill">{displayValue(order.next_refill)}</DetailRow>
                            <DetailRow label="Next cancel">{displayValue(order.next_cancel)}</DetailRow>
                        </TableBody>
                    </Table>
                </CardContent>
            </Card>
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
