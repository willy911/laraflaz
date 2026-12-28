import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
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

// Warna status_ticket & type_ticket (Lib.php CI).
const STATUS_BADGE_VARIANTS = {
    Waiting: 'amber',
    'User Reply': 'blue',
    Responded: 'green',
    Closed: 'red',
};

const TYPE_BADGE_VARIANTS = {
    order: 'green',
    deposit: 'default',
    api: 'red',
    layanan: 'blue',
};

function StatusBadge({ status }) {
    return (
        <Badge variant={STATUS_BADGE_VARIANTS[status] ?? 'secondary'} className="uppercase">
            {displayValue(status)}
        </Badge>
    );
}

function TypeBadge({ type }) {
    return (
        <Badge variant={TYPE_BADGE_VARIANTS[String(type ?? '').toLowerCase()] ?? 'secondary'} className="uppercase">
            {displayValue(type)}
        </Badge>
    );
}

/**
 * Konten Detail Tiket: HANYA informasi tiket (read-only).
 * Percakapan, form balasan, dan ubah status ada di Reply.jsx / kolom Status table.
 */
export function TicketDetailContent({ ticket, inDialog = false }) {
    const confirm = useConfirm();

    if (!ticket) {
        return <p className="text-sm text-muted-foreground">Tiket tidak ditemukan.</p>;
    }

    const handleDelete = () => {
        confirm({
            title: 'Hapus Tiket',
            description: `Hapus tiket #${ticket.id}?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`/admin/ticket/${ticket.id}`);
            },
        });
    };

    const rows = [
        { label: 'ID', value: ticket.id },
        {
            label: 'Pengguna',
            value: (
                <>
                    {ticket.username ?? (ticket.user_id ? `#${ticket.user_id}` : '-')}
                    {ticket.user_full_name ? ` (${ticket.user_full_name})` : ''}
                </>
            ),
        },
        {
            label: 'Tipe',
            value: <TypeBadge type={ticket.type} />,
        },
        { label: 'Subjek', value: displayValue(ticket.subject) },
        {
            label: 'Status',
            value: <StatusBadge status={ticket.status} />,
        },
        { label: 'Dibaca admin', value: Number(ticket.is_read_admin) === 1 ? 'Ya' : 'Belum' },
        { label: 'Dibaca user', value: Number(ticket.is_read_user) === 1 ? 'Ya' : 'Belum' },
        { label: 'Tanggal/Waktu Dibuat', value: formatDateTime(ticket.created_at) },
        { label: 'Pembaharuan Terakhir', value: formatDateTime(ticket.updated_at) },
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

    if (inDialog) {
        return detailTable;
    }

    return (
        <div className="space-y-6">
            <Button variant="outline" size="sm" asChild>
                <Link href="/admin/ticket">
                    <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                    Kembali ke daftar tiket
                </Link>
            </Button>

            <Card>
                <CardHeader>
                    <CardTitle>Detail Tiket #{ticket.id}</CardTitle>
                </CardHeader>
                <CardContent>{detailTable}</CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>Aksi Admin</CardTitle>
                </CardHeader>
                <CardContent>
                    <Button type="button" variant="destructive" onClick={handleDelete}>
                        <Trash2 className="h-4 w-4" aria-hidden="true" />
                        Hapus Tiket
                    </Button>
                </CardContent>
            </Card>
        </div>
    );
}

export default function TicketShow({ ticket }) {
    if (!ticket) {
        return (
            <AdminLayout>
                <Head title="Detail Tiket" />
                <p className="text-sm text-muted-foreground">Tiket tidak ditemukan.</p>
            </AdminLayout>
        );
    }

    return (
        <AdminLayout>
            <Head title={`Tiket #${ticket.id}`} />

            <div className="space-y-6">
                <TicketDetailContent ticket={ticket} />
            </div>
        </AdminLayout>
    );
}
