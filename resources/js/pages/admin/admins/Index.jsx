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

function levelBadgeVariant(level) {
    return String(level ?? '').toLowerCase() === 'owner' ? 'indigo' : 'secondary';
}

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export default function AdminsIndex({ admins, filters = {}, queries = {} }) {
    const page = usePage();
    const basePath = (page.url ?? '/admin/admin').split('?')[0];

    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });
    const confirm = useConfirm();

    const destroy = (admin) => {
        confirm({
            title: 'Hapus Akun Admin',
            description: `Hapus akun admin ${admin.username}? Akun yang sedang login tidak dapat dihapus.`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`${basePath}/${admin.id}`, { preserveScroll: true });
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
            id: 'username',
            accessorKey: 'username',
            headerName: 'Username',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Username" />,
            cell: ({ row }) => (
                <span className="font-medium text-foreground">{displayValue(row.original.username)}</span>
            ),
        },
        {
            id: 'full_name',
            accessorKey: 'full_name',
            headerName: 'Nama Lengkap',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Nama Lengkap" />,
            cell: ({ row }) => displayValue(row.original.full_name),
        },
        {
            id: 'level',
            accessorKey: 'level',
            headerName: 'Hak Akses',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Hak Akses" />,
            cell: ({ row }) => {
                const admin = row.original;

                return (
                    <Badge variant={levelBadgeVariant(admin.level)}>
                        {String(displayValue(admin.level)).toUpperCase()}
                    </Badge>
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
                const admin = row.original;

                return (
                    <div className="flex items-center justify-center gap-1.5">
                        <Button variant="outline" size="icon" asChild>
                            <Link href={`${basePath}/${admin.id}/edit`} title="Edit" aria-label="Edit">
                                <Pencil className="h-4 w-4" aria-hidden="true" />
                            </Link>
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            size="icon"
                            onClick={() => destroy(admin)}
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
        <AdminLayout title="Akun Admin" breadcrumbs={[{ label: 'Admin', href: basePath }]}>
            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">Admin</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {admins?.total ? `${formatNumber(admins.total)} akun admin ditemukan.` : ''}{' '}
                            {queries.total !== undefined && (
                                <>
                                    Total hasil pencarian: {formatNumber(queries.total)} · Owner {formatNumber(queries.owner)} · Admin{' '}
                                    {formatNumber(queries.admin)}
                                </>
                            )}
                        </p>
                    </div>
                    <Button asChild>
                        <Link href={`${basePath}/create`}>
                            <Plus className="h-4 w-4" aria-hidden="true" />
                            Tambah Admin
                        </Link>
                    </Button>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Admin</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid min-w-52 flex-1 gap-2">
                                <Label htmlFor="admin-search">Cari username / nama</Label>
                                <Input
                                    id="admin-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Ketik username atau nama…"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="admin-level">Level</Label>
                                <select id="admin-level" name="level" defaultValue={filters.level ?? ''} className={SELECT_CLASS}>
                                    <option value="">Semua</option>
                                    <option value="owner">Owner</option>
                                    <option value="admin">Admin</option>
                                </select>
                            </div>
                            <div className="flex items-center gap-2">
                                <Button type="submit">Filter</Button>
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
                    title="Daftar Admin"
                    columns={columns}
                    tableData={admins}
                    isLoading={loading}
                    emptyText="Belum ada akun admin."
                    showSearch={false}
                    showFilterToggle={false}
                    showRowsPerPage={false}
                    storageKey="table_admins_index"
                />
            </div>
        </AdminLayout>
    );
}
