import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Table, TableBody, TableCell, TableRow } from '../../../components/ui/table.jsx';
import { formatDateTime } from '../../../lib/utils.js';

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

// Baris tabel detail: label kiri (muted), nilai kanan.
function DetailRow({ label, children }) {
    return (
        <TableRow>
            <TableCell className="w-1/2 align-top font-medium whitespace-normal text-muted-foreground uppercase">{label}</TableCell>
            <TableCell className="align-top break-words whitespace-pre-wrap">{children}</TableCell>
        </TableRow>
    );
}

// Warna status refill (controller Refill CI).
const STATUS_BADGE_VARIANTS = {
    Pending: 'amber',
    Processing: 'blue',
    'In progress': 'blue',
    Success: 'green',
    Error: 'red',
};

function StatusBadge({ status }) {
    return (
        <Badge variant={STATUS_BADGE_VARIANTS[status] ?? 'secondary'} className="uppercase">
            {displayValue(status)}
        </Badge>
    );
}

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export function RefillDetailContent({ refill, statuses = [], inDialog = false }) {
    const confirm = useConfirm();
    const { data, setData, post, processing, errors } = useForm({
        status: refill?.status ?? '',
    });

    if (!refill) {
        return <p className="text-sm text-muted-foreground">Refill tidak ditemukan.</p>;
    }

    const submitStatus = (event) => {
        event.preventDefault();
        post(`/admin/refill/${refill.id}/status`, { preserveScroll: true });
    };

    const handleDelete = () => {
        confirm({
            title: 'Hapus Refill',
            description: `Hapus refill #${refill.id}?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`/admin/refill/${refill.id}`, {
                    onSuccess: () => router.visit('/admin/refill'),
                });
            },
        });
    };

    return (
        <div className="space-y-6">
            {!inDialog && (
                <Button variant="outline" size="sm" asChild>
                    <Link href="/admin/refill">
                        <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                        Kembali ke daftar refill
                    </Link>
                </Button>
            )}

            <Card>
                <CardHeader>
                    <CardTitle>Detail Refill #{refill.id}</CardTitle>
                </CardHeader>
                <CardContent>
                    <Table>
                        <TableBody>
                            <DetailRow label="ID">{refill.id}</DetailRow>
                            <DetailRow label="ID Order">{displayValue(refill.order_id)}</DetailRow>
                            <DetailRow label="Pengguna">
                                {refill.username ?? refill.user_name ?? (refill.user_id ? `#${refill.user_id}` : '-')}
                            </DetailRow>
                            <DetailRow label="Layanan">{displayValue(refill.service)}</DetailRow>
                            <DetailRow label="Target">{displayValue(refill.target)}</DetailRow>
                            <DetailRow label="Status">
                                <StatusBadge status={refill.status} />
                            </DetailRow>
                            <DetailRow label="API">{displayValue(refill.api_name)}</DetailRow>
                            <DetailRow label="ID Refill Provider">{displayValue(refill.api_refill_id)}</DetailRow>
                            <DetailRow label="Log Refill Provider">{displayValue(refill.api_log_refill)}</DetailRow>
                            <DetailRow label="Tanggal/Waktu Dibuat">{formatDateTime(refill.created_at)}</DetailRow>
                            <DetailRow label="Pembaruan Terbaru">{formatDateTime(refill.updated_at)}</DetailRow>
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
                            <Label htmlFor={inDialog ? 'refill-status-dialog' : 'refill-status'}>Status</Label>
                            <select
                                id={inDialog ? 'refill-status-dialog' : 'refill-status'}
                                value={data.status}
                                onChange={(event) => setData('status', event.target.value)}
                                className={SELECT_CLASS}
                            >
                                {statuses.map((status) => (
                                    <option key={status} value={status}>
                                        {status}
                                    </option>
                                ))}
                            </select>
                            {errors.status && <p className="text-sm text-destructive">{errors.status}</p>}
                        </div>
                        <Button type="submit" disabled={processing}>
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
                    <Button type="button" variant="destructive" onClick={handleDelete}>
                        <Trash2 className="h-4 w-4" aria-hidden="true" />
                        Hapus Refill
                    </Button>
                </CardContent>
            </Card>
        </div>
    );
}

export default function RefillShow({ refill, statuses = [] }) {

    if (!refill) {
        return (
            <AdminLayout>
                <Head title="Detail Refill" />
                <p className="text-sm text-muted-foreground">Refill tidak ditemukan.</p>
            </AdminLayout>
        );
    }

    return (
        <AdminLayout>
            <Head title={`Refill #${refill.id}`} />

            <div className="space-y-6">

                <RefillDetailContent refill={refill} statuses={statuses} />
            </div>
        </AdminLayout>
    );
}
