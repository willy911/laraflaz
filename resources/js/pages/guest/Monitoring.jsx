import { Head, Link, usePage } from '@inertiajs/react';
import { Activity, AlertTriangle, Info, Loader2, Search, ShoppingCart } from 'lucide-react';
import { useRef, useState } from 'react';
import ServiceDetailDialog from '../../components/service/ServiceDetailDialog.jsx';
import TableLoadingOverlay from '../../components/table-loading-overlay.jsx';
import { Alert, AlertDescription, AlertTitle } from '../../components/ui/alert.jsx';
import { Badge } from '../../components/ui/badge.jsx';
import { Button } from '../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card.jsx';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '../../components/ui/dialog.jsx';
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
    formatDurationCI,
    formatInteger,
    formatTanggalIndonesia,
    fromSelectValue,
    toSelectValue,
} from './_shared.js';

const HEAD_CELL = 'text-xs font-medium uppercase tracking-wide text-muted-foreground';
const SEARCH_DEBOUNCE_MS = 200;

/**
 * Monitoring Layanan — presentasi Tailwind + shadcn (pola wuzzuser service
 * monitoring: Card + tabel, dialog info). Tanggal ala
 * `Lib::tanggal_indonesia()`, durasi ala diff CI
 * `%a HARI %h JAM %i MENIT %s DETIK`. Pencarian live memakai
 * `useLiveFilterForm` (debounce singkat, `preserveUrl: true`); perubahan
 * Kategori/Jumlah Baris dikirim eksplisit via `submitNow`. Tombol cart
 * (khusus user login) menuju order single, dan ID layanan maupun nama
 * layanan membuka dialog detail bersama.
 */
export default function Monitoring({
    enabled = false,
    rows = [],
    categories = [],
    filters = {},
    rowsOptions = [10, 25, 50, 100],
}) {
    const { auth } = usePage().props;
    const isUser = Boolean(auth?.user);
    const Layout = isUser ? UserLayout : GuestLayout;
    const [category, setCategory] = useState(filters?.category ? String(filters.category) : '');
    const [limit, setLimit] = useState(filters?.rows ? String(filters.rows) : '50');
    const [infoOpen, setInfoOpen] = useState(false);
    const [selectedService, setSelectedService] = useState(null);

    // Hook live-filter: submit via FormData tanpa mengubah URL browser.
    const { formRef, loading, onSubmit, onChange, submitNow } = useLiveFilterForm({
        action: '/monitoring',
        debounce: SEARCH_DEBOUNCE_MS,
    });

    // Nilai kategori/rows disimpan di hidden input uncontrolled agar langsung
    // terbaca FormData saat submitNow dipanggil pada handler yang sama.
    const categoryInputRef = useRef(null);
    const rowsInputRef = useRef(null);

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
        setLimit(next);

        if (rowsInputRef.current) {
            rowsInputRef.current.value = next;
        }

        submitNow();
    };

    // Handler bersama untuk membuka detail layanan dari ID maupun nama layanan.
    const openServiceDetail = (row) => {
        setSelectedService({
            id: row.service_id,
            name: row.service_name,
            category: '-',
        });
    };

    return (
        <Layout>
            <Head title="Monitoring Layanan" />

            <div className={cn('space-y-6', !isUser && 'mx-auto w-full max-w-7xl px-4 py-8')}>
                <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div className="space-y-1">
                        <h1 className="text-2xl font-semibold tracking-tight md:text-3xl">Monitoring Layanan</h1>
                        <p className="text-sm text-muted-foreground">
                            Pantau kecepatan proses pesanan terakhir dari layanan yang tersedia.
                        </p>
                    </div>
                    <Button variant="default" onClick={() => setInfoOpen(true)} className="w-full sm:w-auto bg-amber-500 text-white hover:bg-amber-600">
                        <Info />
                        Informasi Monitoring
                    </Button>
                </div>

                <Dialog open={infoOpen} onOpenChange={setInfoOpen}>
                    <DialogContent className="sm:max-w-2xl">
                        <DialogHeader>
                            <DialogTitle className="flex items-center gap-2">
                                <Info className="size-4 text-primary" aria-hidden="true" />
                                Informasi Monitoring
                            </DialogTitle>
                            <DialogDescription>
                                Penjelasan singkat mengenai data waktu proses pada halaman ini.
                            </DialogDescription>
                        </DialogHeader>

                        <div className="space-y-4">
                            <Alert className="border-primary/30 bg-primary/5">
                                <Info aria-hidden="true" />
                                <AlertDescription className="text-foreground">
                                    Layanan dibawah ini adalah layanan yang Success dikerjakan oleh server dengan
                                    rentang waktu yang cepat. Sehingga layanan dibawah ini sangat direkomendasikan
                                    untuk di pesan.
                                </AlertDescription>
                            </Alert>

                            <Alert className="border-amber-500/40 bg-amber-500/10 [&>svg]:text-amber-600">
                                <AlertTriangle aria-hidden="true" />
                                <AlertTitle>Informasi Untuk Monitoring Layanan !</AlertTitle>
                                <AlertDescription>
                                    <ul className="list-inside list-disc space-y-1">
                                        <li>
                                            Fitur ini dibuat untuk pengguna yang ini melihat kecepatan{' '}
                                            <b>waktu proses</b> pesanan pada layanan.
                                        </li>
                                        <li>
                                            <b>Waktu proses</b> yang terdapat dibawah ini merupakan 1 pesanan
                                            terakhir dari layanan tersebut.
                                        </li>
                                        <li>
                                            <b>Waktu proses</b> yang terdapat dibawah ini bukan{' '}
                                            <b>waktu rata-rata</b>, Anda bisa melihat pada halaman Daftar Layanan
                                            untuk melihat <b>waktu rata-rata</b> pada tiap layanan.
                                        </li>
                                    </ul>
                                </AlertDescription>
                            </Alert>
                        </div>

                        <DialogFooter>
                            <Button variant="outline" onClick={() => setInfoOpen(false)}>
                                Tutup
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>

                {!enabled && (
                    <Alert className="border-amber-500/40 bg-amber-500/10 [&>svg]:text-amber-600">
                        <AlertTriangle aria-hidden="true" />
                        <AlertDescription>
                            Fitur monitoring sedang dinonaktifkan oleh pengelola situs.
                        </AlertDescription>
                    </Alert>
                )}

                <Card className="shadow-sm">
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-base">
                            <Activity className="size-4 text-primary" aria-hidden="true" />
                            Monitoring Layanan
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <form
                            ref={formRef}
                            onSubmit={onSubmit}
                            onChange={onChange}
                            className="space-y-3"
                        >
                            <input
                                ref={categoryInputRef}
                                type="hidden"
                                name="category"
                                defaultValue={category}
                            />
                            <input ref={rowsInputRef} type="hidden" name="rows" defaultValue={limit} />
                            <div className="relative">
                                <Label htmlFor="monitoring-search" className="sr-only">
                                    Cari ID / Nama Layanan
                                </Label>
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
                                    name="search"
                                    id="monitoring-search"
                                    className="pl-9"
                                    maxLength={30}
                                    placeholder="Cari ID / Nama Layanan..."
                                    defaultValue={filters?.search ?? ''}
                                    onKeyDown={(event) => {
                                        if (event.key === 'Enter') {
                                            event.preventDefault();
                                            submitNow();
                                        }
                                    }}
                                    autoComplete="off"
                                />
                            </div>

                            <div className="grid gap-3 sm:grid-cols-[1fr_auto]">
                                {/* Perubahan Kategori dikirim eksplisit via submitNow;
                                    stopPropagation mencegah event change Radix memicu
                                    debounce form (tidak double submit). */}
                                <div
                                    className="grid gap-2"
                                    onChange={(event) => event.stopPropagation()}
                                >
                                    <Label htmlFor="monitoring-category">Kategori</Label>
                                    <Select
                                        value={toSelectValue(category)}
                                        onValueChange={applyCategory}
                                    >
                                        <SelectTrigger id="monitoring-category">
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
                                <div
                                    className="grid gap-2 sm:w-40"
                                    onChange={(event) => event.stopPropagation()}
                                >
                                    <Label htmlFor="monitoring-rows">Jumlah Baris</Label>
                                    <Select value={String(limit)} onValueChange={applyRows}>
                                        <SelectTrigger id="monitoring-rows">
                                            <SelectValue placeholder="Jumlah baris" />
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
                            </div>
                        </form>

                        <TableLoadingOverlay loading={loading}>
                            {rows.length === 0 ? (
                                <p className="py-8 text-center text-sm text-muted-foreground">
                                    Belum ada pesanan sukses yang cocok.
                                </p>
                            ) : (
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead className={HEAD_CELL}>Layanan</TableHead>
                                            <TableHead className={HEAD_CELL}>Waktu Mulai</TableHead>
                                            <TableHead className={HEAD_CELL}>Waktu Proses</TableHead>
                                            <TableHead className={HEAD_CELL}>Waktu Selesai</TableHead>
                                            <TableHead className={HEAD_CELL}>Jumlah</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {rows.map((row, index) => {
                                            const serviceName =
                                                row.service_name == null
                                                    ? ''
                                                    : String(row.service_name).trim();
                                            const hasServiceName =
                                                serviceName !== '' && serviceName !== '-';

                                            return (
                                            <TableRow key={`${row.service_id}-${row.created_at}-${index}`}>
                                                <TableCell className="whitespace-normal">
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        {isUser && (
                                                            <Button
                                                                asChild
                                                                size="sm"
                                                                variant="default"
                                                                className="bg-emerald-600 text-white hover:bg-emerald-700"
                                                                aria-label={`Pesan layanan ${row.service_id}`}
                                                            >
                                                                <Link href={`/order?id=${row.service_id}`}>
                                                                    <ShoppingCart />
                                                                </Link>
                                                            </Button>
                                                        )}
                                                        <Badge
                                                            asChild
                                                            variant="blue"
                                                            className="cursor-pointer hover:brightness-110"
                                                        >
                                                            <button
                                                                type="button"
                                                                aria-label={`Lihat detail layanan ${row.service_id}`}
                                                                onClick={() => openServiceDetail(row)}
                                                            >
                                                                {row.service_id ?? '-'}
                                                            </button>
                                                        </Badge>
                                                        {hasServiceName ? (
                                                            <button
                                                                type="button"
                                                                className="cursor-pointer text-left font-medium whitespace-normal text-primary hover:underline"
                                                                aria-label={`Lihat detail layanan ${serviceName}`}
                                                                onClick={() => openServiceDetail(row)}
                                                            >
                                                                {serviceName}
                                                            </button>
                                                        ) : (
                                                            <span>{serviceName || '-'}</span>
                                                        )}
                                                    </div>
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    {formatTanggalIndonesia(row.created_at)}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    {formatDurationCI(row.duration_seconds)}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    {formatTanggalIndonesia(row.updated_at)}
                                                </TableCell>
                                                <TableCell>{formatInteger(row.quantity)}</TableCell>
                                            </TableRow>
                                            );
                                        })}
                                    </TableBody>
                                </Table>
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
