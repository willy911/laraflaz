import { Head, Link } from '@inertiajs/react';
import { Filter, RotateCcw } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import TableLoadingOverlay from '../../../components/table-loading-overlay.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import { formatDateTime, formatInteger } from '../../../lib/utils.js';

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
        <nav className="flex flex-wrap items-center gap-1.5" aria-label="Pagination referral">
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

export default function ReferralIndex({ referrals, filters = {} }) {
    const rows = referrals?.data ?? [];
    const links = referrals?.links ?? [];

    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    return (
        <AdminLayout>
            <Head title="Referral" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Refferal</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {referrals?.total
                            ? `${formatInteger(referrals.total)} referral ditemukan.`
                            : 'Relasi pereferral dan pengguna yang direferensikan (read-only).'}
                    </p>
                </div>


                <Card>
                    <CardHeader>
                        <CardTitle>Filter Referral</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid w-56 gap-2">
                                <Label htmlFor="referral-search">Cari (username)</Label>
                                <Input
                                    id="referral-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Kata kunci"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="referral-date-from">Dari tanggal</Label>
                                <Input id="referral-date-from" name="date_from" type="date" defaultValue={filters.date_from ?? ''} />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="referral-date-to">Sampai tanggal</Label>
                                <Input id="referral-date-to" name="date_to" type="date" defaultValue={filters.date_to ?? ''} />
                            </div>
                            <Button type="submit" size="sm">
                                <Filter className="h-4 w-4" aria-hidden="true" />
                                Filter
                            </Button>
                            <Button type="button" variant="outline" size="sm" asChild>
                                <Link href="/admin/referral">
                                    <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                    Reset
                                </Link>
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Refferal</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <TableLoadingOverlay loading={loading}>
                            <Table className="min-w-[820px]">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>ID</TableHead>
                                        <TableHead>Pengguna</TableHead>
                                        <TableHead>Refferal</TableHead>
                                        <TableHead>Tanggal / Waktu</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {rows.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan="4" className="h-24 text-center text-muted-foreground">
                                                Belum ada referral.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        rows.map((referral) => (
                                            <TableRow key={referral.id} className="align-top">
                                                <TableCell className="whitespace-nowrap font-medium">{referral.id}</TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">
                                                    {referral.referrer_username ??
                                                        referral.refferal ??
                                                        (referral.user_id ? `#${referral.user_id}` : '-')}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">
                                                    {referral.referred_username ??
                                                        referral.username ??
                                                        (referral.user_refferal_id ? `#${referral.user_refferal_id}` : '-')}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">
                                                    {formatDateTime(referral.created_at)}
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>

                            <div className="flex flex-wrap items-center justify-between gap-3 pt-4">
                                <Pagination links={links} />
                                {referrals?.total !== undefined && (
                                    <span className="text-sm text-muted-foreground">Total data: {formatInteger(referrals.total)}</span>
                                )}
                            </div>
                        </TableLoadingOverlay>
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
