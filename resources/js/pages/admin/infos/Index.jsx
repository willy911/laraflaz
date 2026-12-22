import { Link, router, usePage } from '@inertiajs/react';
import { Pencil, Plus, RotateCcw, Trash2 } from 'lucide-react';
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

// Warna badge kategori mengikuti `Lib::status_info()` CI.
const CATEGORY_VARIANTS = {
    info: 'blue',
    service: 'default',
    maintenance: 'red',
    update: 'amber',
};

function categoryVariant(category) {
    const key = String(category ?? '').trim().toLowerCase();

    return CATEGORY_VARIANTS[key] ?? 'secondary';
}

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

function excerpt(value, length = 80) {
    const text = displayValue(value);

    return text.length > length ? `${text.slice(0, length)}…` : text;
}

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export default function InfosIndex({ infos, filters = {}, options = {} }) {
    const page = usePage();
    const confirm = useConfirm();
    const basePath = (page.url ?? '/admin/info').split('?')[0];
    const categories = options.categories ?? ['info', 'service', 'maintenance', 'update'];

    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    const destroy = (info) => {
        confirm({
            title: 'Hapus Informasi',
            description: `Hapus informasi #${info.id}?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`${basePath}/${info.id}`, { preserveScroll: true });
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
            id: 'category',
            accessorKey: 'category',
            headerName: 'Kategori',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Kategori" />,
            cell: ({ row }) =>
                row.original.category ? (
                    <Badge variant={categoryVariant(row.original.category)}>
                        {String(row.original.category).toUpperCase()}
                    </Badge>
                ) : (
                    '-'
                ),
        },
        {
            id: 'content',
            accessorKey: 'content',
            headerName: 'Konten',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Konten" />,
            cell: ({ row }) => (
                <span className="block max-w-[420px] text-muted-foreground">{excerpt(row.original.content)}</span>
            ),
        },
        {
            id: 'is_popup',
            accessorKey: 'is_popup',
            headerName: 'Pop Up',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Pop Up" />,
            cell: ({ row }) => (
                <Badge variant={row.original.is_popup ? 'green' : 'outline'}>
                    {row.original.is_popup ? 'Ya' : 'Tidak'}
                </Badge>
            ),
        },
        {
            id: 'actions',
            headerName: 'Aksi',
            enableSorting: false,
            enableHiding: false,
            header: () => <div className="text-center">Aksi</div>,
            cell: ({ row }) => {
                const info = row.original;

                return (
                    <div className="flex items-center justify-center gap-1.5">
                        <Button variant="outline" size="icon" asChild>
                            <Link href={`${basePath}/${info.id}/edit`} title="Edit" aria-label="Edit">
                                <Pencil className="h-4 w-4" aria-hidden="true" />
                            </Link>
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            size="icon"
                            onClick={() => destroy(info)}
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
        <AdminLayout title="Informasi" breadcrumbs={[{ label: 'Informasi', href: basePath }]}>
            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">Informasi</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {infos?.total ? `${infos.total} informasi ditemukan.` : 'Kelola informasi situs.'}
                        </p>
                    </div>
                    <Button asChild>
                        <Link href={`${basePath}/create`}>
                            <Plus aria-hidden="true" />
                            Tambah Informasi
                        </Link>
                    </Button>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Informasi</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid min-w-52 flex-1 gap-2">
                                <Label htmlFor="info-search">Cari konten informasi</Label>
                                <Input
                                    id="info-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Ketik konten…"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="info-category">Kategori</Label>
                                <select
                                    id="info-category"
                                    name="category"
                                    className={SELECT_CLASS}
                                    defaultValue={filters.category ?? ''}
                                >
                                    <option value="">Semua kategori</option>
                                    {categories.map((category) => (
                                        <option key={category} value={category}>
                                            {category.toUpperCase()}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="flex items-center gap-2">
                                <Button type="submit">Filter</Button>
                                <Button variant="outline" asChild>
                                    <Link href={basePath}>
                                        <RotateCcw aria-hidden="true" />
                                        Reset
                                    </Link>
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Daftar Informasi</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <DataTable
                            columns={columns}
                            tableData={infos}
                            isLoading={loading}
                            emptyText="Belum ada informasi."
                            showSearch={false}
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            card={false}
                            storageKey="table_infos_index"
                        />
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
