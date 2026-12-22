import { useRef, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { Eye, KeyRound, MessageCircle, Pencil, Plus, RotateCcw, Trash2 } from 'lucide-react';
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
import { Switch } from '../../../components/ui/switch.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import { UserDetailContent } from './Show.jsx';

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

function formatRupiah(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    const amount = Number(value);

    return Number.isNaN(amount) ? '-' : `Rp ${new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(amount)}`;
}

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export default function UsersIndex({ users, filters = {}, queries = {} }) {
    const page = usePage();
    const confirm = useConfirm();
    const basePath = (page.url ?? '/admin/user').split('?')[0];
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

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
            const res = await fetch(`/admin/user/${id}`, {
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

    const toggleStatus = (user) => {
        const isCurrentlyActive = Number(user.status) === 1;

        confirm({
            title: isCurrentlyActive ? 'Nonaktifkan Pengguna' : 'Aktifkan Pengguna',
            description: `Ubah status user ${user.username}?`,
            confirmLabel: isCurrentlyActive ? 'Nonaktifkan' : 'Aktifkan',
            confirmVariant: isCurrentlyActive ? 'destructive' : 'default',
            onConfirm: () => {
                router.post(`${basePath}/${user.id}/status`, {}, { preserveScroll: true });
            },
        });
    };

    const toggleVerif = (user) => {
        const isCurrentlyVerified = Number(user.is_verif) === 1;

        confirm({
            title: isCurrentlyVerified ? 'Nonaktifkan Verifikasi' : 'Aktifkan Verifikasi',
            description: `Ubah status verifikasi user ${user.username}?`,
            confirmLabel: isCurrentlyVerified ? 'Nonaktifkan' : 'Aktifkan',
            confirmVariant: isCurrentlyVerified ? 'destructive' : 'default',
            onConfirm: () => {
                router.post(`${basePath}/${user.id}/verif`, {}, { preserveScroll: true });
            },
        });
    };

    const generateApiKey = (user) => {
        confirm({
            title: 'Buat Ulang API Key',
            description: `Buat ulang API key user ${user.username}? Key lama langsung tidak berlaku.`,
            confirmLabel: 'Buat Ulang',
            confirmVariant: 'default',
            onConfirm: () => {
                router.post(`${basePath}/${user.id}/generate-api-key`, {}, { preserveScroll: true });
            },
        });
    };

    const destroy = (user) => {
        confirm({
            title: 'Hapus Pengguna',
            description: `Hapus user ${user.username}? Order, deposit, dan tiket milik user ini juga ikut terhapus.`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`${basePath}/${user.id}`, { preserveScroll: true });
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
            id: 'username',
            accessorKey: 'username',
            headerName: 'Username',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Username" />,
            cell: ({ row }) => (
                <span className="font-medium text-foreground">{displayValue(row.original.username)}</span>
            ),
        },
        {
            id: 'email',
            accessorKey: 'email',
            headerName: 'Email',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Email" />,
            cell: ({ row }) => displayValue(row.original.email),
        },
        {
            id: 'full_name',
            accessorKey: 'full_name',
            headerName: 'Nama Lengkap',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Nama Lengkap" />,
            cell: ({ row }) => displayValue(row.original.full_name),
        },
        {
            id: 'balance',
            accessorKey: 'balance',
            headerName: 'Saldo',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Saldo" />,
            cell: ({ row }) => formatRupiah(row.original.balance),
        },
        {
            id: 'level',
            accessorKey: 'level',
            headerName: 'Hak Akses',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Hak Akses" />,
            cell: ({ row }) => <Badge variant="outline">{displayValue(row.original.level)}</Badge>,
        },
        {
            id: 'whatsapp_number',
            accessorKey: 'whatsapp_number',
            headerName: 'WhatsApp',
            header: ({ column }) => (
                <div className="flex justify-center">
                    <DataTableColumnHeader column={column} title="WhatsApp" />
                </div>
            ),
            cell: ({ row }) => {
                const user = row.original;

                return (
                    <div className="text-center">
                        {user.whatsapp_number ? (
                            <Button variant="outline" size="icon" asChild>
                                <a
                                    href={`https://wa.me/${user.whatsapp_number}`}
                                    target="_blank"
                                    rel="noreferrer"
                                    title={user.whatsapp_number}
                                    aria-label={`Chat WhatsApp ${user.whatsapp_number}`}
                                >
                                    <MessageCircle className="h-4 w-4 text-emerald-600" aria-hidden="true" />
                                </a>
                            </Button>
                        ) : (
                            <span className="text-muted-foreground">NULL</span>
                        )}
                    </div>
                );
            },
        },
        {
            id: 'status',
            accessorKey: 'status',
            headerName: 'Status',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Status" />,
            cell: ({ row }) => {
                const user = row.original;

                return (
                    <div className="flex items-center gap-2">
                        <Switch
                            checked={Number(user.status) === 1}
                            onCheckedChange={() => toggleStatus(user)}
                            aria-label={`Status ${user.username}`}
                        />
                        <span
                            className={`text-xs font-medium ${
                                Number(user.status) === 1 ? 'text-emerald-600' : 'text-red-600'
                            }`}
                        >
                            {Number(user.status) === 1 ? 'Aktif' : 'Nonaktif'}
                        </span>
                    </div>
                );
            },
        },
        {
            id: 'is_verif',
            accessorKey: 'is_verif',
            headerName: 'Verifikasi',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Verifikasi" />,
            cell: ({ row }) => {
                const user = row.original;

                return (
                    <div className="flex items-center gap-2">
                        <Switch
                            checked={Number(user.is_verif) === 1}
                            onCheckedChange={() => toggleVerif(user)}
                            aria-label={`Verifikasi ${user.username}`}
                        />
                        <span
                            className={`text-xs font-medium ${
                                Number(user.is_verif) === 1 ? 'text-emerald-600' : 'text-red-600'
                            }`}
                        >
                            {Number(user.is_verif) === 1 ? 'Terverifikasi' : 'Belum'}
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
            header: () => <div className="text-center">Aksi</div>,
            cell: ({ row }) => {
                const user = row.original;

                return (
                    <div className="flex items-center justify-center gap-1.5">
                        <Button
                            type="button"
                            variant="outline"
                            size="icon"
                            onClick={() => openDetail(user.id)}
                            title="Detail"
                            aria-label="Detail"
                        >
                            <Eye className="h-4 w-4" aria-hidden="true" />
                        </Button>
                        <Button variant="outline" size="icon" asChild>
                            <Link href={`${basePath}/${user.id}/edit`} title="Edit" aria-label="Edit">
                                <Pencil className="h-4 w-4" aria-hidden="true" />
                            </Link>
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            size="icon"
                            onClick={() => generateApiKey(user)}
                            title="Generate API Key"
                            aria-label="Generate API Key"
                        >
                            <KeyRound className="h-4 w-4" aria-hidden="true" />
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            size="icon"
                            onClick={() => destroy(user)}
                            title="Hapus"
                            aria-label="Hapus"
                        >
                            <Trash2 className="h-4 w-4" aria-hidden="true" />
                        </Button>
                    </div>
                );
            },
        },
    ];

    return (
        <AdminLayout title="Pengguna" breadcrumbs={[{ label: 'Pengguna', href: basePath }]}>
            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">Pengguna</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {users?.total ? `${formatNumber(users.total)} pengguna ditemukan.` : ''}{' '}
                            {queries.total !== undefined && (
                                <>
                                    Total hasil pencarian: {formatNumber(queries.total)} · Aktif {formatNumber(queries.active)} · Nonaktif{' '}
                                    {formatNumber(queries.inactive)} · Terverifikasi {formatNumber(queries.verified)} · Belum verifikasi{' '}
                                    {formatNumber(queries.unverified)}
                                </>
                            )}
                        </p>
                    </div>
                    <Button asChild>
                        <Link href={`${basePath}/create`}>
                            <Plus className="h-4 w-4" aria-hidden="true" />
                            Tambah Pengguna
                        </Link>
                    </Button>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Pengguna</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid min-w-52 flex-1 gap-2">
                                <Label htmlFor="user-search">Cari username / email</Label>
                                <Input
                                    id="user-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Ketik username atau email…"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="user-status">Status</Label>
                                <select id="user-status" name="status" defaultValue={filters.status ?? ''} className={SELECT_CLASS}>
                                    <option value="">Semua</option>
                                    <option value="1">Aktif</option>
                                    <option value="0">Nonaktif</option>
                                </select>
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="user-verif">Verifikasi</Label>
                                <select id="user-verif" name="is_verif" defaultValue={filters.is_verif ?? ''} className={SELECT_CLASS}>
                                    <option value="">Semua</option>
                                    <option value="1">Terverifikasi</option>
                                    <option value="0">Belum</option>
                                </select>
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="user-level">Level</Label>
                                <select id="user-level" name="level" defaultValue={filters.level ?? ''} className={SELECT_CLASS}>
                                    <option value="">Semua</option>
                                    <option value="Member">Member</option>
                                    <option value="Agen">Agen</option>
                                    <option value="Reseller">Reseller</option>
                                    <option value="Owner">Owner</option>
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

                <Card>
                    <CardHeader>
                        <CardTitle>Daftar Pengguna</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <DataTable
                            columns={columns}
                            tableData={users}
                            isLoading={loading}
                            emptyText="Belum ada pengguna."
                            showSearch={false}
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            card={false}
                            storageKey="table_admin_users_index"
                        />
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
                        <DialogTitle>Detail Pengguna #{detailId ?? ''}</DialogTitle>
                        <DialogDescription className="sr-only">Informasi detail pengguna.</DialogDescription>
                    </DialogHeader>
                    {detailLoading ? (
                        <p className="py-6 text-center text-sm text-muted-foreground">Memuat detail...</p>
                    ) : detailError ? (
                        <Alert variant="destructive">{detailError}</Alert>
                    ) : detailData ? (
                        <UserDetailContent
                            user={detailData.user}
                            totalOrder={detailData.totalOrder}
                            apiKeySet={detailData.apiKeySet}
                            inDialog
                        />
                    ) : null}
                </DialogContent>
            </Dialog>
        </AdminLayout>
    );
}
