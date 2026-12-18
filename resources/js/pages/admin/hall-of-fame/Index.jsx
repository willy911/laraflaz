import { Head, Link } from '@inertiajs/react';
import { Filter, RotateCcw, ShoppingCart, Trophy, Wallet } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import TableLoadingOverlay from '../../../components/table-loading-overlay.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import { formatInteger, formatRupiah } from '../../../lib/utils.js';

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

function LeaderboardCard({ title, rows, icon: Icon = Trophy, emptyText }) {
    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex items-center gap-2 text-base">
                    <Icon className="h-4 w-4 text-primary" aria-hidden="true" />
                    {title}
                </CardTitle>
            </CardHeader>
            <CardContent>
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead className="w-24">Peringkat</TableHead>
                            <TableHead>Username</TableHead>
                            <TableHead className="text-right">Total transaksi</TableHead>
                            <TableHead className="text-right">Rupiah</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {rows.length === 0 ? (
                            <TableRow>
                                <TableCell colSpan={4} className="h-24 text-center text-muted-foreground">
                                    {emptyText}
                                </TableCell>
                            </TableRow>
                        ) : (
                            rows.map((row, index) => {
                                const rank = index + 1;

                                return (
                                    <TableRow key={`${row.username}-${index}`} className={rank === 1 ? 'bg-amber-50/60 dark:bg-amber-950/20' : undefined}>
                                        <TableCell>
                                            <Badge variant={rank <= 3 ? 'default' : 'secondary'} className="gap-1">
                                                {rank === 1 && <Trophy className="h-3 w-3" aria-hidden="true" />}
                                                #{rank}
                                            </Badge>
                                        </TableCell>
                                        <TableCell className="font-medium text-foreground">
                                            {displayValue(row.username)}
                                        </TableCell>
                                        <TableCell className="text-right whitespace-nowrap">
                                            {formatInteger(row.total)}
                                        </TableCell>
                                        <TableCell className="text-right whitespace-nowrap">
                                            {formatRupiah(row.rupiah)}
                                        </TableCell>
                                    </TableRow>
                                );
                            })
                        )}
                    </TableBody>
                </Table>
            </CardContent>
        </Card>
    );
}

export default function AdminHallOfFameIndex({
    order = [],
    deposit = [],
    start = '',
    end = '',
    filters = {},
}) {
    const filterStart = filters.start ?? start;
    const filterEnd = filters.end ?? end;

    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    return (
        <AdminLayout title="Hall Of Fame">
            <Head title="Hall Of Fame" />

            <div className="space-y-6">
                <div>
                    <h1 className="flex items-center gap-2 text-2xl font-bold tracking-tight text-foreground">
                        <Trophy className="h-6 w-6 text-primary" aria-hidden="true" />
                        Hall Of Fame
                    </h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        10 pengguna teratas berdasarkan pesanan dan deposit sukses pada periode{' '}
                        <span className="font-medium text-foreground">{start || '-'}</span> sampai{' '}
                        <span className="font-medium text-foreground">{end || '-'}</span>.
                    </p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Tanggal</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid w-48 gap-2">
                                <Label htmlFor="hof-start">Tanggal Awal</Label>
                                <Input id="hof-start" name="start" type="date" defaultValue={filterStart} />
                            </div>
                            <div className="grid w-48 gap-2">
                                <Label htmlFor="hof-end">Tanggal Akhir</Label>
                                <Input id="hof-end" name="end" type="date" defaultValue={filterEnd} />
                            </div>
                            <Button type="submit" size="sm">
                                <Filter className="h-4 w-4" aria-hidden="true" />
                                Filter
                            </Button>
                            <Button type="button" variant="outline" size="sm" asChild>
                                <Link href="/admin/hall-of-fame">
                                    <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                    Reset
                                </Link>
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <TableLoadingOverlay loading={loading}>
                    <div className="grid gap-4 lg:grid-cols-2">
                        <LeaderboardCard
                            title="10 Pesanan Terbanyak"
                            rows={order}
                            icon={ShoppingCart}
                            emptyText="Belum ada pesanan sukses pada periode ini."
                        />
                        <LeaderboardCard
                            title="10 Deposit Terbanyak"
                            rows={deposit}
                            icon={Wallet}
                            emptyText="Belum ada deposit sukses pada periode ini."
                        />
                    </div>
                </TableLoadingOverlay>
            </div>
        </AdminLayout>
    );
}
