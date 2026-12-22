import { Head, Link } from '@inertiajs/react';
import {
    BadgeCheck,
    Bell,
    ChevronDown,
    Clock,
    Info,
    Lock,
    MessageSquareText,
    Plus,
    Reply,
} from 'lucide-react';
import { useState } from 'react';

import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import UserLayout from '../../../Layouts/UserLayout.jsx';
import { cn } from '../../../lib/utils.js';

/**
 * Daftar tiket user — pola UI wuzzuser `pages/user/ticket/index.jsx`:
 * tabel (ID, dibuat, diperbarui, tipe/departemen, subjek, status, aksi)
 * di dalam Card, ikon belum-dibaca beranimasi pada subjek, badge/button
 * kecil untuk status, dan tombol aksi "Buat Tiket" di header tabel.
 *
 * Hanya PRESENTASI yang berubah. Props/handler dipertahankan persis:
 * props { tickets } (array atau paginator {data, links, total, from, to}),
 * tautan /ticket/create dan /ticket/{id}, kartu Informasi (toggle state
 * lokal), serta teks "Menampilkan … sampai … dari … data." dari DataTable.
 *
 * DataTable memakai data props existing (array client-side atau paginator
 * Laravel) karena TicketController Laravel tidak membaca query server-side.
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
    const isArrayData = Array.isArray(tickets);

    const columns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => <span className="font-bold">{row.original.id}</span>,
        },
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'Tgl. Dibuat',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tgl. Dibuat" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap">{formatDate(row.original.created_at)}</span>
            ),
        },
        {
            id: 'updated_at',
            accessorKey: 'updated_at',
            headerName: 'Tgl. Pembaruan',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tgl. Pembaruan" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap">{formatDate(row.original.updated_at)}</span>
            ),
        },
        {
            id: 'type',
            accessorKey: 'type',
            headerName: 'Tipe',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tipe" />,
            cell: ({ row }) => typeLabel(row.original.type),
        },
        {
            id: 'subject',
            accessorKey: 'subject',
            headerName: 'Subjek',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Subjek" />,
            cell: ({ row }) => {
                const ticket = row.original;

                return (
                    <span className="flex items-center gap-2 whitespace-normal">
                        {Number(ticket.is_read_user) === 0 && (
                            <span title="Belum dibaca" className="shrink-0">
                                <Bell className="size-4 animate-bounce text-amber-500" aria-hidden="true" />
                            </span>
                        )}
                        {ticket.subject}
                    </span>
                );
            },
        },
        {
            id: 'status',
            accessorKey: 'status',
            headerName: 'Status',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Status" />,
            cell: ({ row }) => {
                const ticket = row.original;
                const StatusIcon = STATUS_ICONS[ticket.status] ?? Clock;

                return (
                    <Badge variant={STATUS_VARIANTS[ticket.status] ?? 'secondary'} className="uppercase">
                        <StatusIcon aria-hidden="true" />
                        {ticket.status}
                    </Badge>
                );
            },
        },
        {
            id: 'actions',
            headerName: 'Aksi',
            enableSorting: false,
            enableHiding: false,
            header: () => <div className="text-right">Aksi</div>,
            cell: ({ row }) => (
                <div className="flex justify-end">
                    <Button asChild size="sm" className="whitespace-nowrap">
                        <Link href={`/ticket/${row.original.id}`}>
                            <Reply className="size-4" aria-hidden="true" />
                            Buka Tiket
                        </Link>
                    </Button>
                </div>
            ),
            width: '1%',
        },
    ];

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
                    <CardContent>
                        <DataTable
                            columns={columns}
                            {...(isArrayData ? { data: tickets } : { tableData: tickets })}
                            card={false}
                            emptyText="Belum ada tiket."
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            storageKey="table_user_ticket_index"
                        />
                    </CardContent>
                </Card>
            </div>
        </UserLayout>
    );
}
