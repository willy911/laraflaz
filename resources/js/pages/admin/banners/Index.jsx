import { Link, router, usePage } from '@inertiajs/react';
import { ArrowUpRight, Image as ImageIcon, Pencil, Plus, RotateCcw, Trash2 } from 'lucide-react';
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

function imageSrc(image) {
    if (!image) {
        return null;
    }

    if (image.startsWith('http://') || image.startsWith('https://') || image.startsWith('/')) {
        return image;
    }

    // Baris lama CI menyimpan path publik (assets/upload/...); unggahan
    // baru disimpan di disk public (images/uploads/banner/...) yang
    // disajikan lewat symlink /storage.
    return image.startsWith('assets/') ? `/${image}` : `/storage/${image}`;
}

export default function BannersIndex({ banners, filters = {} }) {
    const page = usePage();
    const confirm = useConfirm();
    const basePath = (page.url ?? '/admin/banner').split('?')[0];

    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    const destroy = (banner) => {
        confirm({
            title: 'Hapus Banner',
            description: `Hapus banner #${banner.id}?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`${basePath}/${banner.id}`, { preserveScroll: true });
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
            id: 'image',
            accessorKey: 'image',
            headerName: 'Gambar',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Gambar" />,
            cell: ({ row }) => {
                const banner = row.original;

                return imageSrc(banner.image) ? (
                    <img
                        src={imageSrc(banner.image)}
                        alt={`Banner ${banner.id}`}
                        className="h-16 w-auto max-w-[400px] rounded-md border object-cover"
                        loading="lazy"
                    />
                ) : (
                    <span className="inline-flex items-center gap-1.5 text-sm text-muted-foreground">
                        <ImageIcon className="size-4" aria-hidden="true" />-
                    </span>
                );
            },
        },
        {
            id: 'url',
            accessorKey: 'url',
            headerName: 'URL',
            header: ({ column }) => <DataTableColumnHeader column={column} title="URL" />,
            cell: ({ row }) => {
                const banner = row.original;

                return (
                    <div className="max-w-[360px]">
                        {banner.url ? (
                            <a
                                href={banner.url}
                                target="_blank"
                                rel="noreferrer"
                                className="inline-flex items-center gap-1 break-all text-primary underline-offset-4 hover:underline"
                            >
                                {banner.url}
                                <ArrowUpRight className="size-3.5 shrink-0" aria-hidden="true" />
                            </a>
                        ) : (
                            '-'
                        )}
                    </div>
                );
            },
        },
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'Dibuat',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Dibuat" />,
            cell: ({ row }) => displayValue(row.original.created_at),
        },
        {
            id: 'actions',
            headerName: 'Aksi',
            enableSorting: false,
            enableHiding: false,
            header: () => <div className="text-center">Aksi</div>,
            cell: ({ row }) => {
                const banner = row.original;

                return (
                    <div className="flex items-center justify-center gap-1.5">
                        <Button variant="outline" size="icon" asChild>
                            <Link href={`${basePath}/${banner.id}/edit`} title="Edit" aria-label="Edit">
                                <Pencil className="h-4 w-4" aria-hidden="true" />
                            </Link>
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            size="icon"
                            onClick={() => destroy(banner)}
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
        <AdminLayout title="Banner" breadcrumbs={[{ label: 'Banner', href: basePath }]}>
            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">Banner</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {banners?.total ? `${banners.total} banner ditemukan.` : 'Kelola banner situs.'}
                        </p>
                    </div>
                    <Button asChild>
                        <Link href={`${basePath}/create`}>
                            <Plus aria-hidden="true" />
                            Tambah Banner
                        </Link>
                    </Button>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Banner</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid min-w-52 flex-1 gap-2">
                                <Label htmlFor="banner-search">Cari URL banner</Label>
                                <Input
                                    id="banner-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Ketik URL…"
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
                    title="Daftar Banner"
                    columns={columns}
                    tableData={banners}
                    isLoading={loading}
                    emptyText="Belum ada banner."
                    showSearch={false}
                    showFilterToggle={false}
                    showRowsPerPage={false}
                    storageKey="table_banners_index"
                />
            </div>
        </AdminLayout>
    );
}
