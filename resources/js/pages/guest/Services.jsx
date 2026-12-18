import { Head, Link, usePage } from '@inertiajs/react';
import { Filter, ListChecks, Loader2, RotateCcw, Search, ShoppingCart, Tags } from 'lucide-react';
import { Fragment, useRef, useState } from 'react';
import TableLoadingOverlay from '../../components/table-loading-overlay.jsx';
import { Badge } from '../../components/ui/badge.jsx';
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
import useLiveFilterForm from '../../hooks/useLiveFilterForm.js';
import { cn } from '../../lib/utils.js';
import GuestLayout from '../../Layouts/GuestLayout.jsx';
import UserLayout from '../../Layouts/UserLayout.jsx';
import {
    ALL_SELECT_VALUE,
    cleanPageLabel,
    formatInteger,
    fromSelectValue,
    toSelectValue,
} from './_shared.js';

const SEARCH_DEBOUNCE_MS = 200;

function PaginationLinks({ links }) {
    return (
        <nav className="flex flex-wrap items-center gap-1" aria-label="Pagination daftar layanan">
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
 * Katalog layanan publik — presentasi Tailwind + shadcn (pola wuzzuser
 * service/index): Card filter, Card tabel dengan header per kategori, dan
 * pagination Laravel. Pencarian/ kategori memakai `useLiveFilterForm`
 * (debounce, `preserveUrl: true`) sehingga URL browser tidak berubah.
 */
export default function Services({ services, categories = [], filters = {} }) {
    const { auth } = usePage().props;
    const isUser = Boolean(auth?.user);
    const Layout = isUser ? UserLayout : GuestLayout;
    const items = services?.data ?? [];
    const links = services?.links ?? [];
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
                                            <TableHead className="w-16">ID</TableHead>
                                            <TableHead className="w-1/4">Layanan</TableHead>
                                            <TableHead>Harga</TableHead>
                                            <TableHead>Min</TableHead>
                                            <TableHead>Maks</TableHead>
                                            <TableHead className="text-right">Aksi</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {items.map((service, index) => {
                                            const categoryName = service.category?.name ?? '-';
                                            const previousCategory =
                                                index > 0 ? (items[index - 1].category?.name ?? '-') : null;

                                            return (
                                                <Fragment key={service.id}>
                                                    {categoryName !== previousCategory && (
                                                        <TableRow className="hover:bg-transparent">
                                                            <TableCell
                                                                colSpan={6}
                                                                className="bg-primary/10 py-2 text-center font-semibold"
                                                            >
                                                                {categoryName}
                                                            </TableCell>
                                                        </TableRow>
                                                    )}
                                                    <TableRow>
                                                        <TableCell className="text-muted-foreground">
                                                            {service.id}
                                                        </TableCell>
                                                        <TableCell className="whitespace-normal">
                                                            <div className="flex flex-wrap items-center gap-2">
                                                                <span className="font-medium">{service.name}</span>
                                                                {service.is_refill && (
                                                                    <Badge variant="secondary" className="gap-1">
                                                                        <RotateCcw className="size-3" aria-hidden="true" />
                                                                        Refill
                                                                    </Badge>
                                                                )}
                                                            </div>
                                                        </TableCell>
                                                        <TableCell className="whitespace-nowrap">
                                                            Rp {formatInteger(service.price)}
                                                        </TableCell>
                                                        <TableCell>{formatInteger(service.min)}</TableCell>
                                                        <TableCell>{formatInteger(service.max)}</TableCell>
                                                        <TableCell className="text-right">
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
                                            {formatInteger(services.to ?? 0)} dari {formatInteger(services.total)}{' '}
                                            data.
                                        </p>
                                    )}
                                </div>
                                </>
                            )}
                        </TableLoadingOverlay>
                    </CardContent>
                </Card>
            </div>
        </Layout>
    );
}
