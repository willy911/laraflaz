import { Head, Link, router, usePage } from '@inertiajs/react';
import { Pencil, Plus, Search, Trash2 } from 'lucide-react';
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

function maskedCell(filled) {
    return filled ? '••••••••' : '-';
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
        <nav className="flex flex-wrap items-center gap-1.5" aria-label="Paginasi SMS gateway">
            {links.map((link, index) =>
                link.url ? (
                    <Button key={`${index}-${link.label}`} asChild variant={link.active ? 'default' : 'outline'} size="sm">
                        <Link href={link.url} aria-current={link.active ? 'page' : undefined} preserveState preserveScroll>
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

export default function SmsGatewaysIndex({ smsGateways, filters = {}, secretColumns = [] }) {
    const page = usePage();
    const confirm = useConfirm();
    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    const rows = smsGateways?.data ?? [];

    function destroy(item) {
        confirm({
            title: 'Hapus SMS Gateway',
            description: `Hapus SMS gateway #${item.id} (${item.target ?? ''})?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`/admin/sms-gateways/${item.id}`, { preserveScroll: true });
            },
        });
    }

    return (
        <AdminLayout>
            <Head title="SMS Gateway" />

            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">SMS Gateway</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Kredensial gateway hanya ditandai terisi atau tidak — nilainya tidak ditampilkan.
                        </p>
                    </div>
                    <Button asChild>
                        <Link href="/admin/sms-gateways/create">
                            <Plus aria-hidden="true" />
                            Tambah SMS Gateway
                        </Link>
                    </Button>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Cari SMS Gateway</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form
                            ref={formRef}
                            onSubmit={onSubmit}
                            onChange={onChange}
                            className="flex flex-wrap items-end gap-3"
                        >
                            <div className="grid min-w-56 flex-1 gap-2">
                                <Label htmlFor="sms-gateway-search">Cari target atau pesan</Label>
                                <Input
                                    id="sms-gateway-search"
                                    name="search"
                                    type="search"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Cari target atau pesan…"
                                    aria-label="Cari SMS gateway"
                                />
                            </div>
                            <Button type="submit">
                                <Search aria-hidden="true" />
                                Cari
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Daftar SMS Gateway</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <TableLoadingOverlay loading={loading}>
                            <Table className="min-w-[900px]">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>ID</TableHead>
                                        <TableHead>Target</TableHead>
                                        <TableHead>Pesan</TableHead>
                                        {secretColumns.map((column) => (
                                            <TableHead key={column}>{column}</TableHead>
                                        ))}
                                        <TableHead>Dibuat</TableHead>
                                        <TableHead>Diperbarui</TableHead>
                                        <TableHead className="text-center">Aksi</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {rows.length === 0 ? (
                                        <TableRow>
                                            <TableCell
                                                colSpan={6 + secretColumns.length}
                                                className="h-24 text-center text-muted-foreground"
                                            >
                                                Belum ada SMS gateway.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        rows.map((item) => (
                                            <TableRow key={item.id}>
                                                <TableCell className="font-medium">{item.id}</TableCell>
                                                <TableCell>{displayValue(item.target)}</TableCell>
                                                <TableCell className="max-w-[360px] whitespace-normal text-muted-foreground">
                                                    {displayValue(item.msg)}
                                                </TableCell>
                                                {secretColumns.map((column) => (
                                                    <TableCell key={column} className="font-mono text-muted-foreground">
                                                        {maskedCell(item[`${column}_filled`])}
                                                    </TableCell>
                                                ))}
                                                <TableCell className="text-muted-foreground">{displayValue(item.created_at)}</TableCell>
                                                <TableCell className="text-muted-foreground">{displayValue(item.updated_at)}</TableCell>
                                                <TableCell>
                                                    <div className="flex items-center justify-center gap-1.5">
                                                        <Button variant="outline" size="icon" asChild>
                                                            <Link
                                                                href={`/admin/sms-gateways/${item.id}/edit`}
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

                            <div className="flex flex-wrap items-center justify-between gap-3 pt-4">
                                <Pagination links={smsGateways?.links} />
                                {smsGateways?.total !== undefined && (
                                    <span className="text-sm text-muted-foreground">Total data: {smsGateways.total}</span>
                                )}
                            </div>
                        </TableLoadingOverlay>
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
