import { Head, Link, usePage } from '@inertiajs/react';
import { Filter, ListChecks, Loader2, RotateCcw, Search, ShoppingCart, Tags } from 'lucide-react';
import { useRef, useState } from 'react';
import { DataTable } from '../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../components/datatable/data-table-column-header.jsx';
import { Badge } from '../../components/ui/badge.jsx';
import { Button } from '../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card.jsx';
import { Input } from '../../components/ui/input.jsx';
import { Label } from '../../components/ui/label.jsx';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '../../components/ui/select.jsx';
import useLiveFilterForm from '../../hooks/useLiveFilterForm.js';
import { cn } from '../../lib/utils.js';
import GuestLayout from '../../Layouts/GuestLayout.jsx';
import UserLayout from '../../Layouts/UserLayout.jsx';
import {
    ALL_SELECT_VALUE,
    formatInteger,
    fromSelectValue,
    toSelectValue,
} from './_shared.js';

const SEARCH_DEBOUNCE_MS = 200;

/**
 * Katalog layanan publik — presentasi Tailwind + shadcn (pola wuzzuser
 * service/index): Card filter, Card tabel dengan DataTable, dan
 * pagination server Laravel. Pencarian/ kategori memakai `useLiveFilterForm`
 * (debounce, `preserveUrl: true`) sehingga URL browser tidak berubah dan
 * filter external dipertahankan di luar DataTable.
 */
export default function Services({ services, categories = [], filters = {} }) {
    const { auth } = usePage().props;
    const isUser = Boolean(auth?.user);
    const Layout = isUser ? UserLayout : GuestLayout;
    const [category, setCategory] = useState(filters?.category ? String(filters.category) : '');

    // Hook live-filter: submit via FormData tanpa mengubah URL browser.
    const { formRef, loading, onSubmit, onChange, submitNow } = useLiveFilterForm({
        action: '/services',
        debounce: SEARCH_DEBOUNCE_MS,
    });

    // Nilai kategori disimpan di hidden input uncontrolled agar langsung
    // terbaca FormData saat submitNow dipanggil pada handler yang sama.
    const categoryInputRef = useRef(null);

    const applyCategory = (value) => {
        const next = fromSelectValue(value) ?? '';
        setCategory(next);

        if (categoryInputRef.current) {
            categoryInputRef.current.value = next;
        }

        submitNow();
    };

    const columns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => <span className="text-muted-foreground">{row.original.id}</span>,
            width: '64px',
        },
        {
            id: 'name',
            accessorKey: 'name',
            headerName: 'Layanan',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Layanan" />,
            cell: ({ row }) => {
                const service = row.original;

                return (
                    <div className="flex flex-wrap items-center gap-2 whitespace-normal">
                        <span className="font-medium">{service.name}</span>
                        {service.is_refill && (
                            <Badge variant="secondary" className="gap-1">
                                <RotateCcw className="size-3" aria-hidden="true" />
                                Refill
                            </Badge>
                        )}
                    </div>
                );
            },
            width: '25%',
        },
        {
            id: 'price',
            accessorKey: 'price',
            headerName: 'Harga',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Harga" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap">Rp {formatInteger(row.original.price)}</span>
            ),
        },
        {
            id: 'min',
            accessorKey: 'min',
            headerName: 'Min',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Min" />,
            cell: ({ row }) => formatInteger(row.original.min),
        },
        {
            id: 'max',
            accessorKey: 'max',
            headerName: 'Maks',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Maks" />,
            cell: ({ row }) => formatInteger(row.original.max),
        },
        {
            id: 'actions',
            headerName: 'Aksi',
            enableSorting: false,
            enableHiding: false,
            header: () => <div className="text-right">Aksi</div>,
            cell: ({ row }) => {
                const service = row.original;

                return (
                    <div className="flex flex-wrap justify-end gap-1.5">
                        <Button asChild size="sm">
                            <Link href={`/order?id=${service.id}`}>
                                <ShoppingCart />
                                Pesan
                            </Link>
                        </Button>
                        <Button asChild size="sm" variant="outline">
                            <Link href={`/services/${service.id}`}>
                                <ListChecks />
                                Detail
                            </Link>
                        </Button>
                    </div>
                );
            },
            width: '190px',
        },
    ];

    return (
        <Layout>
            <Head title="Katalog Layanan" />

            <div className={cn('space-y-6', !isUser && 'mx-auto w-full max-w-7xl px-4 py-8')}>
                <div className="space-y-1">
                    <h1 className="text-2xl font-semibold tracking-tight md:text-3xl">Katalog Layanan</h1>
                    <p className="text-sm text-muted-foreground">
                        Temukan layanan SMM panel yang tersedia beserta harga dan batas minimal pemesanannya.
                    </p>
                </div>

                <Card className="shadow-sm">
                    <CardContent>
                        <form
                            ref={formRef}
                            onSubmit={onSubmit}
                            onChange={onChange}
                            className="grid items-end gap-3 md:grid-cols-[1fr_1fr_auto]"
                        >
                            <input
                                ref={categoryInputRef}
                                type="hidden"
                                name="category"
                                defaultValue={category}
                            />
                            {/* Perubahan Kategori dikirim eksplisit via submitNow;
                                stopPropagation mencegah event change Radix memicu
                                debounce form (tidak double submit). */}
                            <div
                                className="grid gap-2"
                                onChange={(event) => event.stopPropagation()}
                            >
                                <Label htmlFor="service-category">Kategori</Label>
                                <Select
                                    value={toSelectValue(category)}
                                    onValueChange={applyCategory}
                                >
                                    <SelectTrigger id="service-category" aria-label="Kategori layanan">
                                        <SelectValue placeholder="Semua Kategori" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={ALL_SELECT_VALUE}>Semua Kategori</SelectItem>
                                        {categories.map((item) => (
                                            <SelectItem key={item.id} value={String(item.id)}>
                                                {item.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="service-search">Cari Layanan</Label>
                                <div className="relative">
                                    {loading ? (
                                        <Loader2
                                            className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 animate-spin text-muted-foreground"
                                            aria-hidden="true"
                                        />
                                    ) : (
                                        <Search
                                            className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                                            aria-hidden="true"
                                        />
                                    )}
                                    <Input
                                        type="text"
                                        id="service-search"
                                        name="search"
                                        className="pl-9"
                                        defaultValue={filters?.search ?? ''}
                                        placeholder="Nama layanan..."
                                        onKeyDown={(event) => {
                                            if (event.key === 'Enter') {
                                                event.preventDefault();
                                                submitNow();
                                            }
                                        }}
                                        autoComplete="off"
                                    />
                                </div>
                            </div>
                            <Button type="submit" className="w-full md:w-auto">
                                <Filter />
                                Filter
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <Card className="shadow-sm">
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-base">
                            <Tags className="size-4 text-primary" aria-hidden="true" />
                            Daftar Layanan
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <DataTable
                            title={null}
                            columns={columns}
                            tableData={services}
                            isLoading={loading}
                            card={false}
                            storageKey="table_guest_services"
                            emptyText="Layanan tidak ditemukan."
                            showSearch={false}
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
