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
        <nav className="flex flex-wrap items-center gap-1.5" aria-label="Pagination log SMS">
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

export default function SmsLogIndex({ logs, filters = {}, statuses = [] }) {
    const rows = logs?.data ?? [];
    const links = logs?.links ?? [];
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    return (
        <AdminLayout>
            <Head title="Log SMS" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Log SMS</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {logs?.total
                            ? `${logs.total} log ditemukan.`
                            : 'Riwayat SMS (read-only). Nomor, kode, dan isi pesan ditampilkan tersamar.'}
                    </p>
                </div>


                <Card>
                    <CardHeader>
                        <CardTitle>Filter Log SMS</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid min-w-56 flex-1 gap-2">
                                <Label htmlFor="sms-search">Cari (operator / nomor / pesan)</Label>
                                <Input
                                    id="sms-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Kata kunci"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="sms-operator">Operator</Label>
                                <Input
                                    id="sms-operator"
                                    name="operator"
                                    type="text"
                                    defaultValue={filters.operator ?? ''}
                                    placeholder="Operator"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="sms-status">Status</Label>
                                <select
                                    id="sms-status"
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
                            <div className="flex items-center gap-2">
                                <Button type="submit">
                                    <Filter aria-hidden="true" />
                                    Filter
                                </Button>
                                <Button variant="outline" asChild>
                                    <Link href="/admin/sms-log">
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
                        <CardTitle>Daftar Log SMS</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <TableLoadingOverlay loading={loading}>
                            <Table className="min-w-[900px]">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>ID</TableHead>
                                        <TableHead>Kode</TableHead>
                                        <TableHead>Operator</TableHead>
                                        <TableHead>Nomor Telepon (tersamar)</TableHead>
                                        <TableHead>Pesan (tersamar)</TableHead>
                                        <TableHead>Status</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {rows.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan="6" className="h-24 text-center text-muted-foreground">
                                                Belum ada log SMS.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        rows.map((log) => (
                                            <TableRow key={log.id}>
                                                <TableCell className="font-medium">{log.id}</TableCell>
                                                <TableCell className="font-mono text-xs text-muted-foreground">
                                                    {displayValue(log.code)}
                                                </TableCell>
                                                <TableCell>{displayValue(log.operator)}</TableCell>
                                                <TableCell className="font-mono text-muted-foreground">
                                                    {displayValue(log.phone_number_masked)}
                                                </TableCell>
                                                <TableCell className="max-w-[360px] whitespace-normal text-muted-foreground">
                                                    {displayValue(log.msg)}
                                                </TableCell>
                                                <TableCell>
                                                    <StatusBadge status={log.status} />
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
