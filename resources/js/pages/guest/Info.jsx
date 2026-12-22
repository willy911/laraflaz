import { Head, usePage } from '@inertiajs/react';
import { Newspaper } from 'lucide-react';
import { DataTable } from '../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../components/datatable/data-table-column-header.jsx';
import { Badge } from '../../components/ui/badge.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card.jsx';
import { cn } from '../../lib/utils.js';
import GuestLayout from '../../Layouts/GuestLayout.jsx';
import UserLayout from '../../Layouts/UserLayout.jsx';
import { formatDatetime, toPlainText } from './_shared.js';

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

/**
 * Informasi — presentasi Tailwind + shadcn (pola wuzzuser list Card +
 * DataTable). Tanggal ala `Lib::format_datetime()`, badge kategori ala
 * `Lib::status_info()`, dan pagination server existing dipertahankan.
 */
export default function Info({ infos }) {
    const { auth } = usePage().props;
    const isUser = Boolean(auth?.user);
    const Layout = isUser ? UserLayout : GuestLayout;

    const columns = [
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'Tanggal/Waktu',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tanggal/Waktu" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">
                    {formatDatetime(row.original.created_at)}
                </span>
            ),
            width: '12rem',
        },
        {
            id: 'category',
            accessorKey: 'category',
            headerName: 'Kategori',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Kategori" />,
            cell: ({ row }) => (
                <Badge variant={CATEGORY_VARIANTS[row.original.category] ?? 'secondary'}>
                    {row.original.category_label || ucwords(row.original.category)}
                </Badge>
            ),
            width: '10rem',
        },
        {
            id: 'content',
            accessorFn: (row) => toPlainText(row.content),
            headerName: 'Konten',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Konten" />,
            cell: ({ row }) => (
                <span className="whitespace-pre-line">{toPlainText(row.original.content)}</span>
            ),
        },
    ];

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
                    <CardContent>
                        <DataTable
                            title={null}
                            columns={columns}
                            tableData={infos}
                            card={false}
                            storageKey="table_guest_info"
                            emptyText="Belum ada informasi."
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            getRowId={(row, index) => String(row?.id ?? index)}
                        />
                    </CardContent>
                </Card>
            </div>
        </Layout>
    );
}
