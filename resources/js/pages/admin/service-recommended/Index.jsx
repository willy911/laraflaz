import { Link, router, usePage } from '@inertiajs/react';
import { Pencil, Plus, RotateCcw, Trash2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import TableLoadingOverlay from '../../../components/table-loading-overlay.jsx';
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
        <nav className="flex flex-wrap items-center gap-1.5" aria-label="Pagination layanan rekomendasi">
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

export default function ServiceRecommendedIndex({ recommendations, filters = {} }) {
    const page = usePage();
    const confirm = useConfirm();
    const basePath = (page.url ?? '/admin/service-recommended').split('?')[0];
    const rows = recommendations?.data ?? [];
    const links = recommendations?.links ?? [];
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    const [selectedIds, setSelectedIds] = useState([]);
    const [processing, setProcessing] = useState(false);
    const selectAllRef = useRef(null);

    const rowsKey = rows.map((row) => row.id).join(',');
    const currentUrl = page.url ?? basePath;
    const allSelected = rows.length > 0 && rows.every((entry) => selectedIds.includes(entry.id));
    const someSelected = selectedIds.length > 0 && !allSelected;

    useEffect(() => {
        setSelectedIds((previous) => (previous.length === 0 ? previous : []));
        setProcessing(false);
    }, [rowsKey, currentUrl]);

    useEffect(() => {
        if (selectAllRef.current) {
            selectAllRef.current.indeterminate = someSelected;
        }
    }, [someSelected]);

    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    const destroy = (entry) => {
        confirm({
            title: 'Hapus Layanan Rekomendasi',
            description: `Hapus layanan rekomendasi #${entry.id} (${entry.service_name ?? entry.service_id})?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`${basePath}/${entry.id}`, { preserveScroll: true });
            },
        });
    };

    const toggleAll = (checked) => {
        setSelectedIds(checked ? rows.map((entry) => entry.id) : []);
    };

    const toggleRow = (id, checked) => {
        setSelectedIds((previous) => {
            if (checked) {
                return previous.includes(id) ? previous : [...previous, id];
            }

            return previous.filter((value) => value !== id);
        });
    };

    const bulkDestroy = () => {
        if (processing || selectedIds.length === 0) {
            return;
        }

        confirm({
            title: 'Hapus Layanan Rekomendasi',
            description: `Hapus ${selectedIds.length} layanan rekomendasi terpilih?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.post(
                    '/admin/service-recommended/bulk-delete',
                    { ids: selectedIds },
                    {
                        preserveScroll: true,
                        onStart: () => setProcessing(true),
                        onFinish: () => setProcessing(false),
                        onSuccess: () => setSelectedIds([]),
                        onError: (errors) => {
                            const first = Object.values(errors ?? {})[0];
                            toast.error(typeof first === 'string' ? first : 'Gagal menghapus layanan rekomendasi terpilih.');
                        },
                    },
                );
            },
        });
    };

    return (
        <AdminLayout title="Layanan Rekomendasi" breadcrumbs={[{ label: 'Layanan Rekomendasi', href: basePath }]}>
            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">Layanan Rekomendasi</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {recommendations?.total
                                ? `${recommendations.total} rekomendasi ditemukan.`
                                : 'Kelola layanan yang direkomendasikan.'}
                        </p>
                    </div>
                    <Button asChild>
                        <Link href={`${basePath}/create`}>
                            <Plus aria-hidden="true" />
                            Tambah Rekomendasi
                        </Link>
                    </Button>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Rekomendasi</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid min-w-52 flex-1 gap-2">
                                <Label htmlFor="recommendation-search">Cari nama layanan</Label>
                                <Input
                                    id="recommendation-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Ketik nama layanan…"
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

                <Card>
                    <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-3">
                        <CardTitle>Daftar Layanan Rekomendasi</CardTitle>
                        {selectedIds.length > 0 && (
                            <div className="flex items-center gap-2">
                                <span className="text-sm text-muted-foreground">{selectedIds.length} dipilih</span>
                                <Button
                                    type="button"
                                    variant="destructive"
                                    size="sm"
                                    onClick={bulkDestroy}
                                    disabled={processing}
                                >
                                    <Trash2 className="h-4 w-4" aria-hidden="true" />
                                    {processing ? 'Menghapus…' : 'Hapus'}
                                </Button>
                            </div>
                        )}
                    </CardHeader>
                    <CardContent>
                        <TableLoadingOverlay loading={loading}>
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead className="w-10">
                                            <input
                                                ref={selectAllRef}
                                                type="checkbox"
                                                className="h-4 w-4 cursor-pointer align-middle accent-primary disabled:cursor-not-allowed"
                                                checked={allSelected}
                                                onChange={(event) => toggleAll(event.target.checked)}
                                                disabled={rows.length === 0 || processing}
                                                aria-label="Pilih semua layanan rekomendasi"
                                            />
                                        </TableHead>
                                        <TableHead>ID</TableHead>
                                        <TableHead>Layanan</TableHead>
                                        <TableHead>ID Layanan</TableHead>
                                        <TableHead>Dibuat</TableHead>
                                        <TableHead className="text-center">Aksi</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {rows.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan="6" className="h-24 text-center text-muted-foreground">
                                                Belum ada layanan rekomendasi.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        rows.map((entry) => (
                                            <TableRow
                                                key={entry.id}
                                                data-state={selectedIds.includes(entry.id) ? 'selected' : undefined}
                                            >
                                                <TableCell>
                                                    <input
                                                        type="checkbox"
                                                        className="h-4 w-4 cursor-pointer align-middle accent-primary disabled:cursor-not-allowed"
                                                        checked={selectedIds.includes(entry.id)}
                                                        onChange={(event) => toggleRow(entry.id, event.target.checked)}
                                                        disabled={processing}
                                                        aria-label={`Pilih layanan rekomendasi ${entry.service_name ?? entry.service_id}`}
                                                    />
                                                </TableCell>
                                                <TableCell>{displayValue(entry.id)}</TableCell>
                                                <TableCell className="font-medium text-foreground">
                                                    {displayValue(entry.service_name ?? `#${entry.service_id}`)}
                                                </TableCell>
                                                <TableCell className="text-muted-foreground">
                                                    {displayValue(entry.service_id)}
                                                </TableCell>
                                                <TableCell>{displayValue(entry.created_at)}</TableCell>
                                                <TableCell>
                                                    <div className="flex items-center justify-center gap-1.5">
                                                        <Button variant="outline" size="icon" asChild>
                                                            <Link
                                                                href={`${basePath}/${entry.id}/edit`}
                                                                title="Edit"
                                                                aria-label="Edit"
                                                            >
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
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>

                            <div className="flex flex-wrap items-center justify-between gap-3 pt-4">
                                <Pagination links={links} />
                                {recommendations?.total !== undefined && (
                                    <span className="text-sm text-muted-foreground">
                                        Total data: {recommendations.total}
                                    </span>
                                )}
                            </div>
                        </TableLoadingOverlay>
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
