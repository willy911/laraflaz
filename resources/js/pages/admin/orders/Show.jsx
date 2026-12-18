import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, Ban, Copy, RefreshCw, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../../../components/ui/select.jsx';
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
    Partial: 'outline',
};

function StatusBadge({ status }) {
    return (
        <Badge variant={STATUS_BADGE_VARIANTS[status] ?? 'secondary'} className="uppercase">
            {displayValue(status)}
        </Badge>
    );
}

export function OrderDetailContent({ order, statuses = [], inDialog = false }) {
    const confirm = useConfirm();
    const { data, setData, post, processing, errors } = useForm({
        status: order?.status ?? '',
    });

    if (!order) {
        return <p className="text-sm text-muted-foreground">Order tidak ditemukan.</p>;
    }

    const submitStatus = (event) => {
        event.preventDefault();
        post(`/admin/order/${order.id}/status`, { preserveScroll: true });
    };

    const handleForceRefill = () => {
        confirm({
            title: 'Force Refill',
            description: `Force refill order #${order.id}?`,
            confirmLabel: 'Force Refill',
            confirmVariant: 'default',
            onConfirm: () => {
                router.post(`/admin/order/${order.id}/force-refill`, {}, { preserveScroll: true });
            },
        });
    };

    const handleForceCancel = () => {
        confirm({
            title: 'Force Cancel',
            description: `Force cancel order #${order.id}?`,
            confirmLabel: 'Force Cancel',
            confirmVariant: 'default',
            onConfirm: () => {
                router.post(`/admin/order/${order.id}/force-cancel`, {}, { preserveScroll: true });
            },
        });
    };

    const handleDelete = () => {
        confirm({
            title: 'Hapus Order',
            description: `Hapus order #${order.id}?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`/admin/order/${order.id}`);
            },
        });
    };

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

            <Card>
                <CardHeader>
                    <CardTitle>Ubah Status</CardTitle>
                </CardHeader>
                <CardContent>
                    <form onSubmit={submitStatus} className="flex flex-wrap items-end gap-3">
                        <div className="grid w-52 gap-2">
                            <Label htmlFor={inDialog ? 'order-status-dialog' : 'order-status'}>Status</Label>
                            <Select value={data.status} onValueChange={(value) => setData('status', value)}>
                                <SelectTrigger id={inDialog ? 'order-status-dialog' : 'order-status'}>
                                    <SelectValue placeholder="Pilih status" />
                                </SelectTrigger>
                                <SelectContent>
                                    {statuses.map((status) => (
                                        <SelectItem key={status} value={status}>
                                            {status}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {errors.status && <p className="text-sm text-destructive">{errors.status}</p>}
                        </div>
                        <Button type="submit" size="sm" disabled={processing}>
                            {processing ? 'Menyimpan...' : 'Simpan Status'}
                        </Button>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>Aksi Admin</CardTitle>
                </CardHeader>
                <CardContent>
                    <div className="flex flex-wrap gap-2">
                        {order.is_refill === 1 && (
                            <Button type="button" size="sm" onClick={handleForceRefill} title="Force Refill">
                                <RefreshCw className="h-4 w-4" aria-hidden="true" />
                                Force Refill
                            </Button>
                        )}
                        {order.is_cancel === 1 && (
                            <Button type="button" variant="outline" size="sm" onClick={handleForceCancel} title="Force Cancel">
                                <Ban className="h-4 w-4" aria-hidden="true" />
                                Force Cancel
                            </Button>
                        )}
                        <Button type="button" variant="destructive" size="sm" onClick={handleDelete}>
                            <Trash2 className="h-4 w-4" aria-hidden="true" />
                            Hapus Order
                        </Button>
                    </div>
                </CardContent>
            </Card>
        </div>
    );
}

export default function OrderShow({ order, statuses = [] }) {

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

                <OrderDetailContent order={order} statuses={statuses} />
            </div>
        </AdminLayout>
    );
}
