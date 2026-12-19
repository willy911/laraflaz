import { Head, Link } from '@inertiajs/react';
import {
    BadgeCheck,
    Bell,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    Clock,
    Info,
    Lock,
    MessageSquareText,
    Plus,
    Reply,
} from 'lucide-react';
import { useState } from 'react';

import { Badge } from '../../../components/ui/badge.jsx';
import { Button, buttonVariants } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import UserLayout from '../../../Layouts/UserLayout.jsx';
import { cn, formatInteger } from '../../../lib/utils.js';

/**
 * Daftar tiket user — pola UI wuzzuser `pages/user/ticket/index.jsx`:
 * tabel (ID, dibuat, diperbarui, tipe/departemen, subjek, status, aksi)
 * di dalam Card, ikon belum-dibaca beranimasi pada subjek, badge/button
 * kecil untuk status, dan tombol aksi "Buat Tiket" di header tabel.
 *
 * Hanya PRESENTASI yang berubah. Props/handler dipertahankan persis:
 * props { tickets } (array atau paginator {data, links, total, from, to}),
 * tautan /ticket/create dan /ticket/{id}, pagination Sebelumnya/Berikutnya
 * dari links paginator, kartu Informasi (toggle state lokal), serta teks
 * "Menampilkan … sampai … dari … data.".
 *
 * Deviasi dari wuzzuser: DataTable server-side wuzzuser (fetch/filter/
 * sorting) tidak dipakai karena TicketController Laravel tidak membaca
 * query tersebut; tabel statis dari props existing dipakai sebagai ganti.
 * Mapping warna status existing dipertahankan (Waiting=amber,
 * User Reply=blue, Responded=green, Closed=red) sebagai varian Badge.
 */
const MONTHS_ID = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

/** Meniru Lib::format_datetime CI: "dd Bulan yyyy, HH:mm". */
function formatDate(value) {
    if (!value) {
        return '-';
    }

    const match = String(value).match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/);

    if (!match) {
        return value;
    }

    return `${match[3]} ${MONTHS_ID[Number(match[2]) - 1]} ${match[1]}${match[4] ? `, ${match[4]}:${match[5]}` : ''}`;
}

/** Label tipe existing: order→Pesanan, deposit→Deposit, service→Layanan, lainnya→Lainnya. */
function typeLabel(value) {
    switch (String(value ?? '').toLowerCase()) {
        case 'order':
            return 'Pesanan';
        case 'deposit':
            return 'Deposit';
        case 'service':
        case 'layanan':
            return 'Layanan';
        case 'api':
            return 'API';
        default:
            return 'Lainnya';
    }
}

/** Mapping varian Badge status existing ke varian shadcn. */
const STATUS_VARIANTS = {
    Waiting: 'amber',
    'User Reply': 'blue',
    Responded: 'green',
    Closed: 'red',
};

/** Ikon status mengikuti pola wuzzuser (badge status berikon). */
const STATUS_ICONS = {
    Waiting: Clock,
    'User Reply': Reply,
    Responded: BadgeCheck,
    Closed: Lock,
};

export default function TicketIndex({ tickets }) {
    const [infoOpen, setInfoOpen] = useState(false);

    const items = Array.isArray(tickets) ? tickets : (tickets?.data ?? []);
    const links = Array.isArray(tickets) ? [] : (tickets?.links ?? []);
    const hasPagination = links.length > 2;
    const prevLink = links.find((link) => link.label?.includes('Previous') || link.label?.includes('Sebelumnya'));
    const nextLink = links.find((link) => link.label?.includes('Next') || link.label?.includes('Berikutnya'));
    const totalData = tickets?.total ?? items.length;
    const fromData = tickets?.from ?? (items.length > 0 ? 1 : 0);
    const toData = tickets?.to ?? items.length;

    return (
        <UserLayout>
            <Head title="Tiket Saya" />

            <div className="space-y-6">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">Tiket Saya</h1>
                        <p className="text-sm text-muted-foreground">
                            Daftar tiket dukungan Anda beserta status dan balasannya.
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => setInfoOpen((open) => !open)}
                            aria-expanded={infoOpen}
                            aria-controls="ticket-info"
                        >
                            <Info className="size-4" aria-hidden="true" />
                            Informasi
                            <ChevronDown
                                className={cn('size-4 transition-transform', infoOpen && 'rotate-180')}
                                aria-hidden="true"
                            />
                        </Button>
                        <Button asChild size="sm">
                            <Link href="/ticket/create">
                                <Plus className="size-4" aria-hidden="true" />
                                Buat Tiket
                            </Link>
                        </Button>
                    </div>
                </div>

                {infoOpen && (
                    <Card id="ticket-info">
                        <CardHeader className="flex flex-row items-center justify-between gap-2">
                            <CardTitle className="flex items-center gap-2 text-base">
                                <Info className="size-4 text-primary" aria-hidden="true" />
                                Informasi
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            <div>
                                <p className="text-sm font-semibold">Cara Membuat Tiket Baru :</p>
                                <ul className="mt-1 list-inside list-disc space-y-1 text-sm text-muted-foreground">
                                    <li>
                                        Input <em>Subjek</em> yang Anda inginkan.
                                    </li>
                                    <li>Kami akan segera merespon tiket Anda.</li>
                                </ul>
                            </div>
                            <div>
                                <p className="text-sm font-semibold">Penting !</p>
                                <ul className="mt-1 list-inside list-disc space-y-1 text-sm text-muted-foreground">
                                    <li>
                                        Kami berhak menghapus atau memblokir akun Anda apabila terbukti melakukan tindakan
                                        pelanggaran pada Tiket.
                                    </li>
                                </ul>
                            </div>
                        </CardContent>
                    </Card>
                )}

                <Card>
                    <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-2">
                        <CardTitle className="flex items-center gap-2 text-base">
                            <MessageSquareText className="size-4 text-primary" aria-hidden="true" />
                            Data Tiket
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <div className="overflow-x-auto">
                            <Table className="min-w-[860px]">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead scope="col">ID</TableHead>
                                        <TableHead scope="col" className="whitespace-nowrap">
                                            Tgl. Dibuat
                                        </TableHead>
                                        <TableHead scope="col" className="whitespace-nowrap">
                                            Tgl. Pembaruan
                                        </TableHead>
                                        <TableHead scope="col">Tipe</TableHead>
                                        <TableHead scope="col">Subjek</TableHead>
                                        <TableHead scope="col">Status</TableHead>
                                        <TableHead scope="col" className="w-[1%] whitespace-nowrap pr-3 text-right">
                                            Aksi
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {items.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan={7} className="py-8 text-center text-sm text-muted-foreground">
                                                Belum ada tiket.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        items.map((ticket) => {
                                            const StatusIcon = STATUS_ICONS[ticket.status] ?? Clock;

                                            return (
                                                <TableRow key={ticket.id}>
                                                    <TableCell className="font-bold">{ticket.id}</TableCell>
                                                    <TableCell className="whitespace-nowrap">{formatDate(ticket.created_at)}</TableCell>
                                                    <TableCell className="whitespace-nowrap">{formatDate(ticket.updated_at)}</TableCell>
                                                    <TableCell>{typeLabel(ticket.type)}</TableCell>
                                                    <TableCell className="whitespace-normal">
                                                        <span className="flex items-center gap-2">
                                                            {Number(ticket.is_read_user) === 0 && (
                                                                <span title="Belum dibaca" className="shrink-0">
                                                                    <Bell className="size-4 animate-bounce text-amber-500" aria-hidden="true" />
                                                                </span>
                                                            )}
                                                            {ticket.subject}
                                                        </span>
                                                    </TableCell>
                                                    <TableCell className="whitespace-nowrap">
                                                        <Badge variant={STATUS_VARIANTS[ticket.status] ?? 'secondary'} className="uppercase">
                                                            <StatusIcon aria-hidden="true" />
                                                            {ticket.status}
                                                        </Badge>
                                                    </TableCell>
                                                    <TableCell className="w-[1%] whitespace-nowrap pr-3 text-right">
                                                        <Button asChild size="sm" className="whitespace-nowrap">
                                                            <Link href={`/ticket/${ticket.id}`}>
                                                                <Reply className="size-4" aria-hidden="true" />
                                                                Buka Tiket
                                                            </Link>
                                                        </Button>
                                                    </TableCell>
                                                </TableRow>
                                            );
                                        })
                                    )}
                                </TableBody>
                            </Table>
                        </div>

                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                {hasPagination && (
                                    <div className="flex items-center gap-2">
                                        {prevLink?.url ? (
                                            <Link
                                                href={prevLink.url}
                                                className={cn(buttonVariants({ variant: 'outline', size: 'sm' }))}
                                            >
                                                <ChevronLeft className="size-4" aria-hidden="true" />
                                                Sebelumnya
                                            </Link>
                                        ) : (
                                            <span
                                                aria-disabled="true"
                                                className={cn(
                                                    buttonVariants({ variant: 'outline', size: 'sm' }),
                                                    'pointer-events-none opacity-50',
                                                )}
                                            >
                                                <ChevronLeft className="size-4" aria-hidden="true" />
                                                Sebelumnya
                                            </span>
                                        )}
                                        {nextLink?.url ? (
                                            <Link
                                                href={nextLink.url}
                                                className={cn(buttonVariants({ variant: 'outline', size: 'sm' }))}
                                            >
                                                Berikutnya
                                                <ChevronRight className="size-4" aria-hidden="true" />
                                            </Link>
                                        ) : (
                                            <span
                                                aria-disabled="true"
                                                className={cn(
                                                    buttonVariants({ variant: 'outline', size: 'sm' }),
                                                    'pointer-events-none opacity-50',
                                                )}
                                            >
                                                Berikutnya
                                                <ChevronRight className="size-4" aria-hidden="true" />
                                            </span>
                                        )}
                                    </div>
                                )}
                            </div>
                            <span className="text-sm text-muted-foreground">
                                Menampilkan {formatInteger(fromData)} sampai {formatInteger(toData)} dari {formatInteger(totalData)} data.
                            </span>
                        </div>
                    </CardContent>
                </Card>
            </div>
        </UserLayout>
    );
}
