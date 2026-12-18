import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowLeft, Server, ShoppingCart, Tag } from 'lucide-react';
import { Badge } from '../../components/ui/badge.jsx';
import { Button } from '../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card.jsx';
import { Table, TableBody, TableCell, TableHead, TableRow } from '../../components/ui/table.jsx';
import { cn } from '../../lib/utils.js';
import GuestLayout from '../../Layouts/GuestLayout.jsx';
import UserLayout from '../../Layouts/UserLayout.jsx';
import { formatInteger, toPlainText, ucwords } from './_shared.js';

/**
 * Detail layanan katalog — pola Card + Table shadcn wuzzuser (label
 * kolom kiri seperti tabel detail order/create wuzzuser). Props
 * controller hanya mengirim id/category/name/description/price/min/
 * max/type, jadi baris CI Refill/Cancel/Waktu Rata-rata/Status/
 * Pembaruan Terakhir tidak dirender (datanya tidak dikirim). URL
 * kembali (/price-list) dan Pesan (/order?id=) mengikuti route existing.
 */
export default function ServiceDetail({ service }) {
    const { auth } = usePage().props;
    const isUser = Boolean(auth?.user);
    const Layout = isUser ? UserLayout : GuestLayout;
    const current = service ?? {};
    const description = toPlainText(current.description);
    const priceLabel = Number(current.min) === 1 && Number(current.max) === 1 ? 'Harga/1' : 'Harga/1K';
    const headCellClass = 'w-40 bg-muted/50 font-medium';

    return (
        <Layout>
            <Head title={current.name ? `Layanan - ${current.name}` : 'Detail Layanan'} />

            <div className={cn('space-y-4', !isUser && 'mx-auto w-full max-w-3xl px-4 py-8')}>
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
                            Detail Layanan
                        </CardTitle>
                        {current.category && (
                            <Badge variant="secondary" className="gap-1">
                                <Tag className="size-3" aria-hidden="true" />
                                {current.category}
                            </Badge>
                        )}
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <Table>
                            <TableBody>
                                <TableRow>
                                    <TableHead className={headCellClass}>ID</TableHead>
                                    <TableCell className="text-muted-foreground">{current.id}</TableCell>
                                </TableRow>
                                <TableRow>
                                    <TableHead className={headCellClass}>Kategori</TableHead>
                                    <TableCell className="whitespace-normal">{current.category || '-'}</TableCell>
                                </TableRow>
                                <TableRow>
                                    <TableHead className={headCellClass}>Nama</TableHead>
                                    <TableCell className="whitespace-normal font-medium">{current.name}</TableCell>
                                </TableRow>
                                {description !== '' && (
                                    <TableRow>
                                        <TableHead className={headCellClass}>Deskripsi</TableHead>
                                        <TableCell className="whitespace-normal">
                                            <span className="whitespace-pre-line">{description}</span>
                                        </TableCell>
                                    </TableRow>
                                )}
                                <TableRow>
                                    <TableHead className={headCellClass}>{priceLabel}</TableHead>
                                    <TableCell className="font-semibold text-primary">
                                        Rp {formatInteger(current.price)}
                                    </TableCell>
                                </TableRow>
                                <TableRow>
                                    <TableHead className={headCellClass}>Min / Maks</TableHead>
                                    <TableCell>
                                        {formatInteger(current.min)} / {formatInteger(current.max)}
                                    </TableCell>
                                </TableRow>
                                {current.type && (
                                    <TableRow>
                                        <TableHead className={headCellClass}>Type</TableHead>
                                        <TableCell>{ucwords(current.type)}</TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>

                        <div className="flex justify-end">
                            <Button asChild>
                                <Link href={current.id ? `/order?id=${current.id}` : '/order'}>
                                    <ShoppingCart />
                                    Pesan
                                </Link>
                            </Button>
                        </div>
                    </CardContent>
                </Card>
            </div>
        </Layout>
    );
}
