import { Head, Link, router, usePage } from '@inertiajs/react';
import { Eye, Pencil, Plus, RefreshCw, RotateCcw, Search, Trash2 } from 'lucide-react';
import { useRef, useState } from 'react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../../components/ui/dialog.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Switch } from '../../../components/ui/switch.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import TableLoadingOverlay from '../../../components/table-loading-overlay.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import { ProviderFormDialog } from './form.jsx';
import { ProviderDetailContent } from './show.jsx';

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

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

function formatAmount(value) {
    const amount = Number(value ?? 0);

    return Number.isNaN(amount) ? '-' : new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(amount);
}

function paginationLabel(label) {
    return String(label ?? '')
        .replace(/&laquo;/g, '«')
        .replace(/&raquo;/g, '»');
}

function Pagination({ links }) {
    if (!links?.length) {
        return null;
    }

    return (
        <nav className="flex flex-wrap items-center gap-1.5" aria-label="Paginasi provider">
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

export default function ProvidersIndex({ providers, filters = {} }) {
    const confirm = useConfirm();
    const page = usePage();
    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({
        action: '/admin/api-providers',
    });

    const [dialogOpen, setDialogOpen] = useState(false);
    const [dialogTarget, setDialogTarget] = useState(null);

    const [detailOpen, setDetailOpen] = useState(false);
    const [detailLoading, setDetailLoading] = useState(false);
    const [detailError, setDetailError] = useState(null);
    const [detailData, setDetailData] = useState(null);
    const [detailId, setDetailId] = useState(null);
    const detailRequestRef = useRef(0);

    const rows = providers?.data ?? [];

    function openCreateDialog() {
        setDialogTarget(null);
        setDialogOpen(true);
    }

    function openEditDialog(provider) {
        setDialogTarget(provider);
        setDialogOpen(true);
    }

    function handleDialogOpenChange(nextOpen) {
        setDialogOpen(nextOpen);
        if (!nextOpen) {
            setDialogTarget(null);
        }
    }

    async function openDetail(id) {
        const requestId = detailRequestRef.current + 1;
        detailRequestRef.current = requestId;

        setDetailId(id);
        setDetailOpen(true);
        setDetailLoading(true);
        setDetailError(null);
        setDetailData(null);

        try {
            const res = await fetch(`/admin/api-providers/${id}`, {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
            });

            if (!res.ok) {
                throw new Error(`HTTP ${res.status}`);
            }

            const json = await res.json();

            if (detailRequestRef.current !== requestId) {
                return;
            }

            setDetailData(json);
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
    }

    function handleDetailOpenChange(nextOpen) {
        if (nextOpen) {
            setDetailOpen(true);
            return;
        }

        detailRequestRef.current += 1;
        setDetailOpen(false);
        setDetailLoading(false);
        setDetailError(null);
        setDetailData(null);
        setDetailId(null);
    }

    function toggleStatus(provider) {
        router.post(`/admin/api-providers/${provider.id}/status`, {}, { preserveScroll: true });
    }

    function refreshProfile(provider) {
        router.post(`/admin/api-providers/${provider.id}/profile`, {}, { preserveScroll: true });
    }

    function destroy(provider) {
        confirm({
            title: 'Hapus Provider',
            description: `Hapus provider #${provider.id} (${provider.name})?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`/admin/api-providers/${provider.id}`);
            },
        });
    }

    return (
        <AdminLayout title="Provider API" breadcrumbs={[{ label: 'Provider API', href: '/admin/api-providers' }]}>
            <Head title="Provider API" />

            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">Provider API</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Provider upstream SMM. Kunci API dan secret hanya ditandai terisi/tidak — nilainya tidak ditampilkan.
                        </p>
                    </div>
                    <Button type="button" onClick={openCreateDialog}>
                        <Plus className="h-4 w-4" aria-hidden="true" />
                        Tambah Provider
                    </Button>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Provider</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid min-w-52 flex-1 gap-2">
                                <Label htmlFor="provider-search">Cari nama provider</Label>
                                <Input
                                    id="provider-search"
                                    name="search"
                                    type="search"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Ketik nama provider…"
                                    aria-label="Cari nama provider"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="provider-status">Status</Label>
                                <select
                                    id="provider-status"
                                    name="status"
                                    defaultValue={filters.status ?? ''}
                                    aria-label="Filter status"
                                    className={SELECT_CLASS}
                                >
                                    <option value="">Semua status</option>
                                    <option value="1">Aktif</option>
                                    <option value="0">Nonaktif</option>
                                </select>
                            </div>
                            <div className="flex items-center gap-2">
                                <Button type="submit">
                                    <Search className="h-4 w-4" aria-hidden="true" />
                                    Cari
                                </Button>
                                <Button variant="outline" asChild>
                                    <Link href="/admin/api-providers">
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
                        <CardTitle>Daftar Provider</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <TableLoadingOverlay loading={loading}>
                            <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>ID</TableHead>
                                    <TableHead>Nama</TableHead>
                                    <TableHead>Mata Uang</TableHead>
                                    <TableHead>Saldo</TableHead>
                                    <TableHead>Status</TableHead>
                                    <TableHead className="text-center">Aksi</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {rows.length === 0 ? (
                                    <TableRow>
                                        <TableCell colSpan="6" className="h-24 text-center text-muted-foreground">
                                            Belum ada provider.
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    rows.map((provider) => (
                                        <TableRow key={provider.id}>
                                            <TableCell>{provider.id}</TableCell>
                                            <TableCell className="font-medium text-foreground">{displayValue(provider.name)}</TableCell>
                                            <TableCell>{displayValue(provider.currency)}</TableCell>
                                            <TableCell>{formatAmount(provider.balance)}</TableCell>
                                            <TableCell>
                                                <div className="flex items-center gap-2">
                                                    <Switch
                                                        checked={Number(provider.status) === 1}
                                                        onCheckedChange={() => toggleStatus(provider)}
                                                        aria-label={`Status ${provider.name}`}
                                                    />
                                                    <span
                                                        className={`text-xs font-medium ${
                                                            Number(provider.status) === 1 ? 'text-emerald-600' : 'text-red-600'
                                                        }`}
                                                    >
                                                        {Number(provider.status) === 1 ? 'Aktif' : 'Nonaktif'}
                                                    </span>
                                                </div>
                                            </TableCell>
                                            <TableCell>
                                                <div className="flex items-center justify-center gap-1.5">
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="icon"
                                                        onClick={() => openDetail(provider.id)}
                                                        title="Detail"
                                                        aria-label="Detail"
                                                    >
                                                        <Eye className="h-4 w-4" aria-hidden="true" />
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="icon"
                                                        onClick={() => openEditDialog(provider)}
                                                        title="Edit"
                                                        aria-label="Edit"
                                                    >
                                                        <Pencil className="h-4 w-4" aria-hidden="true" />
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="icon"
                                                        onClick={() => refreshProfile(provider)}
                                                        title="Profil"
                                                        aria-label="Ambil profil"
                                                    >
                                                        <RefreshCw className="h-4 w-4" aria-hidden="true" />
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        variant="destructive"
                                                        size="icon"
                                                        onClick={() => destroy(provider)}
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
                        </TableLoadingOverlay>

                        <div className="flex flex-wrap items-center justify-between gap-3 pt-4">
                            <Pagination links={providers?.links} />
                            {providers?.total !== undefined && (
                                <span className="text-sm text-muted-foreground">Total data: {providers.total}</span>
                            )}
                        </div>
                    </CardContent>
                </Card>
            </div>

            <ProviderFormDialog
                key={dialogTarget?.id ?? 'create'}
                open={dialogOpen}
                onOpenChange={handleDialogOpenChange}
                provider={dialogTarget}
                endpoints={dialogTarget?.endpoints ?? null}
            />

            <Dialog open={detailOpen} onOpenChange={handleDetailOpenChange}>
                <DialogContent className="max-w-3xl sm:max-w-3xl max-h-[90vh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>Detail Provider #{detailId ?? ''}</DialogTitle>
                        <DialogDescription className="sr-only">Detail provider</DialogDescription>
                    </DialogHeader>
                    {detailLoading ? (
                        <p className="text-sm text-muted-foreground">Memuat detail...</p>
                    ) : detailError ? (
                        <Alert variant="destructive">{detailError}</Alert>
                    ) : detailData?.provider ? (
                        <ProviderDetailContent
                            provider={detailData.provider}
                            profileConfig={detailData.profileConfig}
                            inDialog
                        />
                    ) : null}
                </DialogContent>
            </Dialog>
        </AdminLayout>
    );
}
