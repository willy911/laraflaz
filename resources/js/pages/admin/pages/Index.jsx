import { Link, router, usePage } from '@inertiajs/react';
import { Pencil, Plus, RotateCcw, Trash2 } from 'lucide-react';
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

function excerpt(value, length = 80) {
    const text = displayValue(value);

    return text.length > length ? `${text.slice(0, length)}…` : text;
}

export default function PagesIndex({ pages, filters = {} }) {
    const page = usePage();
    const confirm = useConfirm();
    const basePath = (page.url ?? '/admin/page').split('?')[0];

    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    const destroy = (entry) => {
        confirm({
            title: 'Hapus Halaman',
            description: `Hapus halaman "${entry.title}"?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`${basePath}/${entry.id}`, { preserveScroll: true });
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
        },
        {
            id: 'title',
            accessorKey: 'title',
            headerName: 'Judul',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Judul" />,
            cell: ({ row }) => (
                <span className="font-medium text-foreground">{displayValue(row.original.title)}</span>
            ),
        },
        {
            id: 'slug',
            accessorKey: 'slug',
            headerName: 'Slug',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Slug" />,
            cell: ({ row }) => <span className="text-muted-foreground">{displayValue(row.original.slug)}</span>,
        },
        {
            id: 'content',
            accessorKey: 'content',
            headerName: 'Konten',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Konten" />,
            cell: ({ row }) => (
                <span className="block max-w-[420px] whitespace-normal text-muted-foreground">
                    {excerpt(row.original.content)}
                </span>
            ),
        },
        {
            id: 'actions',
            headerName: 'Aksi',
            enableSorting: false,
            enableHiding: false,
            header: () => <div className="text-center">Aksi</div>,
            cell: ({ row }) => {
                const entry = row.original;

                return (
                    <div className="flex items-center justify-center gap-1.5">
                        <Button variant="outline" size="icon" asChild>
                            <Link href={`${basePath}/${entry.id}/edit`} title="Edit" aria-label="Edit">
                                <Pencil className="h-4 w-4" aria-hidden="true" />
                            </Link>
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            size="icon"
                            onClick={() => destroy(entry)}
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
        <AdminLayout title="Halaman" breadcrumbs={[{ label: 'Halaman', href: basePath }]}>
            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">Halaman</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {pages?.total ? `${pages.total} halaman ditemukan.` : 'Kelola halaman statis situs.'}
                        </p>
                    </div>
                    <Button asChild>
                        <Link href={`${basePath}/create`}>
                            <Plus aria-hidden="true" />
                            Tambah Halaman
                        </Link>
                    </Button>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Halaman</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid min-w-52 flex-1 gap-2">
                                <Label htmlFor="page-search">Cari judul halaman</Label>
                                <Input
                                    id="page-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Ketik judul…"
                                    autoComplete="off"
                                />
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

                <DataTable
                    title="Daftar Halaman"
                    columns={columns}
                    tableData={pages}
                    isLoading={loading}
                    emptyText="Belum ada halaman."
                    showSearch={false}
                    showFilterToggle={false}
                    showRowsPerPage={false}
                    storageKey="table_pages_index"
                />
            </div>
        </AdminLayout>
    );
}
