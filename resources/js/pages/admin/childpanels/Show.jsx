import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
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

// Warna status CI (Childpanel controller): Pending=warning, Activated=success.
const STATUS_BADGE_VARIANTS = {
    warning: 'amber',
    success: 'green',
    danger: 'red',
    info: 'blue',
    primary: 'default',
};

function StatusBadge({ status, color }) {
    return <Badge variant={STATUS_BADGE_VARIANTS[color] ?? 'secondary'}>{displayValue(status)}</Badge>;
}

const SELECT_CLASS =
    'h-9 rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export function ChildPanelDetailContent({ childpanel, statuses = [], statusColors = {}, inDialog = false }) {
    if (!childpanel) {
        return <p className="text-sm text-muted-foreground">Data childpanel tidak ditemukan.</p>;
    }

    const handleStatusChange = (nextStatus) => {
        if (!nextStatus || nextStatus === childpanel.status) {
            return;
        }

        router.post(`/admin/childpanel/${childpanel.id}/status`, { status: nextStatus }, { preserveScroll: true });
    };

    return (
        <div className="space-y-6">
            {!inDialog && (
                <Button variant="outline" size="sm" asChild>
                    <Link href="/admin/childpanel">
                        <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                        Kembali ke daftar childpanel
                    </Link>
                </Button>
            )}

            <Card>
                <CardHeader>
                    <CardTitle>Detail Childpanel #{childpanel.id}</CardTitle>
                </CardHeader>
                <CardContent>
                    <Table>
                        <TableBody>
                            <DetailRow label="ID">{childpanel.id}</DetailRow>
                            <DetailRow label="Domain">{displayValue(childpanel.domain)}</DetailRow>
                            <DetailRow label="Username Admin">{displayValue(childpanel.child_username)}</DetailRow>
                            <DetailRow label="Pemilik">
                                {childpanel.username ?? (childpanel.user_id ? `#${childpanel.user_id}` : '-')}
                                {childpanel.user_full_name ? ` (${childpanel.user_full_name})` : ''}
                            </DetailRow>
                            <DetailRow label="Status">
                                <StatusBadge status={childpanel.status} color={statusColors[childpanel.status]} />
                            </DetailRow>
                            <DetailRow label="Tanggal/Waktu Dibuat">{formatDateTime(childpanel.created_at)}</DetailRow>
                            <DetailRow label="Pembaruan Terbaru">{formatDateTime(childpanel.updated_at)}</DetailRow>
                        </TableBody>
                    </Table>

                    <p className="mt-4 text-xs text-muted-foreground">
                        Password admin childpanel tidak ditampilkan karena termasuk kredensial.
                    </p>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>Ubah Status</CardTitle>
                </CardHeader>
                <CardContent>
                    <div className="flex flex-wrap items-center gap-3">
                        <select
                            aria-label="Pilih status childpanel"
                            defaultValue={childpanel.status}
                            onChange={(event) => handleStatusChange(event.target.value)}
                            className={SELECT_CLASS}
                        >
                            {statuses.map((status) => (
                                <option key={status} value={status}>
                                    {status}
                                </option>
                            ))}
                        </select>
                        <span className="text-xs text-muted-foreground">
                            Aktivasi berarti nameserver/domain sudah diproses admin (manual di luar aplikasi).
                        </span>
                    </div>
                </CardContent>
            </Card>
        </div>
    );
}

export default function ChildPanelShow({ childpanel, statuses = [], statusColors = {} }) {
    if (!childpanel) {
        return (
            <AdminLayout>
                <Head title="Detail Childpanel" />
                <p className="text-sm text-muted-foreground">Data childpanel tidak ditemukan.</p>
            </AdminLayout>
        );
    }

    return (
        <AdminLayout>
            <Head title={`Childpanel #${childpanel.id}`} />

            <div className="space-y-6">

                <ChildPanelDetailContent childpanel={childpanel} statuses={statuses} statusColors={statusColors} />
            </div>
        </AdminLayout>
    );
}
