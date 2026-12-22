import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowLeft, Server, ShoppingCart, Tag } from 'lucide-react';
import { DataTable } from '../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../components/datatable/data-table-column-header.jsx';
import { Badge } from '../../components/ui/badge.jsx';
import { Button } from '../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card.jsx';
import { cn } from '../../lib/utils.js';
import GuestLayout from '../../Layouts/GuestLayout.jsx';
import UserLayout from '../../Layouts/UserLayout.jsx';
import { formatInteger, toPlainText, ucwords } from './_shared.js';

/**
 * Detail layanan katalog — pola Card + DataTable shadcn wuzzuser (label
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

    const rows = [
        {
            key: 'id',
            label: 'ID',
            value: <span className="text-muted-foreground">{current.id}</span>,
        },
        {
            key: 'kategori',
            label: 'Kategori',
            value: <span className="whitespace-normal">{current.category || '-'}</span>,
        },
        {
            key: 'nama',
            label: 'Nama',
            value: <span className="whitespace-normal font-medium">{current.name}</span>,
        },
        ...(description !== ''
            ? [
                  {
                      key: 'deskripsi',
                      label: 'Deskripsi',
                      value: <span className="whitespace-pre-line">{description}</span>,
                  },
              ]
            : []),
        {
            key: 'harga',
            label: priceLabel,
            value: <span className="font-semibold text-primary">Rp {formatInteger(current.price)}</span>,
        },
        {
            key: 'min-maks',
            label: 'Min / Maks',
            value: `${formatInteger(current.min)} / ${formatInteger(current.max)}`,
        },
        ...(current.type
            ? [
                  {
                      key: 'type',
                      label: 'Type',
                      value: ucwords(current.type),
                  },
              ]
            : []),
    ];

    const columns = [
        {
            id: 'label',
            headerName: 'Keterangan',
            enableSorting: false,
            enableHiding: false,
            header: ({ column }) => <DataTableColumnHeader column={column} title="Keterangan" />,
            cell: ({ row }) => <span className="font-medium">{row.original.label}</span>,
            width: '160px',
        },
        {
            id: 'value',
            headerName: 'Nilai',
            enableSorting: false,
            enableHiding: false,
            header: ({ column }) => <DataTableColumnHeader column={column} title="Nilai" />,
            cell: ({ row }) => row.original.value,
        },
    ];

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
                        <DataTable
                            title={null}
                            columns={columns}
                            data={rows}
                            card={false}
                            storageKey="table_guest_service_detail"
                            emptyText="-"
                            showSearch={false}
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            showColumnVisibility={false}
                            showToolbar={false}
                            getRowId={(row, index) => row?.key ?? String(index)}
                        />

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
