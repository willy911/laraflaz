import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowLeft, BarChart3, Server, ShoppingCart } from 'lucide-react';
import { Badge } from '../../components/ui/badge.jsx';
import { Button } from '../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card.jsx';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableRow,
} from '../../components/ui/table.jsx';
import { cn } from '../../lib/utils.js';
import GuestLayout from '../../Layouts/GuestLayout.jsx';
import UserLayout from '../../Layouts/UserLayout.jsx';
import { formatDurationRecent, formatInteger, toPlainText, yesNo } from './_shared.js';

const STATUS_BADGES = [
    { key: 'pending', label: 'Pending', variant: 'amber' },
    { key: 'in_progress', label: 'In Progress', variant: 'blue' },
    { key: 'processing', label: 'Processing', variant: 'green' },
    { key: 'success', label: 'Success', variant: 'green' },
    { key: 'partial', label: 'Partial', variant: 'secondary' },
    { key: 'error', label: 'Error', variant: 'red' },
];

/**
 * Deskripsi layanan dari daftar harga — presentasi Tailwind + shadcn
 * (pola wuzzuser detail card + tabel label/nilai). Seluruh data yang
 * dikirim controller tetap ditampilkan (termasuk statistik cache dan
 * pesanan terakhir). Handler & URL existing tidak berubah.
 */
export default function ServiceDescription({ service }) {
    const { auth } = usePage().props;
    const isUser = Boolean(auth?.user);
    const Layout = isUser ? UserLayout : GuestLayout;
    const current = service ?? {};
    const description = toPlainText(current.description);
    const stats = current.stats ?? {};
    const totalOrders = Math.max(0, Number(stats.total_orders ?? 0));
    const recent = Array.isArray(current.recent_success) ? current.recent_success : [];
    const headCellClass = 'w-48 bg-muted/50 font-medium';

    return (
        <Layout>
            <Head title={current.name ? `Detail Layanan - ${current.name}` : 'Detail Layanan'} />

            <div className={cn('space-y-4', !isUser && 'mx-auto w-full max-w-5xl px-4 py-8')}>
                <div>
                    <Button asChild variant="outline" size="sm">
                        <Link href="/price-list">
                            <ArrowLeft />
                            Kembali ke Daftar Harga
                        </Link>
                    </Button>
                </div>

                <Card className="shadow-sm">
                    <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-2">
                        <CardTitle className="flex items-center gap-2 text-lg font-semibold tracking-tight">
                            <Server className="size-4 text-primary" aria-hidden="true" />
                            {current.id ? <span className="text-muted-foreground">#{current.id}</span> : null}
                            {current.name || 'Detail Layanan'}
                        </CardTitle>
                        <Badge variant="blue">Rp {formatInteger(current.price)} / 1K</Badge>
                    </CardHeader>
                    <CardContent className="space-y-5">
                        <Table>
                            <TableBody>
                                <TableRow>
                                    <TableHead className={headCellClass}>ID</TableHead>
                                    <TableCell>{current.id}</TableCell>
                                </TableRow>
                                <TableRow>
                                    <TableHead className={headCellClass}>Service</TableHead>
                                    <TableCell className="whitespace-normal">{current.name}</TableCell>
                                </TableRow>
                                <TableRow>
                                    <TableHead className={headCellClass}>Kategori</TableHead>
                                    <TableCell className="whitespace-normal">{current.category || '-'}</TableCell>
                                </TableRow>
                                <TableRow>
                                    <TableHead className={headCellClass}>Min / Maks</TableHead>
                                    <TableCell>
                                        {formatInteger(current.min)} / {formatInteger(current.max)}
                                    </TableCell>
                                </TableRow>
                                <TableRow>
                                    <TableHead className={headCellClass}>Catatan</TableHead>
                                    <TableCell className="whitespace-normal">
                                        {description !== '' ? (
                                            <span className="whitespace-pre-line">{description}</span>
                                        ) : (
                                            '-'
                                        )}
                                    </TableCell>
                                </TableRow>
                                <TableRow>
                                    <TableHead className={headCellClass}>Harga</TableHead>
                                    <TableCell>
                                        <Badge variant="blue">Rp {formatInteger(current.price)}</Badge>
                                        <span className="ml-1 text-muted-foreground">/ 1K</span>
                                    </TableCell>
                                </TableRow>
                                <TableRow>
                                    <TableHead className={headCellClass}>Type</TableHead>
                                    <TableCell>{current.type || '-'}</TableCell>
                                </TableRow>
                                <TableRow>
                                    <TableHead className={headCellClass}>Refill</TableHead>
                                    <TableCell>
                                        <Badge variant={current.is_refill ? 'green' : 'secondary'}>
                                            {yesNo(current.is_refill)}
                                        </Badge>
                                    </TableCell>
                                </TableRow>
                                <TableRow>
                                    <TableHead className={headCellClass}>Cancel</TableHead>
                                    <TableCell>
                                        <Badge variant={current.is_cancel ? 'green' : 'secondary'}>
                                            {yesNo(current.is_cancel)}
                                        </Badge>
                                    </TableCell>
                                </TableRow>
                                <TableRow>
                                    <TableHead className={headCellClass}>Statistik Order</TableHead>
                                    <TableCell className="whitespace-normal">
                                        <div className="space-y-2">
                                            <p className="flex items-center gap-2 text-sm font-semibold">
                                                <BarChart3 className="size-4 text-primary" aria-hidden="true" />
                                                Statistik Pesanan
                                            </p>
                                            <Badge variant="blue">
                                                Total Pesanan: {formatInteger(totalOrders)} pesanan
                                            </Badge>
                                            <div className="space-y-1.5">
                                                {STATUS_BADGES.map((badge) => {
                                                    const count = Math.max(0, Number(stats[badge.key] ?? 0));
                                                    const percent =
                                                        totalOrders > 0
                                                            ? Math.round((count / totalOrders) * 10000) / 100
                                                            : 0;

                                                    return (
                                                        <div
                                                            key={badge.key}
                                                            className="flex flex-wrap items-center justify-between gap-2 text-sm"
                                                        >
                                                            <Badge variant={badge.variant}>{badge.label}</Badge>
                                                            <span className="text-muted-foreground">
                                                                {percent}% ({formatInteger(count)} pesanan)
                                                            </span>
                                                        </div>
                                                    );
                                                })}
                                            </div>
                                        </div>
                                    </TableCell>
                                </TableRow>
                                <TableRow>
                                    <TableHead className={headCellClass}>Pesanan Terakhir</TableHead>
                                    <TableCell className="whitespace-normal">
                                        {recent.length > 0 ? (
                                            <ul className="list-inside list-disc space-y-1 text-sm text-muted-foreground">
                                                {recent.map((row, index) => (
                                                    <li key={`${row.updated_at}-${index}`}>
                                                        Selesai dalam waktu{' '}
                                                        {formatDurationRecent(row.duration_seconds)} (Jumlah Pesanan:{' '}
                                                        {formatInteger(row.quantity)})
                                                    </li>
                                                ))}
                                            </ul>
                                        ) : (
                                            <span className="text-muted-foreground">-</span>
                                        )}
                                    </TableCell>
                                </TableRow>
                                <TableRow>
                                    <TableHead className={headCellClass}>Average Time</TableHead>
                                    <TableCell>{current.average_time || '-'}</TableCell>
                                </TableRow>
                            </TableBody>
                        </Table>

                        <div className="flex justify-end">
                            <Button asChild>
                                <Link href={current.id ? `/order?id=${current.id}` : '/order'}>
                                    <ShoppingCart />
                                    Pesan Layanan
                                </Link>
                            </Button>
                        </div>
                    </CardContent>
                </Card>
            </div>
        </Layout>
    );
}
