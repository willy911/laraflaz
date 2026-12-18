import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, Check, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../../../components/ui/select.jsx';
import { Table, TableBody, TableCell, TableRow } from '../../../components/ui/table.jsx';
import { formatDateTime, formatRupiah } from '../../../lib/utils.js';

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

// Mapping status_deposit (Lib.php CI) ke variant Badge token tema.
const STATUS_BADGE_VARIANTS = {
    Pending: 'amber',
    Success: 'green',
    Canceled: 'red',
};

function StatusBadge({ status }) {
    return (
        <Badge variant={STATUS_BADGE_VARIANTS[status] ?? 'secondary'} className="uppercase">
            {displayValue(status)}
        </Badge>
    );
}

export function DepositDetailContent({ deposit, statuses = [], inDialog = false }) {
    const confirm = useConfirm();
    const { data, setData, post, processing, errors } = useForm({
        status: deposit?.status ?? '',
    });

    if (!deposit) {
        return <p className="text-sm text-muted-foreground">Deposit tidak ditemukan.</p>;
    }

    const isPending = deposit.status === 'Pending';

    const submitStatus = (event) => {
        event.preventDefault();
        post(`/admin/deposit/${deposit.id}/status`, { preserveScroll: true });
    };

    const handleConfirm = () => {
        confirm({
            title: 'Konfirmasi Deposit',
            description: `Konfirmasi deposit #${deposit.id} sebesar ${formatRupiah(deposit.balance)}?`,
            confirmLabel: 'Konfirmasi',
            confirmVariant: 'default',
            onConfirm: () => {
                router.post(`/admin/deposit/${deposit.id}/confirm`, {}, { preserveScroll: true });
            },
        });
    };

    const handleDelete = () => {
        confirm({
            title: 'Hapus Deposit',
            description: `Hapus deposit #${deposit.id}?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`/admin/deposit/${deposit.id}`);
            },
        });
    };

    return (
        <div className="space-y-6">
            {!inDialog && (
                <Button variant="outline" size="sm" asChild>
                    <Link href="/admin/deposit">
                        <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                        Kembali ke daftar deposit
                    </Link>
                </Button>
            )}

            <Card>
                <CardHeader>
                    <CardTitle>Detail Deposit #{deposit.id}</CardTitle>
                </CardHeader>
                <CardContent>
                    <Table>
                        <TableBody>
                            <DetailRow label="ID">{deposit.id}</DetailRow>
                            <DetailRow label="Pengguna">
                                {deposit.username ?? (deposit.user_id ? `#${deposit.user_id}` : '-')}
                            </DetailRow>
                            <DetailRow label="Metode Deposit">{displayValue(deposit.deposit_method_name)}</DetailRow>
                            <DetailRow label="Jumlah">{formatRupiah(deposit.amount)}</DetailRow>
                            <DetailRow label="Saldo Didapat">{formatRupiah(deposit.balance)}</DetailRow>
                            <DetailRow label="Status">
                                <StatusBadge status={deposit.status} />
                            </DetailRow>
                            <DetailRow label="Nomor Telepon Pengirim">{displayValue(deposit.phone_number)}</DetailRow>
                            <DetailRow label="Tanggal/Waktu Dibuat">{formatDateTime(deposit.created_at)}</DetailRow>
                            <DetailRow label="Pembaruan Terbaru">{formatDateTime(deposit.updated_at)}</DetailRow>
                        </TableBody>
                    </Table>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>Konfirmasi / Status</CardTitle>
                </CardHeader>
                <CardContent>
                    <div className="space-y-4">
                        {isPending ? (
                            <div className="flex flex-wrap gap-2">
                                <Button type="button" size="sm" onClick={handleConfirm}>
                                    <Check className="h-4 w-4" aria-hidden="true" />
                                    Konfirmasi Deposit (Success)
                                </Button>
                            </div>
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                Deposit sudah final ({deposit.status}); konfirmasi ulang tidak akan mengkredit lagi.
                            </p>
                        )}

                        <form onSubmit={submitStatus} className="flex flex-wrap items-end gap-3">
                            <div className="grid w-52 gap-2">
                                <Label htmlFor={inDialog ? 'dialog-deposit-status' : 'deposit-status'}>Ubah status</Label>
                                <Select value={data.status} onValueChange={(value) => setData('status', value)}>
                                    <SelectTrigger id={inDialog ? 'dialog-deposit-status' : 'deposit-status'}>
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
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>Aksi Admin</CardTitle>
                </CardHeader>
                <CardContent>
                    <Button type="button" variant="destructive" size="sm" onClick={handleDelete}>
                        <Trash2 className="h-4 w-4" aria-hidden="true" />
                        Hapus Deposit
                    </Button>
                </CardContent>
            </Card>
        </div>
    );
}

export default function DepositShow({ deposit, statuses = [] }) {
    if (!deposit) {
        return (
            <AdminLayout>
                <Head title="Detail Deposit" />
                <p className="text-sm text-muted-foreground">Deposit tidak ditemukan.</p>
            </AdminLayout>
        );
    }

    return (
        <AdminLayout>
            <Head title={`Deposit #${deposit.id}`} />

            <div className="space-y-6">

                <DepositDetailContent deposit={deposit} statuses={statuses} />
            </div>
        </AdminLayout>
    );
}
