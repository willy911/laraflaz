import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { Calendar, ChevronDown, ChevronLeft, ChevronRight, Check, Clock, Droplet, Info, Medal, ShoppingCart } from 'lucide-react';
import { useState } from 'react';

import { Alert, AlertDescription } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button, buttonVariants } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import UserLayout from '../../../Layouts/UserLayout.jsx';
import { cn, formatRupiah } from '../../../lib/utils.js';

/**
 * Child panel user — port tampilan CI `public/childpanel/index`
 * (shell vertical): kartu Form Pemesanan Child Panel (info ketentuan,
 * field Domain/Admin Username/Admin Password/Konfirmasi Password, badge
 * Biaya Setup, tombol Submit), kartu Informasi Child Panel dengan accordion,
 * dan kartu LIST CHILDPANEL dengan tabel.
 *
 * Handler/props dipertahankan persis: props { childpanels, setupPrice },
 * form POST /childpanel (domain, child_username, child_pass, child_pass2),
 * state accordion openPanel, serta pemakaian websiteConfig.title.
 *
 * Gaya Tailwind + shadcn; ikon dekoratif memakai lucide-react.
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

/** Mapping warna status existing ke varian Badge shadcn. */
const STATUS_VARIANTS = {
    Pending: 'amber',
    Activated: 'green',
};

function FieldError({ children }) {
    if (!children) {
        return null;
    }

    return <p className="text-sm text-destructive">{children}</p>;
}

export default function ChildPanelIndex({ childpanels, setupPrice = 250000 }) {
    const { websiteConfig } = usePage().props;
    const websiteTitle = websiteConfig?.title || 'Flazpedia';
    const [openPanel, setOpenPanel] = useState(0);

    const items = Array.isArray(childpanels) ? childpanels : (childpanels?.data ?? []);
    const links = Array.isArray(childpanels) ? [] : (childpanels?.links ?? []);
    const hasPagination = links.length > 2;
    const prevLink = links.find((link) => link.label?.includes('Previous') || link.label?.includes('Sebelumnya'));
    const nextLink = links.find((link) => link.label?.includes('Next') || link.label?.includes('Berikutnya'));

    const form = useForm({
        domain: '',
        child_username: '',
        child_pass: '',
        child_pass2: '',
    });

    const submit = (event) => {
        event.preventDefault();
        form.post('/childpanel', {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    const accordionItems = [
        {
            icon: Medal,
            title: 'Kami akan membantu Anda memiliki layanan SMM dan mulai bisnis smm panel.',
            body: <p>Smm Panel bisa menjadi sumber penghasilan utama Anda</p>,
        },
        {
            icon: Calendar,
            title: 'Buat Child Panel',
            body: (
                <ul className="list-inside list-disc space-y-1">
                    <li>
                        Child panel adalah salinan dari panel utama. Anda akan mendapatkan hasil dari markup harga di panel
                        Anda.
                    </li>
                    <li>Sudah dikonfigurasi dan siap pakai.</li>
                    <li>
                        Pesanan otomatis diproses oleh <b>{websiteTitle}</b>.
                    </li>
                    <li>Keuntungan 100% milik Anda, tanpa potongan.</li>
                </ul>
            ),
        },
        {
            icon: Droplet,
            title: 'Hasilkan uang tanpa khawatir',
            body: (
                <ul className="list-inside list-disc space-y-1">
                    <li>
                        <b>Kami akan menangani semua kesulitan.</b> Anda hanya perlu mencari pelanggan untuk order di panel
                        Anda.
                    </li>
                    <li>
                        <b>Pengelolaan mudah.</b> Nama domain, nama panel, metode pembayaran sepenuhnya milik Anda.
                    </li>
                    <li>
                        <b>Dukungan penuh dari tim kami.</b>
                    </li>
                    <li>
                        <b>Lebih hemat dan menguntungkan daripada membuat sendiri.</b>
                    </li>
                </ul>
            ),
        },
    ];

    return (
        <UserLayout>
            <Head title="Child Panel" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-semibold tracking-tight">Child Panel</h1>
                    <p className="text-sm text-muted-foreground">
                        Pesan child panel sendiri dan kelola daftar panel milik Anda.
                    </p>
                </div>

                <div className="grid grid-cols-1 items-start gap-4 lg:grid-cols-2">
                    <Card>
                        <form onSubmit={submit} noValidate>
                            <CardHeader>
                                <CardTitle className="flex items-center gap-2 text-base">
                                    <ShoppingCart className="size-4 text-primary" aria-hidden="true" />
                                    Form Pemesanan Child Panel
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-4">
                                <Alert className="border-blue-200 bg-blue-50 text-blue-900">
                                    <Info className="size-4 text-blue-600" aria-hidden="true" />
                                    <AlertDescription className="text-blue-900/90">
                                        <ul className="list-inside list-disc space-y-1">
                                            <li>Wajib memiliki domain aktif sendiri.</li>
                                            <li>Nameserver akan diberikan setelah pemesanan.</li>
                                            <li>
                                                Child panel akan terhubung otomatis ke akun <b>{websiteTitle}</b>.
                                            </li>
                                            <li>Proses maksimal 1x24 jam.</li>
                                            <li>Konfirmasi ke admin setelah order.</li>
                                        </ul>
                                    </AlertDescription>
                                </Alert>

                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div className="grid gap-2">
                                        <Label htmlFor="childpanel-domain" isRequired>
                                            Domain
                                        </Label>
                                        <Input
                                            id="childpanel-domain"
                                            type="text"
                                            value={form.data.domain}
                                            onChange={(event) => form.setData('domain', event.target.value)}
                                            placeholder="contoh: panelanda.com"
                                            autoComplete="off"
                                            required
                                            aria-invalid={Boolean(form.errors.domain)}
                                        />
                                        <FieldError>{form.errors.domain}</FieldError>
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="childpanel-username" isRequired>
                                            Admin Username
                                        </Label>
                                        <Input
                                            id="childpanel-username"
                                            type="text"
                                            value={form.data.child_username}
                                            onChange={(event) => form.setData('child_username', event.target.value)}
                                            placeholder="Minimal 5 karakter"
                                            autoComplete="off"
                                            required
                                            aria-invalid={Boolean(form.errors.child_username)}
                                        />
                                        <FieldError>{form.errors.child_username}</FieldError>
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="childpanel-pass" isRequired>
                                            Admin Password
                                        </Label>
                                        <Input
                                            id="childpanel-pass"
                                            type="password"
                                            value={form.data.child_pass}
                                            onChange={(event) => form.setData('child_pass', event.target.value)}
                                            placeholder="Masukkan Password"
                                            autoComplete="new-password"
                                            required
                                            aria-invalid={Boolean(form.errors.child_pass)}
                                        />
                                        <FieldError>{form.errors.child_pass}</FieldError>
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="childpanel-pass2" isRequired>
                                            Konfirmasi Password
                                        </Label>
                                        <Input
                                            id="childpanel-pass2"
                                            type="password"
                                            value={form.data.child_pass2}
                                            onChange={(event) => form.setData('child_pass2', event.target.value)}
                                            placeholder="Ulangi Password"
                                            autoComplete="new-password"
                                            required
                                            aria-invalid={Boolean(form.errors.child_pass2)}
                                        />
                                        <FieldError>{form.errors.child_pass2}</FieldError>
                                    </div>
                                </div>

                                <div className="flex flex-wrap items-center justify-between gap-3 border-t pt-4">
                                    <Badge variant="default" className="rounded-md px-3 py-1 text-sm">
                                        Biaya Setup {formatRupiah(setupPrice)}
                                    </Badge>
                                    <Button type="submit" disabled={form.processing}>
                                        <Check className="size-4" aria-hidden="true" />
                                        {form.processing ? 'Memproses…' : 'Submit'}
                                    </Button>
                                </div>
                            </CardContent>
                        </form>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2 text-base">
                                <Info className="size-4 text-primary" aria-hidden="true" />
                                Informasi Child Panel
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <h3 className="text-primary text-center text-base font-bold">
                                Menjadi Mitra {websiteTitle} Rp 0 /Bulan.
                            </h3>

                            <div className="overflow-hidden rounded-lg border">
                                {accordionItems.map((item, index) => {
                                    const open = openPanel === index;
                                    const Icon = item.icon;

                                    return (
                                        <div key={item.title} className="border-b last:border-b-0">
                                            <button
                                                type="button"
                                                onClick={() => setOpenPanel(open ? -1 : index)}
                                                aria-expanded={open}
                                                className="hover:bg-muted/50 flex w-full items-center justify-between gap-2 p-4 text-left text-sm font-medium transition-colors"
                                            >
                                                <span className="flex items-center gap-2">
                                                    <Icon className="size-4 text-primary" aria-hidden="true" />
                                                    {item.title}
                                                </span>
                                                <ChevronDown
                                                    className={cn(
                                                        'text-muted-foreground size-4 shrink-0 transition-transform',
                                                        open && 'rotate-180',
                                                    )}
                                                    aria-hidden="true"
                                                />
                                            </button>
                                            {open && (
                                                <div className="text-muted-foreground border-t px-4 py-3 text-sm">{item.body}</div>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>

                            <h3 className="text-primary text-center text-base font-bold">
                                Sebuah panel SMM kecil bisa hasilkan 10 Juta / bulan
                            </h3>
                        </CardContent>
                    </Card>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-base">
                            <Clock className="size-4 text-primary" aria-hidden="true" />
                            LIST CHILDPANEL
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <div className="overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead scope="col" className="uppercase">
                                            ID
                                        </TableHead>
                                        <TableHead scope="col" className="uppercase">
                                            Domain
                                        </TableHead>
                                        <TableHead scope="col" className="uppercase">
                                            Username Admin
                                        </TableHead>
                                        <TableHead scope="col" className="uppercase">
                                            Status
                                        </TableHead>
                                        <TableHead scope="col" className="uppercase">
                                            Tanggal/Waktu
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {items.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan={5} className="py-8 text-center text-sm text-muted-foreground">
                                                Belum ada pesanan
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        items.map((row) => (
                                            <TableRow key={row.id}>
                                                <TableCell>{row.id}</TableCell>
                                                <TableCell className="whitespace-normal">{row.domain}</TableCell>
                                                <TableCell className="whitespace-normal">{row.child_username}</TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    <Badge
                                                        variant={STATUS_VARIANTS[row.status] ?? 'secondary'}
                                                        className="rounded-md"
                                                    >
                                                        {row.status}
                                                    </Badge>
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">{formatDate(row.created_at)}</TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>
                        </div>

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
                    </CardContent>
                </Card>
            </div>
        </UserLayout>
    );
}
