import { Link, router, usePage } from '@inertiajs/react';
import { Pencil, Plus, RotateCcw, Search, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';

function flashMessage(value) {
    if (typeof value === 'string') {
        return value;
    }

    return value?.msg ?? value?.message ?? null;
}

function formatNumber(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    const amount = Number(value);

    return Number.isNaN(amount) ? '-' : new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(amount);
}

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

export default function ApiStatusIndex({ items, filters = {} }) {
    const page = usePage();
    const basePath = (page.url ?? '/admin/api-status').split('?')[0];
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ action: basePath });
    const confirm = useConfirm();

    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    const destroy = (item) => {
        confirm({
            title: 'Hapus Mapping API Status',
            description: `Hapus mapping #${item.id} (${item.api_name ?? ''})? Parameter request-nya juga ikut terhapus.`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`${basePath}/${item.id}`, { preserveScroll: true });
            },
        });
    };

    const columns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => displayValue(row.original.id),
            width: '70px',
        },
        {
            id: 'api_name',
            accessorKey: 'api_name',
            headerName: 'Nama API',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Nama API" />,
            cell: ({ row }) => <span className="font-medium text-foreground">{displayValue(row.original.api_name)}</span>,
        },
        {
            id: 'end_point',
            accessorKey: 'end_point',
            headerName: 'Endpoint',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Endpoint" />,
            cell: ({ row }) => <span className="block max-w-xs truncate">{displayValue(row.original.end_point)}</span>,
        },
        {
            id: 'method',
            accessorKey: 'method',
            headerName: 'Method',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Method" />,
            cell: ({ row }) => (
                <Badge variant="outline" className="font-mono uppercase">
                    {displayValue(row.original.method)}
                </Badge>
            ),
        },
        {
            id: 'status_key',
            accessorKey: 'status_key',
            headerName: 'Status Key',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Status Key" />,
            cell: ({ row }) => displayValue(row.original.status_key),
        },
        {
            id: 'start_count_key',
            accessorKey: 'start_count_key',
            headerName: 'Start Count Key',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Start Count Key" />,
            cell: ({ row }) => displayValue(row.original.start_count_key),
        },
        {
            id: 'remains_key',
            accessorKey: 'remains_key',
            headerName: 'Remains Key',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Remains Key" />,
            cell: ({ row }) => displayValue(row.original.remains_key),
        },
        {
            id: 'params_count',
            accessorKey: 'params_count',
            headerName: 'Parameter',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Parameter" />,
            cell: ({ row }) => <Badge variant="secondary">{formatNumber(row.original.params_count)}</Badge>,
        },
        {
            id: 'actions',
            headerName: 'Aksi',
            enableSorting: false,
            enableHiding: false,
            header: () => <div className="text-center">Aksi</div>,
            cell: ({ row }) => {
                const item = row.original;

                return (
                    <div className="flex items-center justify-center gap-1.5">
                        <Button variant="outline" size="icon" asChild>
                            <Link href={`${basePath}/${item.id}/edit`} title="Edit" aria-label="Edit">
                                <Pencil className="h-4 w-4" aria-hidden="true" />
                            </Link>
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            size="icon"
                            onClick={() => destroy(item)}
                            title="Hapus"
                            aria-label="Hapus"
                        >
                            <Trash2 className="h-4 w-4" aria-hidden="true" />
                        </Button>
                    </div>
                );
            },
            width: '110px',
        },
    ];

    return (
        <AdminLayout title="API Status" breadcrumbs={[{ label: 'API Status', href: basePath }]}>
            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">API Status</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {items?.total ? `${formatNumber(items.total)} mapping ditemukan.` : 'Kelola mapping endpoint upstream per provider.'}
                        </p>
                    </div>
                    <Button asChild>
                        <Link href={`${basePath}/create`}>
                            <Plus className="h-4 w-4" aria-hidden="true" />
                            Tambah API Status
                        </Link>
                    </Button>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Mapping</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid min-w-52 flex-1 gap-2">
                                <Label htmlFor="mapping-search">Cari ID, Nama API, atau Endpoint</Label>
                                <Input
                                    id="mapping-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Ketik kata kunci…"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="flex items-center gap-2">
                                <Button type="submit">
                                    <Search className="h-4 w-4" aria-hidden="true" />
                                    Filter
                                </Button>
                                <Button variant="outline" asChild>
                                    <Link href={basePath}>
                                        <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                        Reset
                                    </Link>
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>

                <DataTable
                    title="Daftar Mapping API Status"
                    columns={columns}
                    tableData={items}
                    isLoading={loading}
                    emptyText="Belum ada mapping API Status."
                    showSearch={false}
                    showFilterToggle={false}
                    showRowsPerPage={false}
                    storageKey="table_api_status_index"
                />
            </div>
        </AdminLayout>
    );
}
