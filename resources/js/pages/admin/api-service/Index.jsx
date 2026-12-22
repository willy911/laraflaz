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

export default function ApiServiceIndex({ items, filters = {} }) {
    const page = usePage();
    const basePath = (page.url ?? '/admin/api-service').split('?')[0];
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ action: basePath });
    const confirm = useConfirm();

    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    const destroy = (item) => {
        confirm({
            title: 'Hapus Mapping API Layanan',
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
            id: 'data_service_key',
            accessorKey: 'data_service_key',
            headerName: 'Response Data Service',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Response Data Service" />,
            cell: ({ row }) => displayValue(row.original.data_service_key),
        },
        {
            id: 'service_id_key',
            accessorKey: 'service_id_key',
            headerName: 'Response ID Service',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Response ID Service" />,
            cell: ({ row }) => displayValue(row.original.service_id_key),
        },
        {
            id: 'category_key',
            accessorKey: 'category_key',
            headerName: 'Response Category Service',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Response Category Service" />,
            cell: ({ row }) => displayValue(row.original.category_key),
        },
        {
            id: 'service_name_key',
            accessorKey: 'service_name_key',
            headerName: 'Response Nama Service',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Response Nama Service" />,
            cell: ({ row }) => displayValue(row.original.service_name_key),
        },
        {
            id: 'service_type_key',
            accessorKey: 'service_type_key',
            headerName: 'Response Type Service',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Response Type Service" />,
            cell: ({ row }) => displayValue(row.original.service_type_key),
        },
        {
            id: 'description_key',
            accessorKey: 'description_key',
            headerName: 'Response Description Service',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Response Description Service" />,
            cell: ({ row }) => displayValue(row.original.description_key),
        },
        {
            id: 'min_key',
            accessorKey: 'min_key',
            headerName: 'Response Min Service',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Response Min Service" />,
            cell: ({ row }) => displayValue(row.original.min_key),
        },
        {
            id: 'max_key',
            accessorKey: 'max_key',
            headerName: 'Response Max Service',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Response Max Service" />,
            cell: ({ row }) => displayValue(row.original.max_key),
        },
        {
            id: 'price_key',
            accessorKey: 'price_key',
            headerName: 'Response Price Service',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Response Price Service" />,
            cell: ({ row }) => displayValue(row.original.price_key),
        },
        {
            id: 'refill_key',
            accessorKey: 'refill_key',
            headerName: 'Response Refill',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Response Refill" />,
            cell: ({ row }) => displayValue(row.original.refill_key),
        },
        {
            id: 'cancel_key',
            accessorKey: 'cancel_key',
            headerName: 'Response Cancel',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Response Cancel" />,
            cell: ({ row }) => displayValue(row.original.cancel_key),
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
        <AdminLayout title="API Layanan" breadcrumbs={[{ label: 'API Layanan', href: basePath }]}>
            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">API Layanan</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {items?.total ? `${formatNumber(items.total)} mapping ditemukan.` : 'Kelola mapping endpoint upstream per provider.'}
                        </p>
                    </div>
                    <Button asChild>
                        <Link href={`${basePath}/create`}>
                            <Plus className="h-4 w-4" aria-hidden="true" />
                            Tambah API Layanan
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
                    title="Daftar Mapping API Layanan"
                    columns={columns}
                    tableData={items}
                    isLoading={loading}
                    emptyText="Belum ada mapping API Layanan."
                    showSearch={false}
                    showFilterToggle={false}
                    showRowsPerPage={false}
                    storageKey="table_api_service_index"
                />
            </div>
        </AdminLayout>
    );
}
