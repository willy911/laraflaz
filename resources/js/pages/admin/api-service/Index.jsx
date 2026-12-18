import { Link, router, usePage } from '@inertiajs/react';
import { Pencil, Plus, RotateCcw, Search, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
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
        <nav className="flex flex-wrap items-center gap-1.5" aria-label="Pagination API Layanan">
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

export default function ApiServiceIndex({ items, filters = {} }) {
    const page = usePage();
    const basePath = (page.url ?? '/admin/api-service').split('?')[0];
    const rows = items?.data ?? [];
    const links = items?.links ?? [];
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ action: basePath });
    const confirm = useConfirm();

    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    const destroy = (item) => {
        confirm({
            title: 'Hapus Mapping API Layanan',
            description: `Hapus mapping #${item.id} (${item.api_name ?? ''})? Parameter request-nya juga ikut terhapus.`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`${basePath}/${item.id}`, { preserveScroll: true });
            },
        });
    };

    return (
        <AdminLayout title="API Layanan" breadcrumbs={[{ label: 'API Layanan', href: basePath }]}>
            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">API Layanan</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {items?.total ? `${formatNumber(items.total)} mapping ditemukan.` : 'Kelola mapping endpoint upstream per provider.'}
                        </p>
                    </div>
                    <Button asChild>
                        <Link href={`${basePath}/create`}>
                            <Plus className="h-4 w-4" aria-hidden="true" />
                            Tambah API Layanan
                        </Link>
                    </Button>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Mapping</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid min-w-52 flex-1 gap-2">
                                <Label htmlFor="mapping-search">Cari ID, Nama API, atau Endpoint</Label>
                                <Input
                                    id="mapping-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Ketik kata kunci…"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="flex items-center gap-2">
                                <Button type="submit">
                                    <Search className="h-4 w-4" aria-hidden="true" />
                                    Filter
                                </Button>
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
                        <CardTitle>Daftar Mapping API Layanan</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <TableLoadingOverlay loading={loading}>
                            <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>ID</TableHead>
                                    <TableHead>Nama API</TableHead>
                                    <TableHead>Endpoint</TableHead>
                                    <TableHead>Method</TableHead>
                                    <TableHead>Response Data Service</TableHead>
                                    <TableHead>Response ID Service</TableHead>
                                    <TableHead>Response Category Service</TableHead>
                                    <TableHead>Response Nama Service</TableHead>
                                    <TableHead>Response Type Service</TableHead>
                                    <TableHead>Response Description Service</TableHead>
                                    <TableHead>Response Min Service</TableHead>
                                    <TableHead>Response Max Service</TableHead>
                                    <TableHead>Response Price Service</TableHead>
                                    <TableHead>Response Refill</TableHead>
                                    <TableHead>Response Cancel</TableHead>
                                    <TableHead>Parameter</TableHead>
                                    <TableHead className="text-center">Aksi</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {rows.length === 0 ? (
                                    <TableRow>
                                        <TableCell colSpan="17" className="h-24 text-center text-muted-foreground">
                                            Belum ada mapping API Layanan.
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    rows.map((item) => (
                                        <TableRow key={item.id}>
                                            <TableCell>{displayValue(item.id)}</TableCell>
                                            <TableCell className="font-medium text-foreground">{displayValue(item.api_name)}</TableCell>
                                            <TableCell className="max-w-xs truncate">{displayValue(item.end_point)}</TableCell>
                                            <TableCell>
                                                <Badge variant="outline" className="font-mono uppercase">
                                                    {displayValue(item.method)}
                                                </Badge>
                                            </TableCell>
                                            <TableCell>{displayValue(item.data_service_key)}</TableCell>
                                            <TableCell>{displayValue(item.service_id_key)}</TableCell>
                                            <TableCell>{displayValue(item.category_key)}</TableCell>
                                            <TableCell>{displayValue(item.service_name_key)}</TableCell>
                                            <TableCell>{displayValue(item.service_type_key)}</TableCell>
                                            <TableCell>{displayValue(item.description_key)}</TableCell>
                                            <TableCell>{displayValue(item.min_key)}</TableCell>
                                            <TableCell>{displayValue(item.max_key)}</TableCell>
                                            <TableCell>{displayValue(item.price_key)}</TableCell>
                                            <TableCell>{displayValue(item.refill_key)}</TableCell>
                                            <TableCell>{displayValue(item.cancel_key)}</TableCell>
                                            <TableCell>
                                                <Badge variant="secondary">{formatNumber(item.params_count)}</Badge>
                                            </TableCell>
                                            <TableCell>
                                                <div className="flex items-center justify-center gap-1.5">
                                                    <Button variant="outline" size="icon" asChild>
                                                        <Link href={`${basePath}/${item.id}/edit`} title="Edit" aria-label="Edit">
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
                                            </TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                            </Table>
                        </TableLoadingOverlay>

                        <div className="flex flex-wrap items-center justify-between gap-3 pt-4">
                            <Pagination links={links} />
                            {items?.total !== undefined && (
                                <span className="text-sm text-muted-foreground">Total data: {formatNumber(items.total)}</span>
                            )}
                        </div>
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
