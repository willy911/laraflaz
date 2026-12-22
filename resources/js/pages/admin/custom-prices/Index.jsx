import { Head, Link, router, usePage } from '@inertiajs/react';
import { Pencil, Plus, Search, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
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

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

function formatNumber(value) {
    return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(Number(value ?? 0));
}

export default function CustomPricesIndex({ customPrices, filters = {} }) {
    const page = usePage();
    const confirm = useConfirm();
    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    function destroy(item) {
        confirm({
            title: 'Hapus Harga Khusus',
            description: `Hapus harga khusus #${item.id} (${item.username} / ${item.service_name})?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`/admin/custom-prices/${item.id}`, { preserveScroll: true });
            },
        });
    }

    const columns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => <span className="font-medium">{row.original.id}</span>,
        },
        {
            id: 'username',
            accessorKey: 'username',
            headerName: 'Pengguna',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Pengguna" />,
            cell: ({ row }) => displayValue(row.original.username),
        },
        {
            id: 'service_name',
            accessorKey: 'service_name',
            headerName: 'Layanan',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Layanan" />,
            cell: ({ row }) => displayValue(row.original.service_name),
        },
        {
            id: 'api_price',
            accessorKey: 'api_price',
            headerName: 'Harga API',
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title="Harga API" className="w-full justify-end" />
            ),
            cell: ({ row }) => {
                const item = row.original;

                return (
                    <span className="block whitespace-nowrap text-right tabular-nums">
                        {formatNumber(item.api_price ?? item.service_price)}
                    </span>
                );
            },
        },
        {
            id: 'profit_provider',
            accessorKey: 'profit_provider',
            headerName: 'Profit Provider',
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title="Profit Provider" className="w-full justify-end" />
            ),
            cell: ({ row }) => {
                const item = row.original;

                return (
                    <span className="block whitespace-nowrap text-right tabular-nums">
                        {formatNumber(item.profit_provider ?? item.effective_profit ?? item.profit)}
                    </span>
                );
            },
        },
        {
            id: 'discount',
            accessorKey: 'discount_percent',
            headerName: 'Diskon',
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title="Diskon" className="w-full justify-end" />
            ),
            cell: ({ row }) => {
                const item = row.original;

                return (
                    <span className="block whitespace-nowrap text-right tabular-nums">
                        {item.is_dynamic ? `${formatNumber(item.discount_percent)}%` : '-'}
                    </span>
                );
            },
        },
        {
            id: 'effective_price',
            accessorKey: 'effective_price',
            headerName: 'Harga Akhir',
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title="Harga Akhir" className="w-full justify-end" />
            ),
            cell: ({ row }) => {
                const item = row.original;

                return (
                    <span className="block whitespace-nowrap text-right tabular-nums">
                        {formatNumber(item.effective_price ?? item.price)}
                    </span>
                );
            },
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
                            <Link href={`/admin/custom-prices/${item.id}/edit`} title="Edit" aria-label="Edit">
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
        <AdminLayout>
            <Head title="Harga Khusus" />

            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">Harga Khusus</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Harga khusus per pengguna dan layanan. Profit mengikuti pengaturan provider; admin hanya
                            mengatur diskon. Satu pengguna hanya dapat memiliki satu harga khusus untuk layanan yang sama.
                        </p>
                    </div>
                    <Button asChild>
                        <Link href="/admin/custom-prices/create">
                            <Plus aria-hidden="true" />
                            Tambah Harga Khusus
                        </Link>
                    </Button>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Cari Harga Khusus</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form
                            ref={formRef}
                            onSubmit={onSubmit}
                            onChange={onChange}
                            className="flex flex-wrap items-end gap-3"
                        >
                            <div className="grid min-w-56 flex-1 gap-2">
                                <Label htmlFor="custom-price-search">Cari username atau layanan</Label>
                                <Input
                                    id="custom-price-search"
                                    name="search"
                                    type="search"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Cari username atau layanan…"
                                    aria-label="Cari harga khusus"
                                />
                            </div>
                            <Button type="submit">
                                <Search aria-hidden="true" />
                                Cari
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <DataTable
                    title="Daftar Harga Khusus"
                    columns={columns}
                    tableData={customPrices}
                    isLoading={loading}
                    emptyText="Belum ada harga khusus."
                    showSearch={false}
                    showFilterToggle={false}
                    showRowsPerPage={false}
                    storageKey="table_custom_prices_index"
                />
            </div>
        </AdminLayout>
    );
}
