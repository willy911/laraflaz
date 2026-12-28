import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Separator } from '../../../components/ui/separator.jsx';
import { formatDateTime } from '../../../lib/utils.js';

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

    const rows = [
        { label: 'ID', value: refill.id },
        { label: 'ID Order', value: displayValue(refill.order_id) },
        {
            label: 'Pengguna',
            value: refill.username ?? refill.user_name ?? (refill.user_id ? `#${refill.user_id}` : '-'),
        },
        { label: 'Layanan', value: displayValue(refill.service) },
        { label: 'Target', value: displayValue(refill.target) },
        {
            label: 'Status',
            value: <StatusBadge status={refill.status} />,
        },
        { label: 'API', value: displayValue(refill.api_name) },
        { label: 'ID Refill Provider', value: displayValue(refill.api_refill_id) },
        { label: 'Log Refill Provider', value: displayValue(refill.api_log_refill) },
        { label: 'Tanggal/Waktu Dibuat', value: formatDateTime(refill.created_at) },
        { label: 'Pembaruan Terbaru', value: formatDateTime(refill.updated_at) },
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

    const statusForm = (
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
    );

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

            {inDialog ? (
                <>
                    {detailTable}
                    <Separator />
                    <div className="space-y-3">
                        <h3 className="text-base font-semibold">Ubah Status</h3>
                        {statusForm}
                    </div>
                </>
            ) : (
                <>
                    <Card>
                        <CardHeader>
                            <CardTitle>Detail Refill #{refill.id}</CardTitle>
                        </CardHeader>
                        <CardContent>{detailTable}</CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle>Ubah Status</CardTitle>
                        </CardHeader>
                        <CardContent>{statusForm}</CardContent>
                    </Card>
                </>
            )}

            {!inDialog && (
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
            )}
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
