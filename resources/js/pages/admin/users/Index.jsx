import { useRef, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { Eye, KeyRound, MessageCircle, Pencil, Plus, RotateCcw, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../../components/ui/dialog.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Switch } from '../../../components/ui/switch.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import TableLoadingOverlay from '../../../components/table-loading-overlay.jsx';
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

function paginationLabel(label) {
    return String(label ?? '')
        .replace(/&laquo;/g, '«')
        .replace(/&raquo;/g, '»');
}

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

function Pagination({ links }) {
    if (!links?.length) {
        return null;
    }

    return (
        <nav className="flex flex-wrap items-center gap-1.5" aria-label="Pagination pengguna">
            {links.map((link, index) =>
                link.url ? (
                    <Button key={`${index}-${link.label}`} asChild variant={link.active ? 'default' : 'outline'} size="sm">
                        <Link href={link.url} aria-current={link.active ? 'page' : undefined} preserveScroll>
                            {paginationLabel(link.label)}
                        </Link>
                    </Button>
                ) : (
                    <Button key={`${index}-${link.label}`} type="button" variant="outline" size="sm" disabled>
                        {paginationLabel(link.label)}
                    </Button>
                ),
            )}
        </nav>
    );
}

export default function UsersIndex({ users, filters = {}, queries = {} }) {
    const page = usePage();
    const confirm = useConfirm();
    const basePath = (page.url ?? '/admin/user').split('?')[0];
    const rows = users?.data ?? [];
    const links = users?.links ?? [];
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
                        <TableLoadingOverlay loading={loading}>
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>ID</TableHead>
                                        <TableHead>Username</TableHead>
                                        <TableHead>Email</TableHead>
                                        <TableHead>Nama Lengkap</TableHead>
                                        <TableHead>Saldo</TableHead>
                                        <TableHead>Hak Akses</TableHead>
                                        <TableHead className="text-center">WhatsApp</TableHead>
                                        <TableHead>Status</TableHead>
                                        <TableHead>Verifikasi</TableHead>
                                        <TableHead className="text-center">Aksi</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {rows.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan="10" className="h-24 text-center text-muted-foreground">
                                                Belum ada pengguna.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        rows.map((user) => (
                                            <TableRow key={user.id}>
                                                <TableCell>{displayValue(user.id)}</TableCell>
                                                <TableCell className="font-medium text-foreground">{displayValue(user.username)}</TableCell>
                                                <TableCell>{displayValue(user.email)}</TableCell>
                                                <TableCell>{displayValue(user.full_name)}</TableCell>
                                                <TableCell>{formatRupiah(user.balance)}</TableCell>
                                                <TableCell>
                                                    <Badge variant="outline">{displayValue(user.level)}</Badge>
                                                </TableCell>
                                                <TableCell className="text-center">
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
                                                </TableCell>
                                                <TableCell>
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
                                                </TableCell>
                                                <TableCell>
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
                                                </TableCell>
                                                <TableCell>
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
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>

                            <div className="flex flex-wrap items-center justify-between gap-3 pt-4">
                                <Pagination links={links} />
                                {users?.total !== undefined && (
                                    <span className="text-sm text-muted-foreground">Total data: {formatNumber(users.total)}</span>
                                )}
                            </div>
                        </TableLoadingOverlay>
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
