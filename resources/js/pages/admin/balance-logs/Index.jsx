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
import { formatDateTime, formatInteger, formatRupiah } from '../../../lib/utils.js';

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

function TypeBadge({ type }) {
    return <Badge variant={type === 'plus' ? 'green' : 'red'}>{displayValue(type)}</Badge>;
}

function Pagination({ links }) {
    if (!links || links.length === 0) {
        return null;
    }

    return (
        <nav className="flex flex-wrap items-center gap-1.5" aria-label="Pagination log saldo">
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

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export default function BalanceLogIndex({ logs, filters = {}, types = [] }) {
    const rows = logs?.data ?? [];
    const links = logs?.links ?? [];
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ action: '/admin/balance-log' });

    return (
        <AdminLayout>
            <Head title="Log Penggunaan Saldo" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Log Penggunaan Saldo</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {logs?.total ? `${formatInteger(logs.total)} log ditemukan.` : 'Riwayat perubahan saldo pengguna (read-only).'}
                    </p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Log Saldo</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid w-40 gap-2">
                                <Label htmlFor="balance-user-id">ID User</Label>
                                <Input
                                    id="balance-user-id"
                                    name="user_id"
                                    type="text"
                                    inputMode="numeric"
                                    defaultValue={filters.user_id ?? ''}
                                    placeholder="Contoh: 12"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-40 gap-2">
                                <Label htmlFor="balance-type">Tipe</Label>
                                <select id="balance-type" name="type" defaultValue={filters.type ?? ''} className={SELECT_CLASS}>
                                    <option value="">Semua</option>
                                    {types.map((type) => (
                                        <option key={type} value={type}>
                                            {type}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid w-48 gap-2">
                                <Label htmlFor="balance-category">Kategori</Label>
                                <Input
                                    id="balance-category"
                                    name="category"
                                    type="text"
                                    defaultValue={filters.category ?? ''}
                                    placeholder="Contoh: deposit"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-56 gap-2">
                                <Label htmlFor="balance-search">Cari (username / deskripsi)</Label>
                                <Input
                                    id="balance-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Kata kunci"
                                    autoComplete="off"
                                />
                            </div>
                            <Button type="submit" size="sm">
                                <Filter className="h-4 w-4" aria-hidden="true" />
                                Filter
                            </Button>
                            <Button type="button" variant="outline" size="sm" asChild>
                                <Link href="/admin/balance-log">
                                    <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                    Reset
                                </Link>
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Log Penggunaan Saldo</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <TableLoadingOverlay loading={loading}>
                        <Table className="min-w-[980px]">
                            <TableHeader>
                                <TableRow>
                                    <TableHead>ID</TableHead>
                                    <TableHead>Pengguna</TableHead>
                                    <TableHead>Tipe</TableHead>
                                    <TableHead>Kategori</TableHead>
                                    <TableHead>Saldo Awal</TableHead>
                                    <TableHead>Saldo Akhir</TableHead>
                                    <TableHead>Jumlah</TableHead>
                                    <TableHead>Deskripsi</TableHead>
                                    <TableHead>Tanggal/Waktu</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {rows.length === 0 ? (
                                    <TableRow>
                                        <TableCell colSpan="9" className="h-24 text-center text-muted-foreground">
                                            Belum ada log saldo.
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    rows.map((log) => (
                                        <TableRow key={log.id} className="align-top">
                                            <TableCell className="whitespace-nowrap font-medium">{log.id}</TableCell>
                                            <TableCell className="whitespace-nowrap text-muted-foreground">
                                                {log.username ?? (log.user_id ? `#${log.user_id}` : '-')}
                                            </TableCell>
                                            <TableCell className="whitespace-nowrap">
                                                <TypeBadge type={log.type} />
                                            </TableCell>
                                            <TableCell className="whitespace-nowrap text-muted-foreground uppercase">
                                                {displayValue(log.category)}
                                            </TableCell>
                                            <TableCell className="whitespace-nowrap text-muted-foreground">
                                                {formatRupiah(log.beginning_balance)}
                                            </TableCell>
                                            <TableCell className="whitespace-nowrap text-muted-foreground">
                                                {formatRupiah(log.last_balance)}
                                            </TableCell>
                                            <TableCell
                                                className={`whitespace-nowrap font-medium ${
                                                    log.type === 'plus' ? 'text-emerald-600' : 'text-red-600'
                                                }`}
                                            >
                                                {log.type === 'plus' ? '+' : '-'} {formatRupiah(log.amount)}
                                            </TableCell>
                                            <TableCell className="text-muted-foreground">{displayValue(log.description)}</TableCell>
                                            <TableCell className="whitespace-nowrap text-muted-foreground">
                                                {formatDateTime(log.created_at)}
                                            </TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>
                        </TableLoadingOverlay>

                        <div className="flex flex-wrap items-center justify-between gap-3 pt-4">
                            <Pagination links={links} />
                            {logs?.total !== undefined && (
                                <span className="text-sm text-muted-foreground">Total data: {formatInteger(logs.total)}</span>
                            )}
                        </div>
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
