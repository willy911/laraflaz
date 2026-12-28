import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { formatDateTime, formatRupiah } from '../../../lib/utils.js';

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

export function DepositDetailContent({ deposit, inDialog = false }) {
    const confirm = useConfirm();

    if (!deposit) {
        return <p className="text-sm text-muted-foreground">Deposit tidak ditemukan.</p>;
    }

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

    const rows = [
        { label: 'ID', value: deposit.id },
        {
            label: 'Pengguna',
            value: deposit.username ?? (deposit.user_id ? `#${deposit.user_id}` : '-'),
        },
        { label: 'Metode Deposit', value: displayValue(deposit.deposit_method_name) },
        { label: 'Jumlah', value: formatRupiah(deposit.amount) },
        { label: 'Saldo Didapat', value: formatRupiah(deposit.balance) },
        {
            label: 'Status',
            value: <StatusBadge status={deposit.status} />,
        },
        { label: 'Nomor Telepon Pengirim', value: displayValue(deposit.phone_number) },
        { label: 'Tanggal/Waktu Dibuat', value: formatDateTime(deposit.created_at) },
        { label: 'Pembaruan Terbaru', value: formatDateTime(deposit.updated_at) },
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
                    <Link href="/admin/deposit">
                        <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                        Kembali ke daftar deposit
                    </Link>
                </Button>
            )}

            {inDialog ? (
                detailTable
            ) : (
                <Card>
                    <CardHeader>
                        <CardTitle>Detail Deposit #{deposit.id}</CardTitle>
                    </CardHeader>
                    <CardContent>{detailTable}</CardContent>
                </Card>
            )}

            {!inDialog && (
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
            )}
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
