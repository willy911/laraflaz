import { Head, Link, usePage } from '@inertiajs/react';
import {
    Calendar,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    Crown,
    Megaphone,
    MessageCircle,
    Newspaper,
    PiggyBank,
    ShoppingCart,
    Sparkles,
    Star,
    ThumbsUp,
    Users,
    Wallet,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import { Alert, AlertDescription, AlertTitle } from '../../components/ui/alert.jsx';
import { Badge } from '../../components/ui/badge.jsx';
import { Button, buttonVariants } from '../../components/ui/button.jsx';
import { Card, CardContent, CardFooter, CardHeader, CardTitle } from '../../components/ui/card.jsx';
import UserLayout from '../../Layouts/UserLayout.jsx';
import { cn } from '../../lib/utils.js';
import { formatInteger } from '../guest/_shared.js';

/**
 * Dashboard pengguna — layout mengikuti wuzzuser `pages/user/dashboard`:
 * kolom kiri sticky (kartu welcome gradient + statistik + tombol aksi +
 * kartu komunitas) dan kolom kanan (carousel banner manual, marquee
 * pesanan terbaru, accordion layanan rekomendasi/terlaris, kartu berita).
 *
 * Data & perilaku legacy Flazpedia tetap:
 * - alert "Penting!" dengan teks persis (displayName dari profile.full_name
 *   / username),
 * - Layanan Rekomendasi (buka default) & Layanan Terlaris Bulan Ini yang
 *   dapat dilipat (single-open, accordion manual tanpa dependency baru),
 * - banner Promosi (data banners tetap dirender, kini sebagai carousel),
 * - saldo (profile.balance), Total Pesanan (widgetOrder.rupiah + total),
 *   Total Deposit (widgetDeposit.rupiah + total), Level Akun (profile.level),
 * - Berita (infos): kategori, tanggal Indonesia, isi HTML legacy, tautan
 *   /info.
 *
 * Tombol pesan layanan memakai `/order?id={serviceId}` (query `id` dibaca
 * OrderController Flazpedia). Ikon memakai lucide-react; carousel,
 * marquee, dan accordion diimplementasikan dengan state React + CSS.
 */

const MONTHS_ID = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
const DAYS_ID = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];

/**
 * Membaca nilai switch config website (`'on'`/`''`) dengan fallback aman:
 * bila key belum ada (undefined/null), pakai fallback (default aktif).
 */
function isSwitchEnabled(value, fallback = true) {
    if (value === undefined || value === null) {
        return fallback;
    }

    return ['on', '1', 'true', 'yes'].includes(String(value).trim().toLowerCase());
}

function pad2(value) {
    return String(value).padStart(2, '0');
}

/**
 * Formatter tanggal Indonesia lokal meniru Lib::tanggal_indonesia CI:
 * "Hari ini, HH:mm WIB" / "Kemarin, HH:mm WIB" / "Hari, dd Mon yyyy - HH:mm WIB".
 * Nilai "Y-m-d H:i:s" dipecah manual agar tidak bergeser timezone browser.
 */
function formatTanggalIndonesia(value) {
    if (typeof value !== 'string' || !value.trim()) {
        return '-';
    }

    const match = value.trim().match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/);
    if (!match) {
        return value;
    }

    const [, year, month, day, hour = '00', minute = '00'] = match;
    const date = new Date(Number(year), Number(month) - 1, Number(day));
    if (Number.isNaN(date.getTime())) {
        return value;
    }

    const time = `${hour}:${minute}`;
    const dateString = `${year}-${month}-${day}`;

    const now = new Date();
    const todayString = `${now.getFullYear()}-${pad2(now.getMonth() + 1)}-${pad2(now.getDate())}`;
    const yesterday = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1);
    const yesterdayString = `${yesterday.getFullYear()}-${pad2(yesterday.getMonth() + 1)}-${pad2(yesterday.getDate())}`;

    if (dateString === todayString) {
        return `Hari ini, ${time} WIB`;
    }

    if (dateString === yesterdayString) {
        return `Kemarin, ${time} WIB`;
    }

    return `${DAYS_ID[date.getDay()]}, ${day} ${MONTHS_ID[Number(month) - 1]} ${year} - ${time} WIB`;
}

function categoryLabel(category) {
    if (category === null || category === undefined || category === '') {
        return '-';
    }

    // Setara ucwords() CI untuk label satu kata (info/service/dst.).
    return String(category)
        .toLowerCase()
        .split(' ')
        .map((word) => (word ? word.charAt(0).toUpperCase() + word.slice(1) : word))
        .join(' ');
}

function bannerSrc(image) {
    if (!image) {
        return null;
    }

    const value = String(image);
    if (value.startsWith('http://') || value.startsWith('https://') || value.startsWith('/')) {
        return value;
    }

    return `/${value}`;
}

function hideOnError(event) {
    event.currentTarget.style.display = 'none';
}

/**
 * Harga layanan: "Rp {price}" ditambah "/1K" bila layanan berbasis
 * quantity (max != 1) dan bukan bertipe Package/Custom Comments Package.
 */
function formatServicePrice(service) {
    const price = `Rp ${formatInteger(service?.price)}`;
    const max = Number(service?.max ?? 0);
    const type = String(service?.type ?? '').trim().toLowerCase();

    if (max !== 1 && type !== 'package' && type !== 'custom comments package') {
        return `${price} /1K`;
    }

    return price;
}

function StatRow({ icon: Icon, label, value, hint }) {
    return (
        <div className="flex min-w-0 items-center gap-3">
            <div className="flex min-w-0 flex-1 items-center gap-3">
                <span className="border-muted bg-muted relative flex h-10 w-10 shrink-0 items-center justify-center overflow-hidden rounded-full border">
                    <Icon className="text-primary h-5 w-5" aria-hidden="true" />
                </span>
                <div className="min-w-0 flex-1">
                    <p className="text-muted-foreground text-sm leading-none break-words">{label}</p>
                    <p className="text-sm font-medium break-words">{value}</p>
                    {hint ? (
                        <p className="text-muted-foreground mt-0.5 text-xs break-words">{hint}</p>
                    ) : null}
                </div>
            </div>
        </div>
    );
}

function SectionToggle({ icon: Icon, label, open, onToggle, controlsId }) {
    return (
        <button
            type="button"
            className="hover:bg-muted/50 flex w-full items-center justify-between gap-2 p-4 text-left text-sm font-medium transition-colors"
            onClick={onToggle}
            aria-expanded={open}
            aria-controls={controlsId}
        >
            <span className="flex items-center">
                <Icon className="mr-2 h-4 w-4" aria-hidden="true" />
                {label}
            </span>
            <ChevronDown
                className={cn('text-muted-foreground size-4 shrink-0 transition-transform', open && 'rotate-180')}
                aria-hidden="true"
            />
        </button>
    );
}

function BannerCarousel({ banners }) {
    const count = banners.length;
    const [index, setIndex] = useState(0);

    useEffect(() => {
        if (count <= 1) {
            return undefined;
        }

        const timer = window.setInterval(() => {
            setIndex((current) => (current + 1) % count);
        }, 3000);

        return () => window.clearInterval(timer);
    }, [count]);

    useEffect(() => {
        setIndex((current) => (current >= count ? 0 : current));
    }, [count]);

    if (count === 0) {
        return null;
    }

    const activeIndex = index >= count ? 0 : index;
    const active = banners[activeIndex] ?? banners[0];
    const src = bannerSrc(active?.image);

    const goPrev = () => setIndex((current) => (current - 1 + count) % count);
    const goNext = () => setIndex((current) => (current + 1) % count);

    const image = src ? (
        <img
            src={src}
            alt={`Banner ${activeIndex + 1}`}
            className="mx-auto max-h-[300px] w-full max-w-[400px] rounded-xl border object-contain shadow-sm"
            fetchPriority="high"
            onError={hideOnError}
        />
    ) : (
        <div className="bg-muted/20 text-muted-foreground mx-auto flex h-48 max-h-[300px] w-full max-w-[400px] items-center justify-center rounded-xl border text-sm shadow-sm">
            Banner
        </div>
    );

    return (
        <Card>
            <CardHeader className="pb-3">
                <CardTitle className="flex items-center gap-2 text-base">
                    <Megaphone className="size-4" aria-hidden="true" />
                    Promosi
                </CardTitle>
            </CardHeader>
            <CardContent>
                <div className="relative mx-auto w-full min-w-0 max-w-[400px]">
                    {active?.url ? (
                        <a
                            href={active.url}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="block w-full cursor-pointer transition-transform duration-200 hover:scale-[1.01]"
                        >
                            {image}
                        </a>
                    ) : (
                        image
                    )}

                    {count > 1 && (
                        <>
                            <Button
                                type="button"
                                variant="outline"
                                size="icon"
                                onClick={goPrev}
                                aria-label="Banner sebelumnya"
                                className="bg-background/80 absolute top-1/2 left-2 size-8 -translate-y-1/2 rounded-full"
                            >
                                <ChevronLeft />
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="icon"
                                onClick={goNext}
                                aria-label="Banner berikutnya"
                                className="bg-background/80 absolute top-1/2 right-2 size-8 -translate-y-1/2 rounded-full"
                            >
                                <ChevronRight />
                            </Button>
                        </>
                    )}
                </div>

                {count > 1 && (
                    <div className="mt-2 flex flex-wrap justify-center gap-1.5">
                        {banners.map((_, dotIndex) => (
                            <button
                                key={dotIndex}
                                type="button"
                                onClick={() => setIndex(dotIndex)}
                                aria-label={`Tampilkan banner ${dotIndex + 1}`}
                                aria-current={dotIndex === activeIndex ? 'true' : undefined}
                                className={cn(
                                    'h-2 rounded-full transition-all',
                                    dotIndex === activeIndex
                                        ? 'bg-primary w-5'
                                        : 'bg-muted-foreground/30 hover:bg-muted-foreground/60 w-2',
                                )}
                            />
                        ))}
                    </div>
                )}
            </CardContent>
        </Card>
    );
}

function ServiceCard({ service }) {
    const serviceId = service?.id ?? service?.service_id;
    const averageTime = String(service?.average_time ?? service?.time ?? '').trim();

    return (
        <Link
            href={`/order?id=${serviceId}`}
            className="hover:bg-primary/10 text-input-foreground hover:ring-primary hover:ring-offset-background relative flex min-h-[85px] w-full min-w-0 max-w-full cursor-pointer gap-4 rounded-lg border text-start shadow-sm duration-300 outline-none hover:ring-2 hover:ring-offset-2"
        >
            <span className="relative w-full min-w-0">
                <span className="divide-muted-foreground/10 flex h-full flex-col justify-between divide-y">
                    <div className="flex flex-col justify-start gap-1 p-3">
                        <span className="block text-[13px] font-semibold break-words">
                            #{serviceId} - {service?.name}
                        </span>
                        <div className="flex w-full items-center gap-2 md:gap-3">
                            <div>
                                <span className="text-primary flex items-center text-[12px] font-semibold md:text-[14px]">
                                    {formatServicePrice(service)}
                                </span>
                            </div>
                        </div>
                    </div>
                    <div className="from-muted to-muted/40 flex flex-wrap gap-1 rounded-b-xl bg-gradient-to-b p-2">
                        <Badge variant="outline" className="rounded-sm text-[10px]">
                            {service?.type || 'Default'}
                        </Badge>
                        {averageTime !== '' && (
                            <Badge variant="blue" className="rounded-sm text-[10px]">
                                {averageTime}
                            </Badge>
                        )}
                        {service?.is_refill && (
                            <Badge variant="green" className="rounded-sm text-[10px]">
                                Refill
                            </Badge>
                        )}
                        {service?.is_cancel && (
                            <Badge variant="red" className="rounded-sm text-[10px]">
                                Cancel
                            </Badge>
                        )}
                    </div>
                </span>
            </span>
        </Link>
    );
}

export default function UserDashboard({
    profile,
    widgetOrder,
    widgetDeposit,
    recomended = [],
    top = [],
    banners = [],
    infos = [],
    lastOrders = [],
}) {
    const page = usePage();
    const websiteConfig = page.props?.websiteConfig ?? {};
    const whatsappRaw = websiteConfig?.social_media_whatsapp;
    const whatsappUrl = typeof whatsappRaw === 'string' ? whatsappRaw.trim() : '';
    const showLastOrders = isSwitchEnabled(websiteConfig?.last_orders_marquee_show, true);

    const hasRecommended = recomended.length > 0;
    const hasTop = top.length > 0;
    const [openSection, setOpenSection] = useState(() =>
        hasRecommended ? 'recommended' : hasTop ? 'top' : null,
    );

    const toggleSection = (section) => {
        setOpenSection((current) => (current === section ? null : section));
    };

    const displayName = profile?.full_name || profile?.username || 'Pengguna';

    return (
        <UserLayout>
            <Head title="Dashboard" />

            <div className="min-w-0 max-w-full space-y-6">
                <Alert className="border-amber-200 bg-amber-50 text-amber-900">
                    <Megaphone className="size-4" aria-hidden="true" />
                    <AlertTitle>Penting!</AlertTitle>
                    <AlertDescription className="text-amber-900/90">
                        <p>
                            Halo {displayName}, Jangan chat ke nomor bot karna nomor bot tidak akan membalas pesan
                            apapun.
                            <br />
                            chat ke nomor admin yang sudah di sediakan atau klik tombol livechat whatsapp pada pojok
                            kanan bawah.
                            <br />
                            Terimakasih.
                        </p>
                    </AlertDescription>
                </Alert>

                <div className="grid min-w-0 grid-cols-1 items-start gap-6 xl:grid-cols-3">
                    <div className="min-w-0 space-y-6 xl:sticky xl:top-20 xl:col-span-1">
                        <Card>
                            <CardHeader className="from-primary to-foreground/40 relative overflow-hidden bg-gradient-to-r py-0">
                                <CardTitle className="py-0">
                                    <div className="flex min-w-0 flex-row items-center">
                                        <div className="min-w-0 w-7/12">
                                            <div className="p-2 text-white">
                                                <div className="text-base text-white">Selamat datang,</div>
                                                <span className="block text-sm break-words">{displayName}</span>
                                            </div>
                                        </div>
                                        <div className="w-5/12 shrink-0 self-end">
                                            <Sparkles
                                                className="ml-auto size-16 text-white/20"
                                                aria-hidden="true"
                                            />
                                        </div>
                                    </div>
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="py-3.5">
                                <div className="grid gap-4 pt-1">
                                    <StatRow
                                        icon={Wallet}
                                        label="Saldo"
                                        value={`Rp ${formatInteger(profile?.balance)}`}
                                    />
                                    <StatRow
                                        icon={ShoppingCart}
                                        label="Total Pesanan"
                                        value={`Rp ${formatInteger(widgetOrder?.rupiah)}`}
                                        hint={`${formatInteger(widgetOrder?.total)} pesanan`}
                                    />
                                    <StatRow
                                        icon={PiggyBank}
                                        label="Total Deposit"
                                        value={`Rp ${formatInteger(widgetDeposit?.rupiah)}`}
                                        hint={`${formatInteger(widgetDeposit?.total)} deposit`}
                                    />
                                    <StatRow
                                        icon={Crown}
                                        label="Level Akun"
                                        value={profile?.level || '-'}
                                    />
                                </div>
                            </CardContent>
                            <CardFooter className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                <Link
                                    href="/deposit/new"
                                    className={cn('w-full min-w-0', buttonVariants({ variant: 'success' }))}
                                >
                                    <Wallet className="size-4" aria-hidden="true" />
                                    Buat Deposit
                                </Link>
                                <Link
                                    href="/order"
                                    className={cn('w-full min-w-0', buttonVariants({ variant: 'default' }))}
                                >
                                    <ShoppingCart className="size-4" aria-hidden="true" />
                                    Buat Pesanan
                                </Link>
                            </CardFooter>
                        </Card>

                        {whatsappUrl !== '' && (
                            <Card>
                                <CardHeader>
                                    <CardTitle className="flex items-center gap-2">
                                        <Users className="size-4" aria-hidden="true" />
                                        Komunitas
                                    </CardTitle>
                                </CardHeader>
                                <CardContent>
                                    <p className="text-muted-foreground mb-4 text-sm">
                                        Bergabunglah dengan komunitas kami untuk mendapatkan informasi terbaru, promo,
                                        dan bantuan.
                                    </p>
                                    <div className="flex flex-col gap-3 sm:flex-row">
                                        <a
                                            href={whatsappUrl}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className={cn('w-full', buttonVariants({ variant: 'success' }))}
                                        >
                                            <MessageCircle className="size-4" aria-hidden="true" />
                                            WhatsApp
                                        </a>
                                    </div>
                                </CardContent>
                            </Card>
                        )}
                    </div>

                    <div className="min-w-0 space-y-5 xl:col-span-2">
                        <BannerCarousel banners={banners} />

                        {showLastOrders && lastOrders.length > 0 && (
                            <div className="relative w-full min-w-0 max-w-full overflow-hidden">
                                <div className="animate-marquee flex w-max">
                                    {[0, 1].map((copyIndex) => (
                                        <div
                                            key={copyIndex}
                                            className="flex shrink-0 gap-1.5 pr-1.5"
                                            aria-hidden={copyIndex === 1 ? true : undefined}
                                        >
                                            {lastOrders.map((order, index) => (
                                                <Alert
                                                    key={`${copyIndex}-${order?.user ?? 'User'}-${order?.service ?? ''}-${index}`}
                                                    className="border-primary/20 bg-primary/5 w-max min-w-fit shrink-0 whitespace-nowrap shadow-sm"
                                                >
                                                    <AlertDescription className="flex items-center gap-2 whitespace-nowrap">
                                                        <span className="bg-primary size-2 animate-pulse rounded-full" />
                                                        <span>
                                                            <span className="text-primary font-semibold">
                                                                {order?.user ?? 'User'}
                                                            </span>{' '}
                                                            baru saja memesan{' '}
                                                            <span className="text-primary font-semibold">
                                                                {order?.service ?? ''}
                                                            </span>
                                                        </span>
                                                    </AlertDescription>
                                                </Alert>
                                            ))}
                                        </div>
                                    ))}
                                </div>
                            </div>
                        )}

                        {(hasRecommended || hasTop) && (
                            <Card>
                                <CardContent className="p-0">
                                    {hasRecommended && (
                                        <div>
                                            <SectionToggle
                                                icon={ThumbsUp}
                                                label="Layanan Rekomendasi"
                                                open={openSection === 'recommended'}
                                                onToggle={() => toggleSection('recommended')}
                                                controlsId="layanan-rekomendasi"
                                            />
                                            {openSection === 'recommended' && (
                                                <div
                                                    id="layanan-rekomendasi"
                                                    className="max-h-[300px] overflow-y-auto xl:max-h-[380px]"
                                                >
                                                    <div className="grid min-w-0 grid-cols-1 gap-4 border-t px-4 pt-4 pb-4">
                                                        {recomended.map((service, index) => (
                                                            <ServiceCard
                                                                key={`${service?.service_id ?? service?.id}-${index}`}
                                                                service={service}
                                                            />
                                                        ))}
                                                    </div>
                                                </div>
                                            )}
                                        </div>
                                    )}

                                    {hasTop && (
                                        <div className={cn(hasRecommended && 'border-t')}>
                                            <SectionToggle
                                                icon={Star}
                                                label="Layanan Terlaris Bulan Ini"
                                                open={openSection === 'top'}
                                                onToggle={() => toggleSection('top')}
                                                controlsId="layanan-terlaris"
                                            />
                                            {openSection === 'top' && (
                                                <div
                                                    id="layanan-terlaris"
                                                    className="max-h-[300px] overflow-y-auto xl:max-h-[380px]"
                                                >
                                                    <div className="grid min-w-0 grid-cols-1 gap-4 border-t px-4 pt-4 pb-4">
                                                        {top.map((service, index) => (
                                                            <ServiceCard
                                                                key={`${service?.id ?? index}-${index}`}
                                                                service={service}
                                                            />
                                                        ))}
                                                    </div>
                                                </div>
                                            )}
                                        </div>
                                    )}
                                </CardContent>
                            </Card>
                        )}

                        {infos.length > 0 && (
                            <Card>
                                <CardHeader>
                                    <CardTitle>
                                        <div className="flex items-center gap-2">
                                            <Newspaper className="size-4" aria-hidden="true" />
                                            Berita Terbaru
                                        </div>
                                    </CardTitle>
                                </CardHeader>
                                <CardContent>
                                    {infos.map((info, index) => (
                                        <div
                                            key={index}
                                            className="bg-primary/10 mb-4 min-w-0 rounded-xl border p-4 text-wrap break-words shadow-sm last:mb-0"
                                        >
                                            <div className="flex flex-wrap gap-2">
                                                <Button type="button" className="h-7 rounded-md text-xs">
                                                    <Calendar className="size-3.5" aria-hidden="true" />
                                                    {formatTanggalIndonesia(info?.created_at)}
                                                </Button>
                                                <Button type="button" className="h-7 rounded-md text-xs">
                                                    <Newspaper className="size-3.5" aria-hidden="true" />
                                                    {categoryLabel(info?.category)}
                                                </Button>
                                            </div>
                                            <div
                                                className="prose prose-sm pt-2 text-sm break-words [&_a]:text-primary [&_a]:underline [&_ul]:list-inside [&_ul]:list-disc"
                                                dangerouslySetInnerHTML={{ __html: info?.content ?? '' }}
                                            />
                                        </div>
                                    ))}
                                    <Button asChild className="w-full">
                                        <Link href="/info">Tampilkan lebih banyak</Link>
                                    </Button>
                                </CardContent>
                            </Card>
                        )}
                    </div>
                </div>
            </div>
        </UserLayout>
    );
}
