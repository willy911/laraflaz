import { Head, Link, usePage } from '@inertiajs/react';
import { Heart, Info, ListChecks, Loader2, Search, Tags } from 'lucide-react';
import { Fragment, useRef, useState } from 'react';
import { toast } from 'sonner';
import Combobox from '../../components/order/combobox.jsx';
import ServiceDetailDialog from '../../components/service/ServiceDetailDialog.jsx';
import TableLoadingOverlay from '../../components/table-loading-overlay.jsx';
import { Button, buttonVariants } from '../../components/ui/button.jsx';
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
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '../../components/ui/table.jsx';
import { Tooltip, TooltipContent, TooltipTrigger } from '../../components/ui/tooltip.jsx';
import useLiveFilterForm from '../../hooks/useLiveFilterForm.js';
import { cn } from '../../lib/utils.js';
import GuestLayout from '../../Layouts/GuestLayout.jsx';
import UserLayout from '../../Layouts/UserLayout.jsx';
import {
    ALL_SELECT_VALUE,
    cleanPageLabel,
    formatInteger,
    toSelectValue,
    fromSelectValue,
} from './_shared.js';

const HEAD_CELL = 'text-xs font-medium uppercase tracking-wide text-muted-foreground';
const SEARCH_DEBOUNCE_MS = 200;
const FAVORITE_ERROR = 'Terjadi kesalahan, silahkan coba lagi.';

function PaginationLinks({ links }) {
    return (
        <nav className="flex flex-wrap items-center gap-1" aria-label="Pagination daftar harga">
            {links.map((link, index) =>
                link.url ? (
                    <Link
                        key={`page-${index}`}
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
                        key={`page-${index}`}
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
 * Daftar Harga — presentasi Tailwind + shadcn (pola wuzzuser service/index:
 * Card filter, tabel dengan baris header per kategori, dialog detail).
 * Pencarian live memakai `useLiveFilterForm` (form uncontrolled): input
 * "Cari ID / Nama Layanan" memicu submit Inertia setelah debounce 200ms,
 * begitu pula perubahan Kategori / Per Halaman dan tombol Enter. Semua
 * pemanggilan router.get memakai `preserveUrl: true` sehingga URL browser
 * tidak berubah menjadi `?search=...`; data tetap diperbarui via props.
 * Query server tetap `filters.{category,search,rows}`.
 *
 * Saat memuat, spinner kecil tampil di input dan overlay `TableLoadingOverlay`
 * tampil di area tabel.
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
    const items = services?.data ?? [];
    const links = services?.links ?? [];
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

    return (
        <Layout>
            <Head title="Daftar Harga" />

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
                    <CardContent className="space-y-4">
                        <TableLoadingOverlay loading={loading}>
                            {items.length === 0 ? (
                                <p className="py-8 text-center text-sm text-muted-foreground">
                                    Layanan tidak ditemukan.
                                </p>
                            ) : (
                                <>
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                {isUser && (
                                                    <TableHead className={cn(HEAD_CELL, 'w-12 text-center')}>
                                                        <span className="inline-flex items-center justify-center">
                                                            <Heart className="size-4" aria-hidden="true" />
                                                            <span className="sr-only">Favorit</span>
                                                        </span>
                                                    </TableHead>
                                                )}
                                                <TableHead className={HEAD_CELL}>ID</TableHead>
                                                <TableHead className={cn(HEAD_CELL, 'w-1/4')}>Layanan</TableHead>
                                                <TableHead className={HEAD_CELL}>Min</TableHead>
                                                <TableHead className={HEAD_CELL}>Maks</TableHead>
                                                <TableHead className={HEAD_CELL}>Harga</TableHead>
                                                <TableHead className={HEAD_CELL}>
                                                    <span className="inline-flex items-center gap-1">
                                                        Waktu Rata-Rata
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
                                                                <em>Waktu rata-rata</em> didasarkan pada 10 pesanan
                                                                terakhir dengan status pesanan <em>Success</em>.
                                                            </TooltipContent>
                                                        </Tooltip>
                                                    </span>
                                                </TableHead>
                                                <TableHead className={HEAD_CELL}>Aksi</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {items.map((service, index) => {
                                                const categoryName = service.category ?? '-';
                                                const previousCategory =
                                                    index > 0 ? (items[index - 1].category ?? '-') : null;
                                                const favorite = isServiceFavorite(service);

                                                return (
                                                    <Fragment key={service.id}>
                                                        {categoryName !== previousCategory && (
                                                            <TableRow className="hover:bg-transparent">
                                                                <TableCell
                                                                    colSpan={isUser ? 8 : 7}
                                                                    className="bg-primary/10 py-2 text-center font-semibold"
                                                                >
                                                                    {categoryName}
                                                                </TableCell>
                                                            </TableRow>
                                                        )}
                                                        <TableRow>
                                                            {isUser && (
                                                                <TableCell className="text-center">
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
                                                                </TableCell>
                                                            )}
                                                            <TableCell className="text-muted-foreground">
                                                                {service.id}
                                                            </TableCell>
                                                            <TableCell className="whitespace-normal">
                                                                <span className="font-medium">{service.name}</span>
                                                                {service.is_refill ? ' ♻️' : ''}
                                                            </TableCell>
                                                            <TableCell>{formatInteger(service.min)}</TableCell>
                                                            <TableCell>{formatInteger(service.max)}</TableCell>
                                                            <TableCell className="whitespace-nowrap">
                                                                Rp {formatInteger(service.price)}
                                                            </TableCell>
                                                            <TableCell className="whitespace-nowrap">
                                                                {service.average_time || '-'}
                                                            </TableCell>
                                                            <TableCell>
                                                                <Button
                                                                    size="sm"
                                                                    className="w-full"
                                                                    onClick={() => openDetail(service)}
                                                                >
                                                                    <ListChecks />
                                                                    Detail
                                                                </Button>
                                                            </TableCell>
                                                        </TableRow>
                                                    </Fragment>
                                                );
                                            })}
                                        </TableBody>
                                    </Table>

                                    <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                        {links.length > 0 && <PaginationLinks links={links} />}
                                        {typeof services?.total === 'number' && (
                                            <p className="text-sm text-muted-foreground">
                                                Menampilkan {formatInteger(services.from ?? 0)} sampai{' '}
                                                {formatInteger(services.to ?? services.total)} dari{' '}
                                                {formatInteger(services.total)} data.
                                            </p>
                                        )}
                                    </div>
                                </>
                            )}
                        </TableLoadingOverlay>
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
