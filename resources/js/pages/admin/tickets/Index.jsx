import { useEffect, useRef, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { ChevronDown, Eye, Filter, Loader2, Mail, MessageSquareText, RotateCcw, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Checkbox } from '../../../components/ui/checkbox.jsx';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../../components/ui/dialog.jsx';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '../../../components/ui/dropdown-menu.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import { csrfHeaders } from '../../../lib/csrf.js';
import { formatDateTime, formatInteger } from '../../../lib/utils.js';
import { TicketReplyContent } from './Reply.jsx';
import { TicketDetailContent } from './Show.jsx';

function firstValidationError(payload) {
    if (!payload || typeof payload !== 'object' || !payload.errors || typeof payload.errors !== 'object') {
        return '';
    }

    const first = Object.values(payload.errors).find((value) => typeof value === 'string' && value !== '');

    return typeof first === 'string' ? first : '';
}

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

// Mapping status_ticket (Lib.php CI) ke variant Button token tema.
const STATUS_BUTTON_VARIANTS = {
    Waiting: 'warning',
    'User Reply': 'info',
    Responded: 'success',
    Closed: 'destructive',
};

function statusButtonVariant(status) {
    return STATUS_BUTTON_VARIANTS[status] ?? 'secondary';
}

// Dropdown status inline di kolom Status: seluruh status dari prop `statuses`
// dapat dipilih, status saat ini disabled, selama update tampil Loader2.
function StatusDropdown({ ticket, statuses = [], updating = false, onSelect }) {
    const statusText = displayValue(ticket.status);
    const statusIcon = updating ? (
        <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
    ) : (
        <ChevronDown className="h-4 w-4" aria-hidden="true" />
    );

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    type="button"
                    variant={statusButtonVariant(ticket.status)}
                    size="sm"
                    disabled={updating}
                    title={updating ? 'Menyimpan status tiket...' : `Ubah status tiket #${ticket.id}`}
                    aria-label={`Ubah status tiket #${ticket.id}, status saat ini ${statusText}`}
                >
                    <span>{statusText}</span>
                    {statusIcon}
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="min-w-40">
                {statuses.map((status) => (
                    <DropdownMenuItem
                        key={status}
                        disabled={updating || status === ticket.status}
                        onSelect={() => onSelect(ticket, status)}
                    >
                        {status}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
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

const DIALOG_CONTENT_CLASS = 'max-w-3xl sm:max-w-3xl max-h-[90vh] overflow-y-auto';

export default function TicketIndex({ tickets, filters = {}, statuses = [] }) {
    const confirm = useConfirm();
    const { formRef, loading, onSubmit, onChange, submitNow } = useLiveFilterForm({ debounce: 200 });

    const [statusUpdatingId, setStatusUpdatingId] = useState(null);

    const ticketRows = tickets?.data ?? [];
    const [selectedIds, setSelectedIds] = useState([]);
    const [bulkDeleting, setBulkDeleting] = useState(false);

    // Pilihan hanya berlaku untuk data halaman yang sedang tampil.
    useEffect(() => {
        setSelectedIds([]);
    }, [tickets]);

    const rowSelection = Object.fromEntries(selectedIds.map((id) => [String(id), true]));

    const handleRowSelectionChange = (selection) => {
        const nextIds = Object.keys(selection ?? {})
            .filter((key) => selection[key])
            .map((key) => (/^\d+$/.test(key) ? Number(key) : key));

        setSelectedIds(nextIds);
    };

    const handleBulkDelete = () => {
        if (bulkDeleting || selectedIds.length === 0) {
            return;
        }

        confirm({
            title: 'Hapus Tiket Terpilih',
            description: `Hapus ${selectedIds.length} tiket terpilih? Semua balasan tiket juga akan dihapus.`,
            confirmLabel: 'Hapus Terpilih',
            confirmVariant: 'destructive',
            onConfirm: async () => {
                setBulkDeleting(true);

                try {
                    let response;

                    try {
                        response = await fetch('/admin/ticket/bulk-delete', {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: {
                                Accept: 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                                'Content-Type': 'application/json',
                                ...csrfHeaders(),
                            },
                            body: JSON.stringify({ ids: selectedIds }),
                        });
                    } catch {
                        toast.error('Gagal!', { description: 'Gagal menghapus tiket terpilih.' });

                        return;
                    }

                    let payload = null;

                    try {
                        payload = await response.json();
                    } catch {
                        payload = null;
                    }

                    if (response.ok && payload?.status !== false) {
                        toast.success('Berhasil!', {
                            description: payload?.message || `${selectedIds.length} tiket berhasil dihapus.`,
                        });
                        setSelectedIds([]);
                        submitNow();

                        return;
                    }

                    toast.error('Gagal!', {
                        description:
                            payload?.message || firstValidationError(payload) || 'Gagal menghapus tiket terpilih.',
                    });
                } finally {
                    setBulkDeleting(false);
                }
            },
        });
    };

    // Modal Detail: hanya GET /admin/ticket/{id} -> { ticket }.
    const [detailOpen, setDetailOpen] = useState(false);
    const [detailId, setDetailId] = useState(null);
    const [detail, setDetail] = useState(null);
    const [detailLoading, setDetailLoading] = useState(false);
    const [detailError, setDetailError] = useState(null);
    const detailRequestRef = useRef(0);

    // Modal Balas: hanya GET /admin/ticket/{id}/reply -> { ticket, replies }.
    const [replyOpen, setReplyOpen] = useState(false);
    const [replyId, setReplyId] = useState(null);
    const [replyData, setReplyData] = useState(null);
    const [replyLoading, setReplyLoading] = useState(false);
    const [replyError, setReplyError] = useState(null);
    const replyRequestRef = useRef(0);
    const activeReplyIdRef = useRef(null);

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

    const handleStatusChange = async (ticket, nextStatus) => {
        if (!ticket || ticket.status === nextStatus) {
            return;
        }

        const id = String(ticket.id);
        setStatusUpdatingId(id);

        try {
            let response;

            try {
                response = await fetch(`/admin/ticket/${ticket.id}/status`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'Content-Type': 'application/json',
                        ...csrfHeaders(),
                    },
                    body: JSON.stringify({ status: nextStatus }),
                });
            } catch {
                toast.error('Gagal!', { description: 'Gagal mengubah status tiket.' });

                return;
            }

            let payload = null;

            try {
                payload = await response.json();
            } catch {
                payload = null;
            }

            if (response.ok && payload?.status !== false) {
                toast.success('Berhasil!', {
                    description: payload?.message || 'Status tiket berhasil diubah.',
                });
                submitNow();

                return;
            }

            toast.error('Gagal!', {
                description: payload?.message || firstValidationError(payload) || 'Gagal mengubah status tiket.',
            });
        } finally {
            setStatusUpdatingId((current) => (current === id ? null : current));
        }
    };

    const openDetail = async (id) => {
        const requestId = detailRequestRef.current + 1;
        detailRequestRef.current = requestId;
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

            if (detailRequestRef.current !== requestId) {
                return;
            }

            setDetail(payload);
        } catch {
            if (detailRequestRef.current !== requestId) {
                return;
            }

            setDetailError('Gagal memuat detail.');
        } finally {
            if (detailRequestRef.current === requestId) {
                setDetailLoading(false);
            }
        }
    };

    const closeDetail = () => {
        detailRequestRef.current += 1;
        setDetailOpen(false);
        setDetailId(null);
        setDetail(null);
        setDetailError(null);
        setDetailLoading(false);
    };

    const loadReply = async (id, { silent = false } = {}) => {
        const requestId = replyRequestRef.current + 1;
        replyRequestRef.current = requestId;

        if (!silent) {
            activeReplyIdRef.current = id;
            setReplyId(id);
            setReplyData(null);
            setReplyError(null);
            setReplyLoading(true);
            setReplyOpen(true);
        }

        try {
            const response = await fetch(`/admin/ticket/${id}/reply`, {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error('Gagal memuat percakapan.');
            }

            const payload = await response.json();

            if (replyRequestRef.current !== requestId) {
                return;
            }

            setReplyData({
                ticket: payload?.ticket ?? null,
                replies: Array.isArray(payload?.replies) ? payload.replies : [],
            });
            setReplyError(null);
        } catch {
            if (replyRequestRef.current !== requestId) {
                return;
            }

            if (silent) {
                toast.error('Gagal!', { description: 'Gagal memuat percakapan terbaru.' });
            } else {
                setReplyError('Gagal memuat percakapan.');
            }
        } finally {
            if (replyRequestRef.current === requestId) {
                setReplyLoading(false);
            }
        }
    };

    const openReply = (id) => {
        loadReply(id);
    };

    const reloadReply = (id, silent = true) => {
        if (id === null || id === undefined || activeReplyIdRef.current !== id) {
            return;
        }

        loadReply(id, { silent });
    };

    const closeReply = () => {
        replyRequestRef.current += 1;
        activeReplyIdRef.current = null;
        setReplyOpen(false);
        setReplyId(null);
        setReplyData(null);
        setReplyError(null);
        setReplyLoading(false);
    };

    const columns = [
        {
            id: 'select',
            header: ({ table }) => (
                <Checkbox
                    checked={
                        table.getIsAllPageRowsSelected()
                            ? true
                            : table.getIsSomePageRowsSelected()
                              ? 'indeterminate'
                              : false
                    }
                    onCheckedChange={(checked) => table.toggleAllPageRowsSelected(Boolean(checked))}
                    disabled={ticketRows.length === 0 || bulkDeleting}
                    aria-label="Pilih semua tiket di halaman ini"
                />
            ),
            cell: ({ row }) => (
                <Checkbox
                    checked={row.getIsSelected()}
                    onCheckedChange={(checked) => row.toggleSelected(Boolean(checked))}
                    disabled={bulkDeleting}
                    aria-label={`Pilih tiket #${row.original.id}`}
                />
            ),
            enableSorting: false,
            enableHiding: false,
            width: '40px',
        },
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
            cell: ({ row }) => {
                const ticket = row.original;

                return (
                    <div className="flex justify-center whitespace-nowrap">
                        <StatusDropdown
                            ticket={ticket}
                            statuses={statuses}
                            updating={statusUpdatingId === String(ticket.id)}
                            onSelect={handleStatusChange}
                        />
                    </div>
                );
            },
            width: '150px',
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
                            aria-label={`Detail tiket #${ticket.id}`}
                        >
                            <Eye className="h-4 w-4" aria-hidden="true" />
                            Detail
                        </Button>
                        <Button
                            type="button"
                            variant="info"
                            size="sm"
                            onClick={() => openReply(ticket.id)}
                            title="Balas / Chat"
                            aria-label={`Balas tiket #${ticket.id}`}
                        >
                            <MessageSquareText className="h-4 w-4" aria-hidden="true" />
                            Balas
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            size="sm"
                            onClick={() => handleDelete(ticket)}
                            title="Hapus"
                            aria-label={`Hapus tiket #${ticket.id}`}
                        >
                            <Trash2 className="h-4 w-4" aria-hidden="true" />
                            Hapus
                        </Button>
                    </div>
                );
            },
            width: '300px',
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
                            rowSelection={rowSelection}
                            onRowSelectionChange={handleRowSelectionChange}
                            additionalButton={
                                selectedIds.length > 0 ? (
                                    <div className="flex w-full flex-wrap items-center gap-2 rounded-md border bg-muted/40 px-3 py-2">
                                        <span className="mr-1 text-sm font-medium text-foreground">
                                            {selectedIds.length} tiket dipilih
                                        </span>
                                        <Button
                                            type="button"
                                            variant="destructive"
                                            size="sm"
                                            onClick={handleBulkDelete}
                                            disabled={bulkDeleting}
                                        >
                                            {bulkDeleting ? (
                                                <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                                            ) : (
                                                <Trash2 className="h-4 w-4" aria-hidden="true" />
                                            )}
                                            {bulkDeleting ? 'Menghapus...' : 'Hapus Terpilih'}
                                        </Button>
                                    </div>
                                ) : null
                            }
                        />
                    </CardContent>
                </Card>
            </div>

            <Dialog
                open={detailOpen}
                onOpenChange={(open) => {
                    if (open) {
                        setDetailOpen(true);
                    } else {
                        closeDetail();
                    }
                }}
            >
                <DialogContent className={DIALOG_CONTENT_CLASS}>
                    <DialogHeader>
                        <DialogTitle>Detail Tiket #{detailId ?? ''}</DialogTitle>
                        <DialogDescription className="sr-only">
                            Rincian data tiket #{detailId ?? ''}.
                        </DialogDescription>
                    </DialogHeader>

                    {detailLoading ? (
                        <p className="py-6 text-center text-sm text-muted-foreground">Memuat detail...</p>
                    ) : detailError ? (
                        <Alert variant="destructive">{detailError}</Alert>
                    ) : detail ? (
                        <TicketDetailContent
                            key={detail.ticket?.id ?? detailId}
                            ticket={detail.ticket}
                            inDialog
                        />
                    ) : null}
                </DialogContent>
            </Dialog>

            <Dialog
                open={replyOpen}
                onOpenChange={(open) => {
                    if (open) {
                        setReplyOpen(true);
                    } else {
                        closeReply();
                    }
                }}
            >
                <DialogContent className={DIALOG_CONTENT_CLASS}>
                    <DialogHeader>
                        <DialogTitle>Balas Tiket #{replyId ?? ''}</DialogTitle>
                        <DialogDescription className="sr-only">
                            Percakapan dan form balasan tiket #{replyId ?? ''}.
                        </DialogDescription>
                    </DialogHeader>

                    {replyLoading ? (
                        <p className="py-6 text-center text-sm text-muted-foreground">Memuat percakapan...</p>
                    ) : replyError ? (
                        <Alert variant="destructive">{replyError}</Alert>
                    ) : replyData ? (
                        <TicketReplyContent
                            key={replyId}
                            ticket={replyData.ticket}
                            replies={replyData.replies ?? []}
                            inDialog
                            onReplied={() => reloadReply(replyId, true)}
                        />
                    ) : null}
                </DialogContent>
            </Dialog>
        </AdminLayout>
    );
}
