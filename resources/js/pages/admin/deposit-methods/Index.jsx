import { Head, Link, router } from '@inertiajs/react';
import { Filter, Pencil, Plus, RotateCcw, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Switch } from '../../../components/ui/switch.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import { formatInteger } from '../../../lib/utils.js';

function formatRate(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    const amount = Number(value);

    return Number.isNaN(amount) ? '-' : new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(amount);
}

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

// Path logo CI disimpan sebagai assets/upload/... (base_url($value['image']));
// di Laravel file tersimpan di disk public sehingga URL-nya /storage/<path>.
function logoSrc(image) {
    if (!image) {
        return null;
    }

    return /^https?:\/\//.test(image) || image.startsWith('/') ? image : `/storage/${image}`;
}

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export default function DepositMethodIndex({ methods, filters = {}, options = {} }) {
    const categories = options?.categories ?? [];
    const confirm = useConfirm();

    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    const handleToggle = (method) => {
        router.post(`/admin/deposit-method/${method.id}/toggle-status`, {}, { preserveScroll: true });
    };

    const handleDelete = (method) => {
        confirm({
            title: 'Hapus Metode Deposit',
            description: `Hapus metode deposit "${method.name}"?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`/admin/deposit-method/${method.id}`, { preserveScroll: true });
            },
        });
    };

    const columns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => <span className="whitespace-nowrap font-medium">{row.original.id}</span>,
        },
        {
            id: 'image',
            accessorKey: 'image',
            headerName: 'Logo',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Logo" />,
            cell: ({ row }) => {
                const method = row.original;

                return (
                    <span className="text-muted-foreground">
                        {logoSrc(method.image) ? (
                            <img
                                src={logoSrc(method.image)}
                                alt={displayValue(method.name)}
                                width="80"
                                className="max-h-10 object-contain"
                            />
                        ) : (
                            '-'
                        )}
                    </span>
                );
            },
        },
        {
            id: 'name',
            accessorKey: 'name',
            headerName: 'Nama',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Nama" />,
            cell: ({ row }) => (
                <span className="text-muted-foreground">{displayValue(row.original.name)}</span>
            ),
        },
        {
            id: 'type',
            accessorKey: 'type',
            headerName: 'Tipe',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tipe" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground uppercase">
                    {displayValue(row.original.type)}
                </span>
            ),
        },
        {
            id: 'category',
            accessorKey: 'category',
            headerName: 'Kategori',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Kategori" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground uppercase">
                    {displayValue(row.original.category)}
                </span>
            ),
        },
        {
            id: 'rate',
            accessorKey: 'rate',
            headerName: 'Rate',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Rate" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">{formatRate(row.original.rate)}</span>
            ),
        },
        {
            id: 'min_deposit',
            accessorKey: 'min_deposit',
            headerName: 'Minimal Deposit',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Minimal Deposit" />,
            cell: ({ row }) => {
                const method = row.original;

                return (
                    <span className="whitespace-nowrap text-muted-foreground">
                        {method.min_deposit === null ||
                        method.min_deposit === undefined ||
                        method.min_deposit === ''
                            ? '-'
                            : `Rp ${formatRate(method.min_deposit)}`}
                    </span>
                );
            },
        },
        {
            id: 'status',
            accessorKey: 'status',
            headerName: 'Status',
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title="Status" className="w-full justify-center" />
            ),
            cell: ({ row }) => {
                const method = row.original;

                return (
                    <div className="flex items-center justify-center gap-2 whitespace-nowrap">
                        <Switch
                            checked={Number(method.status) === 1}
                            onCheckedChange={() => handleToggle(method)}
                            aria-label={`Status ${method.name}`}
                        />
                        <span
                            className={`text-xs font-medium ${
                                Number(method.status) === 1 ? 'text-emerald-600' : 'text-red-600'
                            }`}
                        >
                            {Number(method.status) === 1 ? 'Aktif' : 'Nonaktif'}
                        </span>
                    </div>
                );
            },
        },
        {
            id: 'actions',
            headerName: 'Aksi',
            enableSorting: false,
            enableHiding: false,
            header: () => <div className="text-left">Aksi</div>,
            cell: ({ row }) => {
                const method = row.original;

                return (
                    <div className="flex items-center gap-1.5">
                        <Button variant="outline" size="sm" asChild>
                            <Link href={`/admin/deposit-method/${method.id}/edit`} title="Edit">
                                <Pencil className="h-4 w-4" aria-hidden="true" />
                                Edit
                            </Link>
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            size="sm"
                            onClick={() => handleDelete(method)}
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
            <Head title="Metode Deposit Admin" />

            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">Metode Deposit</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {methods?.total
                                ? `${formatInteger(methods.total)} metode ditemukan.`
                                : 'Kelola metode deposit pengguna.'}
                        </p>
                    </div>
                    <Button asChild>
                        <Link href="/admin/deposit-method/create">
                            <Plus className="h-4 w-4" aria-hidden="true" />
                            Tambah Metode
                        </Link>
                    </Button>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Metode Deposit</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid w-40 gap-2">
                                <Label htmlFor="method-filter-status">Status</Label>
                                <select id="method-filter-status" name="status" defaultValue={filters.status ?? ''} className={SELECT_CLASS}>
                                    <option value="">Semua</option>
                                    <option value="1">Aktif</option>
                                    <option value="0">Nonaktif</option>
                                </select>
                            </div>
                            <div className="grid w-40 gap-2">
                                <Label htmlFor="method-filter-type">Tipe</Label>
                                <select id="method-filter-type" name="type" defaultValue={filters.type ?? ''} className={SELECT_CLASS}>
                                    <option value="">Semua</option>
                                    {(options?.types ?? []).map((type) => (
                                        <option key={type} value={type}>
                                            {type}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="method-filter-category">Kategori</Label>
                                <select id="method-filter-category" name="category" defaultValue={filters.category ?? ''} className={SELECT_CLASS}>
                                    <option value="">Semua</option>
                                    {categories.map((category) => (
                                        <option key={category} value={category}>
                                            {category}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid w-56 gap-2">
                                <Label htmlFor="method-filter-search">Cari nama</Label>
                                <Input
                                    id="method-filter-search"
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
                                <Link href="/admin/deposit-method">
                                    <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                    Reset
                                </Link>
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <DataTable
                    title="Metode Deposit"
                    columns={columns}
                    tableData={methods}
                    isLoading={loading}
                    emptyText="Belum ada metode deposit."
                    showSearch={false}
                    showFilterToggle={false}
                    showRowsPerPage={false}
                    storageKey="table_deposit_methods_index"
                />
            </div>
        </AdminLayout>
    );
}
