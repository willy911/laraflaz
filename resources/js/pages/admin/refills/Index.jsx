import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { Eye, Filter, RotateCcw, Trash2 } from 'lucide-react';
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
import { formatInteger } from '../../../lib/utils.js';
import { RefillDetailContent } from './Show.jsx';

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

function Pagination({ links }) {
    if (!links || links.length === 0) {
        return null;
    }

    return (
        <nav className="flex flex-wrap items-center gap-1.5" aria-label="Pagination refill">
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

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export default function RefillIndex({ refills, filters = {}, statuses = [], filter_statuses = [] }) {
    const confirm = useConfirm();
    const rows = refills?.data ?? [];
    const links = refills?.links ?? [];
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    const [detailOpen, setDetailOpen] = useState(false);
    const [detailId, setDetailId] = useState(null);
    const [detail, setDetail] = useState(null);
    const [detailLoading, setDetailLoading] = useState(false);
    const [detailError, setDetailError] = useState(null);

    const handleDelete = (refill) => {
        confirm({
            title: 'Hapus Refill',
            description: `Hapus refill #${refill.id}?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`/admin/refill/${refill.id}`, { preserveScroll: true });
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
            const response = await fetch(`/admin/refill/${id}`, {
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
            <Head title="Refill Admin" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Refill</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {refills?.total ? `${formatInteger(refills.total)} refill ditemukan.` : 'Kelola permintaan refill order pengguna.'}
                    </p>
                </div>


                <div className="flex flex-wrap gap-2">
                    <Button asChild variant={!filters.status ? 'default' : 'outline'} size="sm">
                        <Link href="/admin/refill" preserveScroll>
                            Semua
                        </Link>
                    </Button>
                    {filter_statuses.map((status) => (
                        <Button key={status} asChild variant={filters.status === status ? 'default' : 'outline'} size="sm">
                            <Link href={`/admin/refill?status=${encodeURIComponent(status)}`} preserveScroll>
                                {status}
                            </Link>
                        </Button>
                    ))}
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Refill</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="refill-status">Status</Label>
                                <select id="refill-status" name="status" defaultValue={filters.status ?? ''} className={SELECT_CLASS}>
                                    <option value="">Semua status</option>
                                    {statuses.map((status) => (
                                        <option key={status} value={status}>
                                            {status}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid w-40 gap-2">
                                <Label htmlFor="refill-user-id">ID User</Label>
                                <Input
                                    id="refill-user-id"
                                    name="user_id"
                                    type="text"
                                    inputMode="numeric"
                                    defaultValue={filters.user_id ?? ''}
                                    placeholder="Contoh: 12"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-40 gap-2">
                                <Label htmlFor="refill-api-id">ID API</Label>
                                <Input
                                    id="refill-api-id"
                                    name="api_id"
                                    type="text"
                                    inputMode="numeric"
                                    defaultValue={filters.api_id ?? ''}
                                    placeholder="Contoh: 3"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-52 gap-2">
                                <Label htmlFor="refill-service">Layanan</Label>
                                <Input
                                    id="refill-service"
                                    name="service"
                                    type="text"
                                    defaultValue={filters.service ?? ''}
                                    placeholder="Nama layanan"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-56 gap-2">
                                <Label htmlFor="refill-search">Cari (ID / order / target)</Label>
                                <Input
                                    id="refill-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Kata kunci"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="refill-date-from">Dari tanggal</Label>
                                <Input id="refill-date-from" name="date_from" type="date" defaultValue={filters.date_from ?? ''} />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="refill-date-to">Sampai tanggal</Label>
                                <Input id="refill-date-to" name="date_to" type="date" defaultValue={filters.date_to ?? ''} />
                            </div>
                            <Button type="submit" size="sm">
                                <Filter className="h-4 w-4" aria-hidden="true" />
                                Filter
                            </Button>
                            <Button type="button" variant="outline" size="sm" asChild>
                                <Link href="/admin/refill">
                                    <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                    Reset
                                </Link>
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Refill</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <TableLoadingOverlay loading={loading}>
                            <Table className="min-w-[960px]">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>ID Refill</TableHead>
                                        <TableHead>ID Order</TableHead>
                                        <TableHead>Provider</TableHead>
                                        <TableHead>Pengguna</TableHead>
                                        <TableHead>Layanan</TableHead>
                                        <TableHead>Target</TableHead>
                                        <TableHead className="text-center">Status</TableHead>
                                        <TableHead>Aksi</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {rows.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan="8" className="h-24 text-center text-muted-foreground">
                                                Belum ada refill.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        rows.map((refill) => (
                                            <TableRow key={refill.id} className="align-top">
                                                <TableCell className="whitespace-nowrap font-medium">{refill.id}</TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">{displayValue(refill.order_id)}</TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">{displayValue(refill.api_name)}</TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">
                                                    {refill.username ?? refill.user_name ?? (refill.user_id ? `#${refill.user_id}` : '-')}
                                                </TableCell>
                                                <TableCell className="text-muted-foreground">{displayValue(refill.service)}</TableCell>
                                                <TableCell className="max-w-xs break-all text-muted-foreground">{displayValue(refill.target)}</TableCell>
                                                <TableCell className="whitespace-nowrap text-center">
                                                    <StatusBadge status={refill.status} />
                                                </TableCell>
                                                <TableCell>
                                                    <div className="flex items-center gap-1.5">
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() => openDetail(refill.id)}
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
                                                            onClick={() => handleDelete(refill)}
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
                                {refills?.total !== undefined && (
                                    <span className="text-sm text-muted-foreground">Total data: {formatInteger(refills.total)}</span>
                                )}
                            </div>
                        </TableLoadingOverlay>
                    </CardContent>
                </Card>
            </div>

            <Dialog open={detailOpen} onOpenChange={handleDetailOpenChange}>
                <DialogContent className="max-w-3xl sm:max-w-3xl max-h-[90vh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>Detail Refill #{detailId}</DialogTitle>
                        <DialogDescription className="sr-only">Rincian data refill #{detailId}.</DialogDescription>
                    </DialogHeader>

                    {detailLoading ? (
                        <p className="text-sm text-muted-foreground">Memuat detail...</p>
                    ) : detailError ? (
                        <Alert variant="destructive">{detailError}</Alert>
                    ) : detail?.refill ? (
                        <RefillDetailContent
                            key={detail.refill.id}
                            refill={detail.refill}
                            statuses={detail.statuses ?? []}
                            inDialog
                        />
                    ) : null}
                </DialogContent>
            </Dialog>
        </AdminLayout>
    );
}
