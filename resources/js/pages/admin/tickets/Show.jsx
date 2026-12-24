import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, Send, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Separator } from '../../../components/ui/separator.jsx';
import { Textarea } from '../../../components/ui/textarea.jsx';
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

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export function TicketDetailContent({ ticket, replies = [], statuses = [], inDialog = false }) {
    const confirm = useConfirm();
    const replyForm = useForm({ message: '' });
    const statusForm = useForm({ status: ticket?.status ?? '' });

    if (!ticket) {
        return <p className="text-sm text-muted-foreground">Tiket tidak ditemukan.</p>;
    }

    const submitReply = (event) => {
        event.preventDefault();
        replyForm.post(`/admin/ticket/${ticket.id}/reply`, {
            preserveScroll: true,
            onSuccess: () => replyForm.reset('message'),
        });
    };

    const submitStatus = (event) => {
        event.preventDefault();
        statusForm.post(`/admin/ticket/${ticket.id}/status`, { preserveScroll: true });
    };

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
        />
    );

    const conversationContent =
        replies.length === 0 ? (
            <p className="text-sm text-muted-foreground">Belum ada balasan.</p>
        ) : (
            <ol className="space-y-4">
                {replies.map((reply) => (
                    <li
                        key={reply.id}
                        className={`w-fit max-w-[85%] rounded-lg border p-4 ${
                            reply.sender === 'admin'
                                ? 'ml-auto border-primary/20 bg-primary/10'
                                : 'mr-auto bg-muted/50'
                        }`}
                    >
                        <p className="mb-1 text-xs font-bold tracking-wide text-muted-foreground uppercase">
                            {reply.sender_label ?? (reply.sender === 'admin' ? 'Admin' : 'User')}
                            {reply.created_at ? ` • ${formatDateTime(reply.created_at)}` : ''}
                        </p>
                        <p className="text-sm break-words whitespace-pre-wrap">{reply.message ?? reply.msg}</p>
                    </li>
                ))}
            </ol>
        );

    const replyFormContent = (
        <form onSubmit={submitReply} className="space-y-3">
            <div className="grid gap-2">
                <Label htmlFor="ticket-reply">Pesan balasan</Label>
                <Textarea
                    id="ticket-reply"
                    value={replyForm.data.message}
                    onChange={(e) => replyForm.setData('message', e.target.value)}
                    rows={4}
                    placeholder="Tulis balasan..."
                />
                {replyForm.errors.message && <p className="text-sm text-destructive">{replyForm.errors.message}</p>}
            </div>
            <Button type="submit" disabled={replyForm.processing}>
                <Send className="h-4 w-4" aria-hidden="true" />
                {replyForm.processing ? 'Mengirim...' : 'Kirim Balasan'}
            </Button>
        </form>
    );

    const statusFormContent = (
        <form onSubmit={submitStatus} className="flex flex-wrap items-end gap-3">
            <div className="grid w-52 gap-2">
                <Label htmlFor="ticket-status">Status</Label>
                <select
                    id="ticket-status"
                    value={statusForm.data.status}
                    onChange={(e) => statusForm.setData('status', e.target.value)}
                    className={SELECT_CLASS}
                >
                    {statuses.map((status) => (
                        <option key={status} value={status}>
                            {status}
                        </option>
                    ))}
                </select>
                {statusForm.errors.status && <p className="text-sm text-destructive">{statusForm.errors.status}</p>}
            </div>
            <Button type="submit" disabled={statusForm.processing}>
                {statusForm.processing ? 'Menyimpan...' : 'Simpan Status'}
            </Button>
        </form>
    );

    return (
        <div className="space-y-6">
            {!inDialog && (
                <Button variant="outline" size="sm" asChild>
                    <Link href="/admin/ticket">
                        <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                        Kembali ke daftar tiket
                    </Link>
                </Button>
            )}

            {inDialog ? (
                <>
                    <section className="space-y-3">
                        <h3 className="text-base font-semibold text-foreground">Informasi Tiket</h3>
                        {detailTable}
                    </section>

                    <Separator />

                    <section className="space-y-3">
                        <h3 className="text-base font-semibold text-foreground">Percakapan</h3>
                        {conversationContent}
                    </section>

                    <Separator />

                    <section className="space-y-3">
                        <h3 className="text-base font-semibold text-foreground">Balas Tiket</h3>
                        {replyFormContent}
                    </section>

                    <Separator />

                    <section className="space-y-3">
                        <h3 className="text-base font-semibold text-foreground">Ubah Status</h3>
                        {statusFormContent}
                    </section>
                </>
            ) : (
                <>
                    <Card>
                        <CardHeader>
                            <CardTitle>Detail Tiket #{ticket.id}</CardTitle>
                        </CardHeader>
                        <CardContent>{detailTable}</CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle>Percakapan</CardTitle>
                        </CardHeader>
                        <CardContent>{conversationContent}</CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle>Balas Tiket</CardTitle>
                        </CardHeader>
                        <CardContent>{replyFormContent}</CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle>Ubah Status</CardTitle>
                        </CardHeader>
                        <CardContent>{statusFormContent}</CardContent>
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
                </>
            )}
        </div>
    );
}

export default function TicketShow({ ticket, replies = [], statuses = [] }) {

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

                <TicketDetailContent ticket={ticket} replies={replies} statuses={statuses} />
            </div>
        </AdminLayout>
    );
}
