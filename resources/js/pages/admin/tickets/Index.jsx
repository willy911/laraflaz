import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { Eye, Filter, Mail, RotateCcw, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../../components/ui/dialog.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import TableLoadingOverlay from '../../../components/table-loading-overlay.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import { formatDateTime, formatInteger } from '../../../lib/utils.js';
import { TicketDetailContent } from './Show.jsx';

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

function paginationLabel(label) {
    return String(label ?? '')
        .replace(/&laquo;/g, '«')
        .replace(/&raquo;/g, '»');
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

function Pagination({ links }) {
    if (!links || links.length === 0) {
        return null;
    }

    return (
        <nav className="flex flex-wrap items-center gap-1.5" aria-label="Pagination tiket">
            {links.map((link, index) =>
                link.url ? (
                    <Button key={`${index}-${link.label}`} asChild variant={link.active ? 'default' : 'outline'} size="sm">
                        <Link href={link.url} aria-current={link.active ? 'page' : undefined} preserveScroll>
                            {paginationLabel(link.label)}
                        </Link>
                    </Button>
                ) : (
                    <Button key={`${index}-${link.label}`} type="button" variant="outline" size="sm" disabled>
                        {paginationLabel(link.label)}
                    </Button>
                ),
            )}
        </nav>
    );
}

// Select native bergaya shadcn: form filter GET harus tetap mengirim field
// `status`/`search`, termasuk opsi kosong "Semua status".
const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export default function TicketIndex({ tickets, filters = {}, statuses = [] }) {
    const confirm = useConfirm();
    const rows = tickets?.data ?? [];
    const links = tickets?.links ?? [];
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
                        <TableLoadingOverlay loading={loading}>
                            <Table className="min-w-[920px]">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>ID</TableHead>
                                        <TableHead>Tanggal/Waktu Dibuat</TableHead>
                                        <TableHead>Pembaharuan Terakhir</TableHead>
                                        <TableHead>Pengguna</TableHead>
                                        <TableHead>Tipe</TableHead>
                                        <TableHead>Subjek</TableHead>
                                        <TableHead className="text-center">Status</TableHead>
                                        <TableHead>Aksi</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {rows.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan="8" className="h-24 text-center text-muted-foreground">
                                                Belum ada tiket.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        rows.map((ticket) => (
                                            <TableRow key={ticket.id} className="align-top">
                                                <TableCell className="font-medium whitespace-nowrap">{ticket.id}</TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">{formatDateTime(ticket.created_at)}</TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">{formatDateTime(ticket.updated_at)}</TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">
                                                    {ticket.username ?? (ticket.user_id ? `#${ticket.user_id}` : '-')}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    <TypeBadge type={ticket.type} />
                                                </TableCell>
                                                <TableCell className="text-muted-foreground">
                                                    {Number(ticket.is_read_admin) === 0 && (
                                                        <Mail className="mr-1 inline h-4 w-4 text-amber-500" aria-hidden="true" />
                                                    )}
                                                    {displayValue(ticket.subject)}
                                                </TableCell>
                                                <TableCell className="text-center whitespace-nowrap">
                                                    <StatusBadge status={ticket.status} />
                                                </TableCell>
                                                <TableCell>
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
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>

                            <div className="flex flex-wrap items-center justify-between gap-3 pt-4">
                                <Pagination links={links} />
                                {tickets?.total !== undefined && (
                                    <span className="text-sm text-muted-foreground">Total data: {formatInteger(tickets.total)}</span>
                                )}
                            </div>
                        </TableLoadingOverlay>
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
