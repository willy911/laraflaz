import { Head, Link } from '@inertiajs/react';
import { Filter, RotateCcw } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import TableLoadingOverlay from '../../../components/table-loading-overlay.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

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

function StatusBadge({ status }) {
    return <Badge variant="secondary">{displayValue(status)}</Badge>;
}

function paginationLabel(label) {
    return String(label ?? '')
        .replace(/&laquo;/g, '«')
        .replace(/&raquo;/g, '»');
}

function Pagination({ links }) {
    if (!links || links.length === 0) {
        return null;
    }

    return (
        <nav className="flex flex-wrap items-center gap-1.5" aria-label="Pagination mutasi bank">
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

export default function BankMutationIndex({ logs, filters = {}, types = [], statuses = [] }) {
    const rows = logs?.data ?? [];
    const links = logs?.links ?? [];
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ action: '/admin/bank-mutation' });

    return (
        <AdminLayout>
            <Head title="Log Mutasi Bank" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Log Mutasi Bank</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {logs?.total ? `${logs.total} mutasi ditemukan.` : 'Riwayat mutasi bank/e-money (read-only).'}
                    </p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Mutasi Bank</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid min-w-56 flex-1 gap-2">
                                <Label htmlFor="bank-search">Cari (nama / ID transaksi / deskripsi)</Label>
                                <Input
                                    id="bank-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Kata kunci"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-40 gap-2">
                                <Label htmlFor="bank-type">Tipe</Label>
                                <select id="bank-type" name="type" defaultValue={filters.type ?? ''} className={SELECT_CLASS}>
                                    <option value="">Semua</option>
                                    {types.map((type) => (
                                        <option key={type} value={type}>
                                            {type}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid w-40 gap-2">
                                <Label htmlFor="bank-status">Status</Label>
                                <select
                                    id="bank-status"
                                    name="status"
                                    defaultValue={filters.status ?? ''}
                                    className={SELECT_CLASS}
                                >
                                    <option value="">Semua</option>
                                    {statuses.map((status) => (
                                        <option key={status} value={status}>
                                            {status}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid w-40 gap-2">
                                <Label htmlFor="bank-date-from">Dari tanggal</Label>
                                <Input
                                    id="bank-date-from"
                                    name="date_from"
                                    type="date"
                                    defaultValue={filters.date_from ?? ''}
                                />
                            </div>
                            <div className="grid w-40 gap-2">
                                <Label htmlFor="bank-date-to">Sampai tanggal</Label>
                                <Input id="bank-date-to" name="date_to" type="date" defaultValue={filters.date_to ?? ''} />
                            </div>
                            <div className="flex items-center gap-2">
                                <Button type="submit">
                                    <Filter aria-hidden="true" />
                                    Filter
                                </Button>
                                <Button variant="outline" asChild>
                                    <Link href="/admin/bank-mutation">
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
                        <CardTitle>Daftar Mutasi Bank</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <TableLoadingOverlay loading={loading}>
                        <Table className="min-w-[980px]">
                            <TableHeader>
                                <TableRow>
                                    <TableHead>ID</TableHead>
                                    <TableHead>Tipe</TableHead>
                                    <TableHead>Nama</TableHead>
                                    <TableHead>ID Transaksi</TableHead>
                                    <TableHead>Deskripsi</TableHead>
                                    <TableHead className="text-right">Jumlah</TableHead>
                                    <TableHead>Status</TableHead>
                                    <TableHead>Tanggal</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {rows.length === 0 ? (
                                    <TableRow>
                                        <TableCell colSpan="8" className="h-24 text-center text-muted-foreground">
                                            Belum ada mutasi bank.
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    rows.map((log) => (
                                        <TableRow key={log.id}>
                                            <TableCell className="font-medium">{log.id}</TableCell>
                                            <TableCell>{displayValue(log.type)}</TableCell>
                                            <TableCell>{displayValue(log.name)}</TableCell>
                                            <TableCell className="font-mono text-xs text-muted-foreground">
                                                {displayValue(log.transaction_id)}
                                            </TableCell>
                                            <TableCell className="max-w-[320px] whitespace-normal text-muted-foreground">
                                                {displayValue(log.description)}
                                            </TableCell>
                                            <TableCell className="text-right whitespace-nowrap tabular-nums">
                                                {formatRupiah(log.amount)}
                                            </TableCell>
                                            <TableCell>
                                                <StatusBadge status={log.status} />
                                            </TableCell>
                                            <TableCell className="text-muted-foreground">{displayValue(log.created_at)}</TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>
                        </TableLoadingOverlay>

                        <div className="flex flex-wrap items-center justify-between gap-3 pt-4">
                            <Pagination links={links} />
                            {logs?.total !== undefined && (
                                <span className="text-sm text-muted-foreground">Total data: {logs.total}</span>
                            )}
                        </div>
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
