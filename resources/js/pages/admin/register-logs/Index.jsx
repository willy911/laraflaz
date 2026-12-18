import { Head, Link } from '@inertiajs/react';
import { Filter, RotateCcw } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import TableLoadingOverlay from '../../../components/table-loading-overlay.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import { formatDateTime } from '../../../lib/utils.js';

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
    if (!links || links.length === 0) {
        return null;
    }

    return (
        <nav className="flex flex-wrap items-center gap-1.5" aria-label="Pagination log registrasi pengguna">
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

export default function RegisterLogIndex({ logs, filters = {} }) {
    const rows = logs?.data ?? [];
    const links = logs?.links ?? [];
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    return (
        <AdminLayout>
            <Head title="Log Register Pengguna" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Log Register Pengguna</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {logs?.total ? `${logs.total} log ditemukan.` : 'Riwayat registrasi pengguna (read-only).'}
                    </p>
                </div>


                <Card>
                    <CardHeader>
                        <CardTitle>Filter Log Register Pengguna</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid min-w-56 flex-1 gap-2">
                                <Label htmlFor="register-search">Cari (username / IP)</Label>
                                <Input
                                    id="register-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Kata kunci"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="register-date-from">Dari tanggal</Label>
                                <Input
                                    id="register-date-from"
                                    name="date_from"
                                    type="date"
                                    defaultValue={filters.date_from ?? ''}
                                />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="register-date-to">Sampai tanggal</Label>
                                <Input
                                    id="register-date-to"
                                    name="date_to"
                                    type="date"
                                    defaultValue={filters.date_to ?? ''}
                                />
                            </div>
                            <div className="flex items-center gap-2">
                                <Button type="submit">
                                    <Filter aria-hidden="true" />
                                    Filter
                                </Button>
                                <Button variant="outline" asChild>
                                    <Link href="/admin/register-log">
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
                        <CardTitle>Daftar Log Register Pengguna</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <TableLoadingOverlay loading={loading}>
                            <Table className="min-w-[900px]">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>ID</TableHead>
                                        <TableHead>Pengguna</TableHead>
                                        <TableHead>Alamat IP</TableHead>
                                        <TableHead>User Agent</TableHead>
                                        <TableHead>Tanggal/Waktu</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {rows.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan="5" className="h-24 text-center text-muted-foreground">
                                                Belum ada log registrasi pengguna.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        rows.map((log) => (
                                            <TableRow key={log.id} className="align-top">
                                                <TableCell className="font-medium">{log.id}</TableCell>
                                                <TableCell>{log.username ?? (log.user_id ? `#${log.user_id}` : '-')}</TableCell>
                                                <TableCell className="font-mono text-xs text-muted-foreground">
                                                    {displayValue(log.ip_address)}
                                                </TableCell>
                                                <TableCell className="max-w-[420px] whitespace-normal text-muted-foreground">
                                                    {displayValue(log.user_agent)}
                                                </TableCell>
                                                <TableCell className="text-muted-foreground">
                                                    {formatDateTime(log.created_at)}
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>

                            <div className="flex flex-wrap items-center justify-between gap-3 pt-4">
                                <Pagination links={links} />
                                {logs?.total !== undefined && (
                                    <span className="text-sm text-muted-foreground">Total data: {logs.total}</span>
                                )}
                            </div>
                        </TableLoadingOverlay>
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
