import { Head, usePage } from '@inertiajs/react';
import { Heart, Info, ListChecks, Loader2, Search, Tags } from 'lucide-react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';
import { DataTable } from '../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../components/datatable/data-table-column-header.jsx';
import Combobox from '../../components/order/combobox.jsx';
import BreadcrumbJsonLd from '../../components/seo/BreadcrumbJsonLd.jsx';
import ServiceDetailDialog from '../../components/service/ServiceDetailDialog.jsx';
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
import { Tooltip, TooltipContent, TooltipTrigger } from '../../components/ui/tooltip.jsx';
import useLiveFilterForm from '../../hooks/useLiveFilterForm.js';
import { cn } from '../../lib/utils.js';
import GuestLayout from '../../Layouts/GuestLayout.jsx';
import UserLayout from '../../Layouts/UserLayout.jsx';
import {
    ALL_SELECT_VALUE,
    formatInteger,
    toSelectValue,
    fromSelectValue,
} from './_shared.js';

const SEARCH_DEBOUNCE_MS = 200;
const FAVORITE_ERROR = 'Terjadi kesalahan, silahkan coba lagi.';
const BREADCRUMB_ITEMS = [
    { name: 'Beranda', path: '/' },
    { name: 'Daftar Layanan', path: '/price-list' },
];

/**
 * Daftar Harga — presentasi Tailwind + shadcn (pola wuzzuser service/index:
 * Card filter, tabel dengan baris header per kategori, dialog detail).
 * Pencarian live memakai `useLiveFilterForm` (form uncontrolled): input
 * "Cari ID / Nama Layanan" memicu submit Inertia setelah debounce 200ms,
 * begitu pula perubahan Kategori / Per Halaman dan tombol Enter. Semua
 * pemanggilan router.get memakai `preserveUrl: true` sehingga URL browser
 * tidak berubah menjadi `?search=...`; data tetap diperbarui via props.
 * Query server tetap `filters.{category,search,rows}`.
 *
 * Saat memuat, spinner kecil tampil di input dan DataTable menampilkan status
 * memuat di area tabel.
 *
 * Picker Kategori memakai Combobox (Popover + Command) agar dapat dicari.
 * Tombol Detail membuka ServiceDetailDialog (bukan pindah halaman) seperti
 * CI `price-list.php:100`. Untuk pengguna login tersedia kolom favorit
 * dengan endpoint `POST`/`DELETE /services/{id}/favorite`.
 *
 * Shell bercabang meniru `new.php` CI: user login memakai UserLayout
 * (sidebar user), tamu memakai GuestLayout.
 */
export default function PriceList({
    services,
    categories = [],
    filters = {},
    rowsOptions = [20, 25, 50, 100],
}) {
    const [category, setCategory] = useState(filters?.category ? String(filters.category) : '');
    const [rows, setRows] = useState(filters?.rows ? String(filters.rows) : '20');

    // Hook live-filter: submit via FormData tanpa mengubah URL browser.
    const { formRef, loading, onSubmit, onChange, submitNow } = useLiveFilterForm({
        debounce: SEARCH_DEBOUNCE_MS,
    });

    // Nilai kategori/rows disimpan di hidden input uncontrolled agar langsung
    // terbaca FormData saat submitNow dipanggil pada handler yang sama.
    const categoryInputRef = useRef(null);
    const rowsInputRef = useRef(null);

    const { auth } = usePage().props;
    const isUser = Boolean(auth?.user);
    const Layout = isUser ? UserLayout : GuestLayout;

    const [selectedService, setSelectedService] = useState(null);
    // Override status favorit per id layanan; nilai awal dari `service.is_favorite`.
    const [favoriteOverrides, setFavoriteOverrides] = useState({});
    const [favoritePending, setFavoritePending] = useState({});

    const categoryOptions = [
        { value: ALL_SELECT_VALUE, label: 'Semua Kategori' },
        ...categories.map((item) => ({ value: String(item.id), label: item.name })),
    ];

    const applyCategory = (value) => {
        const next = fromSelectValue(value) ?? '';
        setCategory(next);

        if (categoryInputRef.current) {
            categoryInputRef.current.value = next;
        }

        submitNow();
    };

    const applyRows = (value) => {
        const next = String(value);
        setRows(next);

        if (rowsInputRef.current) {
            rowsInputRef.current.value = next;
        }

        submitNow();
    };

    const isServiceFavorite = (service) =>
        Object.prototype.hasOwnProperty.call(favoriteOverrides, service.id)
            ? Boolean(favoriteOverrides[service.id])
            : Boolean(service.is_favorite);

    const openDetail = (service) => {
        setSelectedService(service);
    };

    const toggleFavorite = async (service) => {
        const serviceId = service.id;

        if (favoritePending[serviceId]) {
            return;
        }

        const currentlyFavorite = isServiceFavorite(service);
        const method = currentlyFavorite ? 'DELETE' : 'POST';
        const fallbackMessage = currentlyFavorite
            ? 'Layanan berhasil dihapus dari Favorit.'
            : 'Layanan berhasil ditambahkan ke Favorit.';
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content ?? '';

        setFavoritePending((prev) => ({ ...prev, [serviceId]: true }));

        try {
            const response = await fetch(`/services/${serviceId}/favorite`, {
                method,
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': csrfToken,
                    ...(method === 'POST' ? { 'Content-Type': 'application/json' } : {}),
                },
                ...(method === 'POST' ? { body: '{}' } : {}),
            });

            const data = await response.json().catch(() => null);

            if (response.ok && data && data.result === true) {
                setFavoriteOverrides((prev) => ({ ...prev, [serviceId]: !currentlyFavorite }));
                toast.success('Berhasil!', {
                    description: data.msg ?? fallbackMessage,
                });
            } else {
                toast.error('Gagal!', {
                    description: data?.msg ?? fallbackMessage,
                });
            }
        } catch {
            toast.error('Gagal!', {
                description: FAVORITE_ERROR,
            });
        } finally {
            setFavoritePending((prev) => {
                const next = { ...prev };
                delete next[serviceId];
                return next;
            });
        }
    };

    const columns = [
        ...(isUser
            ? [
                  {
                      id: 'favorite',
                      headerName: 'Favorit',
                      enableSorting: false,
                      enableHiding: false,
                      header: () => (
                          <div className="flex items-center justify-center">
                              <span className="inline-flex items-center justify-center">
                                  <Heart className="size-4" aria-hidden="true" />
                                  <span className="sr-only">Favorit</span>
                              </span>
                          </div>
                      ),
                      cell: ({ row }) => {
                          const service = row.original;
                          const favorite = isServiceFavorite(service);

                          return (
                              <div className="flex items-center justify-center">
                                  <Button
                                      type="button"
                                      variant="ghost"
                                      size="icon"
                                      className={cn(
                                          'size-8',
                                          favorite
                                              ? 'text-red-500 hover:text-red-600'
                                              : 'text-muted-foreground hover:text-red-500',
                                      )}
                                      aria-label={
                                          favorite
                                              ? 'Hapus dari favorit'
                                              : 'Tambah ke favorit'
                                      }
                                      aria-pressed={favorite}
                                      disabled={Boolean(favoritePending[service.id])}
                                      onClick={() => toggleFavorite(service)}
                                  >
                                      <Heart
                                          className={cn(
                                              'size-4',
                                              favorite ? 'fill-current' : 'fill-none',
                                          )}
                                          fill="currentColor"
                                          aria-hidden="true"
                                      />
                                  </Button>
                              </div>
                          );
                      },
                      width: '48px',
                  },
              ]
            : []),
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => <span className="text-muted-foreground">{row.original.id}</span>,
            width: '64px',
        },
        {
            id: 'category',
            accessorKey: 'category',
            headerName: 'Kategori',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Kategori" />,
            cell: ({ row }) => row.original.category ?? '-',
        },
        {
            id: 'name',
            accessorKey: 'name',
            headerName: 'Layanan',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Layanan" />,
            cell: ({ row }) => (
                <span className="whitespace-normal">
                    <span className="font-medium">{row.original.name}</span>
                    {row.original.is_refill ? ' ♻️' : ''}
                </span>
            ),
            width: '25%',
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
            id: 'price',
            accessorKey: 'price',
            headerName: 'Harga',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Harga" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap">Rp {formatInteger(row.original.price)}</span>
            ),
        },
        {
            id: 'average_time',
            accessorKey: 'average_time',
            headerName: 'Waktu Rata-Rata',
            header: ({ column }) => (
                <div className="flex items-center gap-1">
                    <DataTableColumnHeader column={column} title="Waktu Rata-Rata" />
                    <Tooltip>
                        <TooltipTrigger asChild>
                            <button
                                type="button"
                                aria-label="Penjelasan waktu rata-rata"
                                className="text-primary inline-flex cursor-help items-center"
                            >
                                <Info className="size-3.5" aria-hidden="true" />
                            </button>
                        </TooltipTrigger>
                        <TooltipContent className="max-w-xs">
                            <em>Waktu rata-rata</em> didasarkan pada 10 pesanan terakhir dengan status
                            pesanan <em>Success</em>.
                        </TooltipContent>
                    </Tooltip>
                </div>
            ),
            cell: ({ row }) => (
                <span className="whitespace-nowrap">{row.original.average_time || '-'}</span>
            ),
        },
        {
            id: 'actions',
            headerName: 'Aksi',
            enableSorting: false,
            enableHiding: false,
            header: () => <div className="text-[13px]">Aksi</div>,
            cell: ({ row }) => (
                <Button size="sm" className="w-full" onClick={() => openDetail(row.original)}>
                    <ListChecks />
                    Detail
                </Button>
            ),
            width: '120px',
        },
    ];

    return (
        <Layout>
            <Head title="Daftar Harga">
                <BreadcrumbJsonLd items={BREADCRUMB_ITEMS} />
            </Head>

            <div className={cn('space-y-6', !isUser && 'mx-auto w-full max-w-7xl px-4 py-8')}>
                <div className="space-y-1">
                    <h1 className="text-2xl font-semibold tracking-tight md:text-3xl">Daftar Harga</h1>
                    <p className="text-sm text-muted-foreground">
                        Harga, batas minimal/maksimal, dan waktu rata-rata seluruh layanan yang tersedia.
                    </p>
                </div>

                <Card className="shadow-sm">
                    <CardContent>
                        <form
                            ref={formRef}
                            onSubmit={onSubmit}
                            onChange={onChange}
                            className="grid items-end gap-3 lg:grid-cols-[1fr_1.4fr_auto]"
                        >
                            <input
                                ref={categoryInputRef}
                                type="hidden"
                                name="category"
                                defaultValue={category}
                            />
                            <input ref={rowsInputRef} type="hidden" name="rows" defaultValue={rows} />
                            {/* Perubahan Kategori dikirim eksplisit via submitNow;
                                stopPropagation mencegah onChange dari input cari
                                di dalam portal Combobox memicu debounce form. */}
                            <div
                                className="grid gap-2"
                                onChange={(event) => event.stopPropagation()}
                            >
                                <Label htmlFor="price-category">Kategori</Label>
                                <Combobox
                                    id="price-category"
                                    options={categoryOptions}
                                    value={toSelectValue(category)}
                                    onChange={applyCategory}
                                    placeholder="Semua Kategori"
                                    searchPlaceholder="Cari kategori..."
                                    emptyText="Kategori tidak ditemukan."
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="price-search">Cari ID / Nama Layanan</Label>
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
                                        id="price-search"
                                        name="search"
                                        className="pl-9"
                                        defaultValue={filters?.search ?? ''}
                                        onKeyDown={(event) => {
                                            if (event.key === 'Enter') {
                                                event.preventDefault();
                                                submitNow();
                                            }
                                        }}
                                        placeholder="Cari ID / Nama Layanan..."
                                        autoComplete="off"
                                    />
                                </div>
                            </div>
                            {/* Select Radix memicu event change native yang
                                bubble; submit sudah dilakukan eksplisit oleh
                                applyRows sehingga event itu tidak diteruskan. */}
                            <div
                                className="grid gap-2 lg:w-36"
                                onChange={(event) => event.stopPropagation()}
                            >
                                <Label htmlFor="price-rows">Per Halaman</Label>
                                <Select value={String(rows)} onValueChange={applyRows}>
                                    <SelectTrigger id="price-rows">
                                        <SelectValue placeholder="Per halaman" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {rowsOptions.map((option) => (
                                            <SelectItem key={option} value={String(option)}>
                                                {option}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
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
                            storageKey="table_guest_price_list"
                            emptyText="Layanan tidak ditemukan."
                            showSearch={false}
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            getRowId={(row, index) => String(row?.id ?? index)}
                        />
                    </CardContent>
                </Card>
            </div>

            <ServiceDetailDialog
                service={selectedService}
                open={Boolean(selectedService)}
                onOpenChange={(open) => {
                    if (!open) {
                        setSelectedService(null);
                    }
                }}
            />
        </Layout>
    );
}
