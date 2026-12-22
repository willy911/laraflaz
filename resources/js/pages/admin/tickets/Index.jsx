import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { Eye, Filter, Mail, RotateCcw, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../../components/ui/dialog.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import { formatDateTime, formatInteger } from '../../../lib/utils.js';
import { TicketDetailContent } from './Show.jsx';

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

// Mapping status_ticket (Lib.php CI) ke variant Badge token tema.
const STATUS_BADGE_VARIANTS = {
    Waiting: 'amber',
    'User Reply': 'blue',
    Responded: 'green',
    Closed: 'red',
};

function StatusBadge({ status }) {
    return (
        <Badge variant={STATUS_BADGE_VARIANTS[status] ?? 'secondary'} className="uppercase">
            {displayValue(status)}
        </Badge>
    );
}

// Mapping type_ticket (Lib.php CI): order=green, deposit=default (brand),
// api=red, layanan=blue, lain=secondary.
const TYPE_BADGE_VARIANTS = {
    order: 'green',
    deposit: 'default',
    api: 'red',
    layanan: 'blue',
};

function TypeBadge({ type }) {
    return (
        <Badge variant={TYPE_BADGE_VARIANTS[String(type ?? '').toLowerCase()] ?? 'secondary'} className="uppercase">
            {displayValue(type)}
        </Badge>
    );
}

// Select native bergaya shadcn: form filter GET harus tetap mengirim field
// `status`/`search`, termasuk opsi kosong "Semua status".
const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export default function TicketIndex({ tickets, filters = {}, statuses = [] }) {
    const confirm = useConfirm();
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    const [detailOpen, setDetailOpen] = useState(false);
    const [detailId, setDetailId] = useState(null);
    const [detail, setDetail] = useState(null);
    const [detailLoading, setDetailLoading] = useState(false);
    const [detailError, setDetailError] = useState(null);

    const handleDelete = (ticket) => {
        confirm({
            title: 'Hapus Tiket',
            description: `Hapus tiket #${ticket.id} "${ticket.subject}"?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`/admin/ticket/${ticket.id}`, { preserveScroll: true });
            },
        });
    };

    const openDetail = async (id) => {
        setDetailId(id);
        setDetail(null);
        setDetailError(null);
        setDetailLoading(true);
        setDetailOpen(true);

        try {
            const response = await fetch(`/admin/ticket/${id}`, {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error('Gagal memuat detail.');
            }

            const payload = await response.json();
            setDetail(payload);
        } catch (error) {
            setDetailError('Gagal memuat detail.');
        } finally {
            setDetailLoading(false);
        }
    };

    const handleDetailOpenChange = (open) => {
        setDetailOpen(open);
        if (!open) {
            setDetailId(null);
            setDetail(null);
            setDetailError(null);
            setDetailLoading(false);
        }
    };

    const columns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => <span className="font-medium whitespace-nowrap">{row.original.id}</span>,
            width: '70px',
        },
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'Tanggal/Waktu Dibuat',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tanggal/Waktu Dibuat" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">{formatDateTime(row.original.created_at)}</span>
            ),
        },
        {
            id: 'updated_at',
            accessorKey: 'updated_at',
            headerName: 'Pembaharuan Terakhir',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Pembaharuan Terakhir" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">{formatDateTime(row.original.updated_at)}</span>
            ),
        },
        {
            id: 'username',
            accessorKey: 'username',
            headerName: 'Pengguna',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Pengguna" />,
            cell: ({ row }) => {
                const ticket = row.original;

                return (
                    <span className="whitespace-nowrap text-muted-foreground">
                        {ticket.username ?? (ticket.user_id ? `#${ticket.user_id}` : '-')}
                    </span>
                );
            },
        },
        {
            id: 'type',
            accessorKey: 'type',
            headerName: 'Tipe',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tipe" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap">
                    <TypeBadge type={row.original.type} />
                </span>
            ),
        },
        {
            id: 'subject',
            accessorKey: 'subject',
            headerName: 'Subjek',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Subjek" />,
            cell: ({ row }) => {
                const ticket = row.original;

                return (
                    <span className="text-muted-foreground">
                        {Number(ticket.is_read_admin) === 0 && (
                            <Mail className="mr-1 inline h-4 w-4 text-amber-500" aria-hidden="true" />
                        )}
                        {displayValue(ticket.subject)}
                    </span>
                );
            },
        },
        {
            id: 'status',
            accessorKey: 'status',
            headerName: 'Status',
            header: ({ column }) => (
                <div className="flex justify-center">
                    <DataTableColumnHeader column={column} title="Status" />
                </div>
            ),
            cell: ({ row }) => (
                <div className="text-center whitespace-nowrap">
                    <StatusBadge status={row.original.status} />
                </div>
            ),
        },
        {
            id: 'actions',
            headerName: 'Aksi',
            enableSorting: false,
            enableHiding: false,
            header: () => <div>Aksi</div>,
            cell: ({ row }) => {
                const ticket = row.original;

                return (
                    <div className="flex items-center gap-1.5">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => openDetail(ticket.id)}
                            title="Detail"
                            aria-label="Detail"
                        >
                            <Eye className="h-4 w-4" aria-hidden="true" />
                            Detail
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            size="sm"
                            onClick={() => handleDelete(ticket)}
                            title="Hapus"
                        >
                            <Trash2 className="h-4 w-4" aria-hidden="true" />
                            Hapus
                        </Button>
                    </div>
                );
            },
        },
    ];

    return (
        <AdminLayout>
            <Head title="Tiket Admin" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Tiket</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {tickets?.total ? `${formatInteger(tickets.total)} tiket ditemukan.` : 'Kelola tiket pengguna.'}
                    </p>
                </div>


                <Card>
                    <CardHeader>
                        <CardTitle>Filter Tiket</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid w-48 gap-2">
                                <Label htmlFor="ticket-status">Status</Label>
                                <select id="ticket-status" name="status" defaultValue={filters.status ?? ''} className={SELECT_CLASS}>
                                    <option value="">Semua status</option>
                                    {statuses.map((status) => (
                                        <option key={status} value={status}>
                                            {status}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid w-64 gap-2">
                                <Label htmlFor="ticket-search">Cari (ID / username / subjek)</Label>
                                <Input
                                    id="ticket-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Kata kunci"
                                    autoComplete="off"
                                />
                            </div>
                            <Button type="submit" size="sm">
                                <Filter className="h-4 w-4" aria-hidden="true" />
                                Filter
                            </Button>
                            <Button type="button" variant="outline" size="sm" asChild>
                                <Link href="/admin/ticket">
                                    <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                    Reset
                                </Link>
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Tiket</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <DataTable
                            columns={columns}
                            tableData={tickets}
                            isLoading={loading}
                            emptyText="Belum ada tiket."
                            showSearch={false}
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            card={false}
                            storageKey="table_admin_tickets_index"
                        />
                    </CardContent>
                </Card>
            </div>

            <Dialog open={detailOpen} onOpenChange={handleDetailOpenChange}>
                <DialogContent className="max-w-3xl sm:max-w-3xl max-h-[90vh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>Detail Tiket #{detailId}</DialogTitle>
                        <DialogDescription className="sr-only">Rincian data tiket #{detailId}.</DialogDescription>
                    </DialogHeader>

                    {detailLoading ? (
                        <p className="text-sm text-muted-foreground">Memuat detail...</p>
                    ) : detailError ? (
                        <Alert variant="destructive">{detailError}</Alert>
                    ) : detail?.ticket ? (
                        <TicketDetailContent
                            key={detail.ticket.id}
                            ticket={detail.ticket}
                            replies={detail.replies ?? []}
                            statuses={detail.statuses ?? []}
                            inDialog
                        />
                    ) : null}
                </DialogContent>
            </Dialog>
        </AdminLayout>
    );
}
