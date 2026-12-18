import { useRef, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { Eye, Filter, RotateCcw } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../../components/ui/dialog.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import TableLoadingOverlay from '../../../components/table-loading-overlay.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import { formatInteger } from '../../../lib/utils.js';
import { ChildPanelDetailContent } from './Show.jsx';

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

function Pagination({ links }) {
    if (!links || links.length === 0) {
        return null;
    }

    return (
        <nav className="flex flex-wrap items-center gap-1.5" aria-label="Pagination childpanel">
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

export default function ChildPanelIndex({ childpanels, filters = {}, statuses = [], statusColors = {} }) {
    const rows = childpanels?.data ?? [];
    const links = childpanels?.links ?? [];

    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    const [detailOpen, setDetailOpen] = useState(false);
    const [detailLoading, setDetailLoading] = useState(false);
    const [detailError, setDetailError] = useState(null);
    const [detailData, setDetailData] = useState(null);
    const [detailId, setDetailId] = useState(null);
    const detailRequestRef = useRef(0);

    const closeDetail = () => {
        detailRequestRef.current += 1;
        setDetailOpen(false);
        setDetailLoading(false);
        setDetailError(null);
        setDetailData(null);
        setDetailId(null);
    };

    const openDetail = async (id) => {
        const requestId = detailRequestRef.current + 1;
        detailRequestRef.current = requestId;
        setDetailId(id);
        setDetailOpen(true);
        setDetailLoading(true);
        setDetailError(null);
        setDetailData(null);

        try {
            const res = await fetch(`/admin/childpanel/${id}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });

            if (!res.ok) {
                throw new Error('Gagal memuat detail.');
            }

            const data = await res.json();

            if (detailRequestRef.current !== requestId) {
                return;
            }

            setDetailData(data);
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

    const handleStatusChange = (row, nextStatus) => {
        if (!nextStatus || nextStatus === row.status) {
            return;
        }

        router.post(`/admin/childpanel/${row.id}/status`, { status: nextStatus }, { preserveScroll: true });
    };

    return (
        <AdminLayout>
            <Head title="Manage Childpanel" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Manage Childpanel</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {childpanels?.total ? `${formatInteger(childpanels.total)} childpanel ditemukan.` : 'Kelola childpanel pengguna.'}
                    </p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Childpanel</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid w-48 gap-2">
                                <Label htmlFor="childpanel-status">Status</Label>
                                <select id="childpanel-status" name="status" defaultValue={filters.status ?? ''} className={SELECT_CLASS}>
                                    <option value="">Semua status</option>
                                    {statuses.map((status) => (
                                        <option key={status} value={status}>
                                            {status}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid w-64 gap-2">
                                <Label htmlFor="childpanel-search">Cari (ID / domain / username)</Label>
                                <Input
                                    id="childpanel-search"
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
                                <Link href="/admin/childpanel">
                                    <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                    Reset
                                </Link>
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <p className="text-sm text-muted-foreground">
                    Perubahan status hanya dapat dilakukan oleh admin level <span className="font-semibold text-foreground">owner</span>.
                </p>

                <Card>
                    <CardHeader>
                        <CardTitle>List Childpanel</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <TableLoadingOverlay loading={loading}>
                            <Table className="min-w-[760px]">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>ID</TableHead>
                                        <TableHead>Domain</TableHead>
                                        <TableHead>Username Admin</TableHead>
                                        <TableHead>Status</TableHead>
                                        <TableHead>Aksi</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {rows.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan="5" className="h-24 text-center text-muted-foreground">
                                                Belum ada data childpanel.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        rows.map((row) => (
                                            <TableRow key={row.id} className="align-top">
                                                <TableCell className="whitespace-nowrap font-medium">{row.id}</TableCell>
                                                <TableCell className="text-muted-foreground">{displayValue(row.domain)}</TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">
                                                    {displayValue(row.child_username)}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    <div className="flex items-center gap-2">
                                                        <StatusBadge status={row.status} color={statusColors[row.status]} />
                                                        <select
                                                            aria-label={`Ubah status childpanel ${row.id}`}
                                                            defaultValue={row.status}
                                                            onChange={(event) => handleStatusChange(row, event.target.value)}
                                                            className="h-8 rounded-md border border-input bg-transparent px-2 py-1 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30"
                                                        >
                                                            {statuses.map((status) => (
                                                                <option key={status} value={status}>
                                                                    {status}
                                                                </option>
                                                            ))}
                                                        </select>
                                                    </div>
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() => openDetail(row.id)}
                                                        title="Detail"
                                                        aria-label="Detail"
                                                    >
                                                        <Eye className="h-4 w-4" aria-hidden="true" />
                                                        Detail
                                                    </Button>
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>

                            <div className="flex flex-wrap items-center justify-between gap-3 pt-4">
                                <Pagination links={links} />
                                {childpanels?.total !== undefined && (
                                    <span className="text-sm text-muted-foreground">Total data: {formatInteger(childpanels.total)}</span>
                                )}
                            </div>
                        </TableLoadingOverlay>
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
                <DialogContent className="max-w-3xl sm:max-w-3xl max-h-[90vh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>Detail Child Panel #{detailId ?? ''}</DialogTitle>
                        <DialogDescription className="sr-only">Informasi detail childpanel.</DialogDescription>
                    </DialogHeader>
                    {detailLoading ? (
                        <p className="py-6 text-center text-sm text-muted-foreground">Memuat detail...</p>
                    ) : detailError ? (
                        <Alert variant="destructive">{detailError}</Alert>
                    ) : detailData ? (
                        <ChildPanelDetailContent
                            childpanel={detailData.childpanel}
                            statuses={detailData.statuses ?? []}
                            statusColors={detailData.statusColors ?? {}}
                            inDialog
                        />
                    ) : null}
                </DialogContent>
            </Dialog>
        </AdminLayout>
    );
}
