import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { Eye, RotateCcw, Trash2 } from 'lucide-react';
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
import { formatInteger } from '../../../lib/utils.js';
import { RefillDetailContent } from './Show.jsx';

const DEFAULT_ROWS_OPTIONS = [10, 15, 25, 50, 100];

function filterValue(value) {
    return value === null || value === undefined ? '' : String(value);
}

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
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

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export default function RefillIndex({
    refills,
    filters = {},
    statuses = [],
    filter_statuses = [],
    rowsOptions = [],
}) {
    const confirm = useConfirm();
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    const resolvedRowsOptions = (Array.isArray(rowsOptions) && rowsOptions.length > 0
        ? rowsOptions
        : DEFAULT_ROWS_OPTIONS
    ).map(String);
    const selectedRowsPerPage = filterValue(filters.rows ?? '15');
    const rowsChoices = resolvedRowsOptions.includes(selectedRowsPerPage)
        ? resolvedRowsOptions
        : [...resolvedRowsOptions, selectedRowsPerPage];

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

    const columns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID Refill',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID Refill" />,
            cell: ({ row }) => <span className="whitespace-nowrap font-medium">{row.original.id}</span>,
            width: '90px',
        },
        {
            id: 'order_id',
            accessorKey: 'order_id',
            headerName: 'ID Order',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID Order" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">{displayValue(row.original.order_id)}</span>
            ),
        },
        {
            id: 'api_name',
            accessorKey: 'api_name',
            headerName: 'Provider',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Provider" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">{displayValue(row.original.api_name)}</span>
            ),
        },
        {
            id: 'username',
            accessorKey: 'username',
            headerName: 'Pengguna',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Pengguna" />,
            cell: ({ row }) => {
                const refill = row.original;

                return (
                    <span className="whitespace-nowrap text-muted-foreground">
                        {refill.username ?? refill.user_name ?? (refill.user_id ? `#${refill.user_id}` : '-')}
                    </span>
                );
            },
        },
        {
            id: 'service',
            accessorKey: 'service',
            headerName: 'Layanan',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Layanan" />,
            cell: ({ row }) => <span className="text-muted-foreground">{displayValue(row.original.service)}</span>,
        },
        {
            id: 'target',
            accessorKey: 'target',
            headerName: 'Target',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Target" />,
            cell: ({ row }) => (
                <span className="block max-w-xs break-all text-muted-foreground">
                    {displayValue(row.original.target)}
                </span>
            ),
        },
        {
            id: 'status',
            accessorKey: 'status',
            headerName: 'Status',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Status" className="justify-center" />,
            cell: ({ row }) => (
                <div className="whitespace-nowrap text-center">
                    <StatusBadge status={row.original.status} />
                </div>
            ),
            width: '120px',
        },
        {
            id: 'actions',
            headerName: 'Aksi',
            enableSorting: false,
            enableHiding: false,
            header: () => <div>Aksi</div>,
            cell: ({ row }) => {
                const refill = row.original;

                return (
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
                );
            },
            width: '200px',
        },
    ];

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
                            <div className="grid min-w-52 flex-1 gap-2">
                                <Label htmlFor="refill-search">Cari refill</Label>
                                <Input
                                    id="refill-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filterValue(filters.search)}
                                    placeholder="Cari ID refill, ID order, target, atau layanan…"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="refill-status">Status</Label>
                                <select
                                    id="refill-status"
                                    name="status"
                                    defaultValue={filterValue(filters.status)}
                                    className={SELECT_CLASS}
                                >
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
                                    defaultValue={filterValue(filters.user_id)}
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
                                    defaultValue={filterValue(filters.api_id)}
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
                                    defaultValue={filterValue(filters.service)}
                                    placeholder="Nama layanan"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="refill-date-from">Dari tanggal</Label>
                                <Input
                                    id="refill-date-from"
                                    name="date_from"
                                    type="date"
                                    defaultValue={filterValue(filters.date_from)}
                                />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="refill-date-to">Sampai tanggal</Label>
                                <Input
                                    id="refill-date-to"
                                    name="date_to"
                                    type="date"
                                    defaultValue={filterValue(filters.date_to)}
                                />
                            </div>
                            <div className="grid w-32 shrink-0 gap-2">
                                <Label htmlFor="refill-rows">Baris</Label>
                                <select id="refill-rows" name="rows" defaultValue={selectedRowsPerPage} className={SELECT_CLASS}>
                                    {rowsChoices.map((option) => (
                                        <option key={option} value={option}>
                                            {option}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="flex items-center gap-2">
                                <Button type="submit">Filter</Button>
                                <Button variant="outline" asChild>
                                    <Link href="/admin/refill">
                                        <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                        Reset
                                    </Link>
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Refill</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <DataTable
                            columns={columns}
                            tableData={refills}
                            isLoading={loading}
                            emptyText="Belum ada refill."
                            showSearch={false}
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            card={false}
                            storageKey="table_admin_refills_index"
                        />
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
