import { Head, Link, usePage } from '@inertiajs/react';
import { Newspaper } from 'lucide-react';
import { Badge } from '../../components/ui/badge.jsx';
import { buttonVariants } from '../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card.jsx';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '../../components/ui/table.jsx';
import { cn } from '../../lib/utils.js';
import GuestLayout from '../../Layouts/GuestLayout.jsx';
import UserLayout from '../../Layouts/UserLayout.jsx';
import { cleanPageLabel, formatDatetime, toPlainText } from './_shared.js';

// Warna badge mengikuti `Lib::status_info()` CI.
const CATEGORY_VARIANTS = {
    info: 'blue',
    service: 'default',
    maintenance: 'red',
    update: 'amber',
};

function ucwords(value) {
    return String(value ?? '')
        .toLowerCase()
        .replace(/(^|\s)\S/g, (letter) => letter.toUpperCase());
}

function PaginationLinks({ links }) {
    return (
        <nav className="flex flex-wrap items-center gap-1" aria-label="Pagination informasi">
            {links.map((link, index) =>
                link.url ? (
                    <Link
                        key={`${index}-${link.label}`}
                        href={link.url}
                        preserveState
                        preserveScroll
                        aria-current={link.active ? 'page' : undefined}
                        className={cn(
                            buttonVariants({ variant: link.active ? 'default' : 'outline', size: 'sm' }),
                            'min-w-8',
                        )}
                    >
                        {cleanPageLabel(link.label)}
                    </Link>
                ) : (
                    <span
                        key={`${index}-${link.label}`}
                        aria-disabled="true"
                        className={cn(
                            buttonVariants({ variant: 'ghost', size: 'sm' }),
                            'pointer-events-none min-w-8 opacity-50',
                        )}
                    >
                        {cleanPageLabel(link.label)}
                    </span>
                ),
            )}
        </nav>
    );
}

/**
 * Informasi — presentasi Tailwind + shadcn (pola wuzzuser list Card +
 * Table). Tanggal ala `Lib::format_datetime()`, badge kategori ala
 * `Lib::status_info()`, dan pagination existing dipertahankan.
 */
export default function Info({ infos }) {
    const { auth } = usePage().props;
    const isUser = Boolean(auth?.user);
    const Layout = isUser ? UserLayout : GuestLayout;
    const items = infos?.data ?? [];
    const links = infos?.links ?? [];

    return (
        <Layout>
            <Head title="Informasi" />

            <div className={cn('space-y-6', !isUser && 'mx-auto w-full max-w-7xl px-4 py-8')}>
                <div className="space-y-1">
                    <h1 className="text-2xl font-semibold tracking-tight md:text-3xl">Informasi</h1>
                    <p className="text-sm text-muted-foreground">
                        Pengumuman dan berita terbaru seputar layanan Flazpedia.
                    </p>
                </div>

                <Card className="shadow-sm">
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-base">
                            <Newspaper className="size-4 text-primary" aria-hidden="true" />
                            Daftar Informasi
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        {items.length === 0 ? (
                            <p className="py-8 text-center text-sm text-muted-foreground">
                                Belum ada informasi.
                            </p>
                        ) : (
                            <>
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead className="w-48">Tanggal/Waktu</TableHead>
                                            <TableHead className="w-40">Kategori</TableHead>
                                            <TableHead>Konten</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {items.map((info) => (
                                            <TableRow key={info.id}>
                                                <TableCell className="align-top whitespace-nowrap text-muted-foreground">
                                                    {formatDatetime(info.created_at)}
                                                </TableCell>
                                                <TableCell className="align-top">
                                                    <Badge
                                                        variant={
                                                            CATEGORY_VARIANTS[info.category] ?? 'secondary'
                                                        }
                                                    >
                                                        {info.category_label || ucwords(info.category)}
                                                    </Badge>
                                                </TableCell>
                                                <TableCell className="align-top whitespace-normal">
                                                    <span className="whitespace-pre-line">
                                                        {toPlainText(info.content)}
                                                    </span>
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>

                                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                    {links.length > 0 ? (
                                        <PaginationLinks links={links} />
                                    ) : (
                                        <span aria-hidden="true" />
                                    )}
                                    {typeof infos?.total === 'number' && (
                                        <p className="text-sm text-muted-foreground">
                                            Total data: {infos.total}
                                        </p>
                                    )}
                                </div>
                            </>
                        )}
                    </CardContent>
                </Card>
            </div>
        </Layout>
    );
}
