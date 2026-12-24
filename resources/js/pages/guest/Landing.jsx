import { Head, Link, usePage } from '@inertiajs/react';
import {
    ArrowRight,
    BadgeCheck,
    ChevronDown,
    Clock,
    Headphones,
    LayoutDashboard,
    LifeBuoy,
    LogIn,
    Quote,
    ShoppingBag,
    Star,
    Trophy,
    UserPlus,
} from 'lucide-react';
import { useState } from 'react';
import { Avatar, AvatarFallback, AvatarImage } from '../../components/ui/avatar.jsx';
import { Badge } from '../../components/ui/badge.jsx';
import { Button } from '../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card.jsx';
import { Separator } from '../../components/ui/separator.jsx';
import { brandThemeStyle, cn } from '../../lib/utils.js';
import GuestLayout from '../../Layouts/GuestLayout.jsx';
import { formatRupiah } from './_shared.js';

const IMAGE_EXTENSION = /\.(png|jpe?g|webp|gif|avif|svg)([?#].*)?$/i;

function textOf(value) {
    return typeof value === 'string' ? value.trim() : '';
}

/**
 * Serialisasi object ke JSON untuk JSON-LD di dalam tag <script>.
 * Escape karakter yang bisa menutup/mengganggu tag agar aman dari XSS.
 */
function serializeJsonLd(data) {
    return JSON.stringify(data)
        .replace(/</g, '\\u003c')
        .replace(/>/g, '\\u003e')
        .replace(/&/g, '\\u0026');
}

function applyPlaceholders(text, siteTitle) {
    return text
        .replaceAll('{{ WEBSITE_TITLE }}', siteTitle)
        .replaceAll('{{ DATE_NOW }}', String(new Date().getFullYear()));
}

/**
 * Render nilai config sebagai teks polos: tag HTML dibuang (bukan
 * di-inject), placeholder {{ WEBSITE_TITLE }}/{{ DATE_NOW }} ala
 * landing lama tetap diganti.
 */
function toPlainText(value, siteTitle) {
    if (value === null || value === undefined) {
        return '';
    }

    return applyPlaceholders(String(value), siteTitle)
        .replace(/<br\s*\/?>/gi, '\n')
        .replace(/<\/(p|div|li|h[1-6])\s*>/gi, '\n\n')
        .replace(/<[^>]*>/g, '')
        .replace(/&nbsp;/gi, ' ')
        .replace(/&#39;|&apos;/gi, "'")
        .replace(/&quot;/gi, '"')
        .replace(/&lt;/gi, '<')
        .replace(/&gt;/gi, '>')
        .replace(/&amp;/gi, '&')
        .replace(/[ \t]+/g, ' ')
        .replace(/\n{3,}/g, '\n\n')
        .trim();
}

function parseList(value) {
    if (Array.isArray(value)) {
        return value.map((item) => String(item ?? ''));
    }

    if (typeof value !== 'string' || value.trim() === '') {
        return [];
    }

    try {
        const parsed = JSON.parse(value);

        if (Array.isArray(parsed)) {
            return parsed.map((item) => String(item ?? ''));
        }

        if (typeof parsed === 'string' && parsed.trim() !== '') {
            return [parsed];
        }

        return [];
    } catch {
        return [value];
    }
}

function configNumber(value) {
    if (value === null || value === undefined) {
        return null;
    }

    const cleaned = String(value).trim().replace(/[.,\s]/g, '');

    if (!/^\d+$/.test(cleaned)) {
        return null;
    }

    const parsed = Number.parseInt(cleaned, 10);

    return Number.isFinite(parsed) ? parsed : null;
}

function resolveStat(configValue, statValue) {
    const fromConfig = configNumber(configValue);

    if (fromConfig !== null) {
        return fromConfig;
    }

    const fromStats = configNumber(statValue);

    return fromStats ?? 0;
}

function formatNumber(value) {
    return Number(value ?? 0).toLocaleString('id-ID');
}

function formatLandingServicePrice(service) {
    const price = formatRupiah(service?.price);
    const max = Number(service?.max ?? 0);
    const type = String(service?.type ?? '').trim().toLowerCase();

    if (max !== 1 && type !== 'package' && type !== 'custom comments package') {
        return `${price}/1.000`;
    }

    return price;
}

function normalizeHeaderImage(value) {
    const src = textOf(value);

    if (src === '' || /[\s"'<>\\]/.test(src) || /^(javascript|data|blob):/i.test(src)) {
        return null;
    }

    if (/^https?:\/\//i.test(src)) {
        try {
            new URL(src);
        } catch {
            return null;
        }

        return IMAGE_EXTENSION.test(src) ? src : null;
    }

    if (src.startsWith('//')) {
        return null;
    }

    if (!IMAGE_EXTENSION.test(src)) {
        return null;
    }

    // Path relatif warisan CI (mis. assets/upload/...) disajikan dari root.
    return src.startsWith('/') ? src : `/${src}`;
}

/**
 * URL absolut logo situs untuk JSON-LD, mengikuti pola
 * GuestLayout.resolveBrandImage: URL http(s) dipakai apa adanya, path yang
 * diawali '/' dipertahankan, selain itu fallback ke /images/brand/<file>.
 * Path relatif hanya dijadikan absolut bila origin tersedia; tanpa origin
 * (mis. SSR) kembalian null agar tidak menghasilkan URL yang tidak valid.
 */
function resolveSiteLogoUrl(value, origin) {
    const raw = textOf(value);

    if (raw === '' || /[\s"'<>\\]/.test(raw) || /^(javascript|data|blob):/i.test(raw)) {
        return null;
    }

    let path;

    if (/^https?:\/\//i.test(raw)) {
        path = raw;
    } else if (raw.startsWith('//')) {
        return null;
    } else if (raw.startsWith('/')) {
        path = raw;
    } else {
        const fileName = raw.split('/').pop();

        if (!fileName) {
            return null;
        }

        path = `/images/brand/${fileName}`;
    }

    if (/^https?:\/\//i.test(path)) {
        try {
            const parsed = new URL(path);

            return parsed.protocol === 'http:' || parsed.protocol === 'https:' ? path : null;
        } catch {
            return null;
        }
    }

    if (!origin) {
        return null;
    }

    try {
        const parsed = new URL(`${origin}${path}`);

        return parsed.protocol === 'http:' || parsed.protocol === 'https:' ? parsed.href : null;
    } catch {
        return null;
    }
}

/**
 * Kumpulkan URL media sosial untuk `sameAs`: hanya URL http(s) valid yang
 * tidak duplikat; nilai kosong / nomor WhatsApp polos dibuang.
 */
function collectSameAsUrls(values) {
    const seen = new Set();
    const urls = [];

    values.forEach((value) => {
        const url = textOf(value);

        if (!/^https?:\/\//i.test(url) || seen.has(url)) {
            return;
        }

        try {
            const parsed = new URL(url);

            if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
                return;
            }
        } catch {
            return;
        }

        seen.add(url);
        urls.push(url);
    });

    return urls;
}

/**
 * Halaman beranda publik — presentasi Tailwind + shadcn (pola wuzzuser)
 * dengan identitas Flazpedia. Seluruh isi tetap berasal dari props yang
 * sudah ada: shared `websiteConfig` + `auth` dan props halaman `stats`
 * serta `topServices` (LandingController). Angka statistik mengikuti pola CI:
 * prefix literal `27.`/`9.` + nilai config `landing_total_*` bila terisi,
 * selain itu nilai `stats` dari controller.
 */
export default function Landing(pageProps = {}) {
    // Shared props dibaca via usePage(); fallback ke props komponen agar
    // halaman tetap bisa dirender terisolasi tanpa provider Inertia.
    let sharedProps = {};

    try {
        sharedProps = usePage().props ?? {};
    } catch {
        sharedProps = {};
    }

    const websiteConfig = pageProps.websiteConfig ?? sharedProps.websiteConfig ?? {};
    const auth = pageProps.auth ?? sharedProps.auth;
    const stats = pageProps.stats ?? sharedProps.stats ?? {};
    const topServicesRaw = pageProps.topServices ?? sharedProps.topServices ?? [];
    const topServices = Array.isArray(topServicesRaw) ? topServicesRaw : [];
    const [imageFailed, setImageFailed] = useState(false);
    const [openFaq, setOpenFaq] = useState(0);
    const [visibleTopCount, setVisibleTopCount] = useState(3);

    const siteTitle = textOf(websiteConfig.title) || 'Flazpedia';
    const landingTitle = textOf(websiteConfig.landing_title) || siteTitle;
    const slogan = toPlainText(websiteConfig.landing_slogan_text, siteTitle);
    const headerImage = normalizeHeaderImage(websiteConfig.landing_header_img);
    const aboutImage = normalizeHeaderImage(websiteConfig.meta_tags_image);
    const landingThemeStyle = brandThemeStyle(websiteConfig.landing_color_bg);

    const userConfigRaw = textOf(websiteConfig.landing_total_user);
    const orderConfigRaw = textOf(websiteConfig.landing_total_order);
    const userStatDisplay =
        configNumber(userConfigRaw) !== null
            ? `27.${userConfigRaw}+`
            : `${formatNumber(stats.totalUser ?? stats.total_user ?? stats.users ?? 0)}+`;
    const orderStatDisplay =
        configNumber(orderConfigRaw) !== null
            ? `9.${orderConfigRaw}+`
            : `${formatNumber(stats.totalOrder ?? stats.total_order ?? stats.orders ?? 0)}+`;
    const serviceStatDisplay = `${formatNumber(
        resolveStat(
            websiteConfig.landing_total_service,
            stats.totalService ?? stats.total_service ?? stats.services,
        ),
    )}+`;

    const aboutText = toPlainText(websiteConfig.landing_about_us, siteTitle);

    const faqQuestions = parseList(websiteConfig.landing_faq_question);
    const faqAnswers = parseList(websiteConfig.landing_faq_answer);
    const faqItems = faqQuestions
        .map((question, index) => ({
            question: toPlainText(question, siteTitle),
            answer: toPlainText(faqAnswers[index] ?? '', siteTitle),
        }))
        .filter((item) => item.question !== '');

    const testimonials = [
        {
            quote: `“${siteTitle} yang luar biasa !!! , lebih baik dari yang dijelaskan!! Akan digunakan lagi dan lagi!!”`,
            name: 'Bayu fahri',
            role: 'Reseller sosmed',
        },
        {
            quote: `“Melebihi hasil yang diharapkan. Sangat disarankan jika Anda ingin meningkatkan penayangan video Anda di media sosial apa pun. Pasti akan menggunakan ${siteTitle} lagi.”`,
            name: 'Doni hamzah',
            role: 'Content Creator',
        },
        {
            quote: '“udah 3 tahun pakai web ini dan sangan berguna dan saya mendapatkan penghasilan lebih!!!”',
            name: 'Robby sanjaya',
            role: 'Reseller sosmed',
        },
    ];

    const features = [
        {
            icon: BadgeCheck,
            title: 'Layanan berkualitas',
            description: `${siteTitle} sudah di percaya menjadi Pusat smm panel indonesia sejak 2018 - Sekarang. Dengan memberikan layanan smm panel termurah dan terbaik di Indonesia.`,
        },
        {
            icon: Headphones,
            title: 'Pelayanan Bantuan',
            description: `${siteTitle} - Pusat smm panel indonesia selalu siap membantu Anda jika Anda mengalami kesulitan atau tidak mengerti terkait layanan yang kami sediakan.`,
        },
        {
            icon: LifeBuoy,
            title: 'Pelayanan Terbaik',
            description: `${siteTitle} memberikan pelayanan terbaik dan mengutamakan kepuasan pelanggan kami.`,
        },
    ];

    const isLoggedIn = Boolean(auth?.user);

    const siteOrigin =
        typeof window !== 'undefined' && window.location?.origin ? window.location.origin : '';
    const homeUrl = siteOrigin ? `${siteOrigin}/` : '/';
    const websiteId = `${homeUrl}#website`;
    const organizationId = `${homeUrl}#organization`;
    const siteLogoUrl =
        resolveSiteLogoUrl(websiteConfig.logo, siteOrigin) ??
        resolveSiteLogoUrl(websiteConfig.logo_sm, siteOrigin) ??
        resolveSiteLogoUrl(websiteConfig.meta_tags_image, siteOrigin);
    const sameAs = collectSameAsUrls([
        websiteConfig.social_media_facebook,
        websiteConfig.social_media_instagram,
        websiteConfig.social_media_twitter,
        websiteConfig.social_media_whatsapp,
        websiteConfig.social_media_youtube,
    ]);

    const organizationJsonLd = {
        '@type': 'Organization',
        '@id': organizationId,
        name: siteTitle,
        url: homeUrl,
    };

    if (siteLogoUrl) {
        organizationJsonLd.logo = {
            '@type': 'ImageObject',
            url: siteLogoUrl,
        };
    }

    if (sameAs.length > 0) {
        organizationJsonLd.sameAs = sameAs;
    }

    const websiteJsonLd = {
        '@type': 'WebSite',
        '@id': websiteId,
        name: siteTitle,
        url: homeUrl,
        inLanguage: 'id-ID',
        publisher: { '@id': organizationId },
    };

    const shortTitle = textOf(websiteConfig.short_title);

    if (shortTitle !== '') {
        websiteJsonLd.alternateName = shortTitle;
    }

    const siteDescription =
        toPlainText(websiteConfig.meta_tags_description, siteTitle) || slogan;

    if (siteDescription !== '') {
        websiteJsonLd.description = siteDescription;
    }

    const siteJsonLd = {
        '@context': 'https://schema.org',
        '@graph': [websiteJsonLd, organizationJsonLd],
    };

    return (
        <GuestLayout style={landingThemeStyle}>
            <Head title={landingTitle}>
                <script
                    type="application/ld+json"
                    dangerouslySetInnerHTML={{ __html: serializeJsonLd(siteJsonLd) }}
                />
            </Head>

            <div className="bg-background">
                {/* Hero */}
                <section className="landing-hero relative overflow-hidden border-b text-white">
                    <div
                        className="pointer-events-none absolute -top-24 right-0 size-72 rounded-full bg-white/15 blur-3xl"
                        aria-hidden="true"
                    />
                    <div
                        className="pointer-events-none absolute -bottom-24 left-0 size-72 rounded-full bg-white/10 blur-3xl"
                        aria-hidden="true"
                    />
                    <div className="relative z-20 mx-auto grid w-full max-w-7xl items-center gap-10 px-4 pt-16 pb-32 md:grid-cols-2 md:pt-24 md:pb-36">
                        <div className="space-y-5">
                            <p className="text-sm font-medium uppercase tracking-widest text-white/80">
                                {landingTitle}
                            </p>
                            <h1 className="text-3xl font-semibold tracking-tight text-white sm:text-4xl lg:text-5xl">
                                Pusat Smm Panel Indonesia Termurah
                            </h1>
                            {slogan !== '' && (
                                <p className="max-w-xl text-base text-white/85">{slogan}</p>
                            )}
                            <div className="flex flex-wrap items-center gap-3 pt-1">
                                {isLoggedIn ? (
                                    <Button
                                        asChild
                                        size="lg"
                                        className="bg-white bg-none text-primary hover:bg-white/90 dark:bg-none"
                                    >
                                        <Link href="/dashboard">
                                            <LayoutDashboard />
                                            Ke Dashboard
                                        </Link>
                                    </Button>
                                ) : (
                                    <>
                                        <Button
                                            asChild
                                            size="lg"
                                            className="bg-white bg-none text-primary hover:bg-white/90 dark:bg-none"
                                        >
                                            <Link href="/login">
                                                <LogIn />
                                                Masuk
                                            </Link>
                                        </Button>
                                        <Button
                                            asChild
                                            size="lg"
                                            variant="outline"
                                            className="border-white/40 bg-transparent text-white hover:bg-white/10 hover:text-white"
                                        >
                                            <Link href="/register">
                                                <UserPlus />
                                                Register
                                            </Link>
                                        </Button>
                                    </>
                                )}
                                <Button
                                    asChild
                                    size="lg"
                                    variant="ghost"
                                    className="text-white hover:bg-white/10 hover:text-white"
                                >
                                    <Link href="/price-list">
                                        Lihat Layanan
                                        <ArrowRight />
                                    </Link>
                                </Button>
                            </div>
                        </div>
                        {headerImage && !imageFailed && (
                            <div className="relative flex justify-center md:justify-end">
                                <div
                                    className="pointer-events-none absolute inset-0 m-auto size-72 rounded-full bg-white/15 blur-3xl"
                                    aria-hidden="true"
                                />
                                <img
                                    className="landing-float relative w-full max-w-sm object-contain drop-shadow-2xl md:max-w-md"
                                    src={headerImage}
                                    alt={`Ilustrasi ${siteTitle}`}
                                    onError={() => setImageFailed(true)}
                                />
                            </div>
                        )}
                    </div>
                    <div className="landing-wave landing-wave-1" aria-hidden="true" />
                    <div className="landing-wave landing-wave-2" aria-hidden="true" />
                    <div className="landing-wave landing-wave-3" aria-hidden="true" />
                    <div className="landing-wave landing-wave-4" aria-hidden="true" />
                </section>

                {/* Statistik */}
                <section className="mx-auto w-full max-w-7xl px-4 py-10">
                    <div className="grid gap-4 sm:grid-cols-3">
                        <Card className="shadow-sm">
                            <CardContent className="p-5 text-center">
                                <p className="text-2xl font-semibold tracking-tight text-primary">
                                    {userStatDisplay}
                                </p>
                                <p className="mt-1 text-sm text-muted-foreground">Pengguna Aktif</p>
                            </CardContent>
                        </Card>
                        <Card className="shadow-sm">
                            <CardContent className="p-5 text-center">
                                <p className="text-2xl font-semibold tracking-tight text-primary">
                                    {orderStatDisplay}
                                </p>
                                <p className="mt-1 text-sm text-muted-foreground">Pesanan Dikerjakan</p>
                            </CardContent>
                        </Card>
                        <Card className="shadow-sm">
                            <CardContent className="p-5 text-center">
                                <p className="text-2xl font-semibold tracking-tight text-primary">
                                    {serviceStatDisplay}
                                </p>
                                <p className="mt-1 text-sm text-muted-foreground">Layanan Tersedia</p>
                            </CardContent>
                        </Card>
                    </div>
                </section>

                {/* Tentang */}
                <section className="mx-auto w-full max-w-7xl px-4 py-10">
                    <div className="grid items-center gap-8 md:grid-cols-[minmax(0,320px)_1fr]">
                        {aboutImage && (
                            <img
                                src={aboutImage}
                                className="mx-auto w-full max-w-xs object-contain"
                                alt={`Tentang ${siteTitle}`}
                            />
                        )}
                        <div className="space-y-4">
                            <h2 className="text-2xl font-semibold tracking-tight md:text-3xl">{siteTitle}</h2>
                            {aboutText !== '' && (
                                <p className="whitespace-pre-line text-sm leading-relaxed text-muted-foreground">
                                    {aboutText}
                                </p>
                            )}
                            <Button asChild>
                                <Link href="/page/kontak">Kontak Kami</Link>
                            </Button>
                        </div>
                    </div>
                </section>

                {/* Keunggulan */}
                <section className="border-y bg-primary/5">
                    <div className="mx-auto w-full max-w-7xl px-4 py-14">
                        <h2 className="mx-auto max-w-2xl text-center text-2xl font-semibold tracking-tight md:text-3xl">
                            Kenapa Harus {siteTitle} - Pusat Smm Panel Indonesia?
                        </h2>
                        <div className="mt-8 grid gap-4 md:grid-cols-3">
                            {features.map((feature) => (
                                <Card key={feature.title} className="shadow-sm">
                                    <CardHeader>
                                        <CardTitle className="flex items-center gap-2 text-base">
                                            <span className="flex size-9 items-center justify-center rounded-lg bg-primary/10 text-primary">
                                                <feature.icon className="size-5" aria-hidden="true" />
                                            </span>
                                            {feature.title}
                                        </CardTitle>
                                    </CardHeader>
                                    <CardContent>
                                        <p className="text-sm leading-relaxed text-muted-foreground">
                                            {feature.description}
                                        </p>
                                    </CardContent>
                                </Card>
                            ))}
                        </div>
                    </div>
                </section>

                {/* Daftar Layanan Terbaik */}
                {topServices.length > 0 && (
                    <section className="mx-auto w-full max-w-7xl px-4 py-14">
                        <div className="mx-auto max-w-2xl text-center">
                            <h2 className="text-2xl font-semibold tracking-tight md:text-3xl">
                                Daftar Layanan Terbaik
                            </h2>
                            <p className="mt-3 text-sm leading-relaxed text-muted-foreground md:text-base">
                                Temukan pilihan layanan unggulan kami yang dapat memenuhi kebutuhan Anda dengan
                                kualitas terbaik dan dukungan maksimal.
                            </p>
                            <div className="mt-5 flex justify-center">
                                <Badge className="rounded-full px-4 py-1.5 text-xs font-semibold">
                                    <Star aria-hidden="true" />
                                    Layanan Terlaris Bulan Ini
                                </Badge>
                            </div>
                        </div>

                        <div className="mt-8 grid gap-4 md:grid-cols-2 lg:grid-cols-3">
                            {topServices.slice(0, visibleTopCount).map((service) => {
                                const averageTime = String(
                                    service?.average_time ?? service?.time ?? '',
                                ).trim();

                                return (
                                    <Card
                                        key={service.id}
                                        className="h-full rounded-xl border-primary/40 shadow-sm"
                                    >
                                        <CardContent className="flex h-full flex-col gap-4 p-5">
                                            <CardTitle className="flex items-start justify-center gap-2 text-center text-base leading-snug">
                                                <Trophy
                                                    className="mt-0.5 size-5 shrink-0 text-amber-500"
                                                    aria-hidden="true"
                                                />
                                                <span className="min-w-0 break-words">
                                                    {service.name}
                                                </span>
                                            </CardTitle>

                                            <div className="space-y-2 text-sm text-muted-foreground">
                                                <div className="flex items-start gap-2">
                                                    <ShoppingBag
                                                        className="mt-0.5 size-4 shrink-0 text-primary"
                                                        aria-hidden="true"
                                                    />
                                                    <span className="min-w-0 break-words">
                                                        Total Transaksi {formatRupiah(service.rupiah)}
                                                    </span>
                                                </div>
                                                <div className="flex items-start gap-2">
                                                    <Clock
                                                        className="mt-0.5 size-4 shrink-0 text-primary"
                                                        aria-hidden="true"
                                                    />
                                                    <span className="min-w-0 break-words">
                                                        Waktu Rata-Rata {averageTime || '-'}
                                                    </span>
                                                </div>
                                            </div>

                                            <p className="mt-auto pt-2 text-center text-lg font-bold break-words text-primary">
                                                {formatLandingServicePrice(service)}
                                            </p>
                                        </CardContent>
                                    </Card>
                                );
                            })}
                        </div>

                        {visibleTopCount < topServices.length && (
                            <div className="mt-8 flex justify-center">
                                <Button
                                    type="button"
                                    variant="default"
                                    onClick={() =>
                                        setVisibleTopCount((count) =>
                                            Math.min(count + 3, topServices.length),
                                        )
                                    }
                                >
                                    Tampilkan Lainnya...
                                </Button>
                            </div>
                        )}
                    </section>
                )}

                {/* Testimoni */}
                <section className="mx-auto w-full max-w-7xl px-4 py-14">
                    <h2 className="text-center text-2xl font-semibold tracking-tight md:text-3xl">
                        Apa Kata Mereka?
                    </h2>
                    <div className="mt-8 grid gap-4 md:grid-cols-3">
                        {testimonials.map((item) => (
                            <Card key={item.name} className="shadow-sm">
                                <CardContent className="space-y-4 p-5">
                                    <Quote className="size-6 text-primary/60" aria-hidden="true" />
                                    <p className="text-sm leading-relaxed text-muted-foreground">{item.quote}</p>
                                    <Separator />
                                    <div className="flex items-center gap-3">
                                        <Avatar>
                                            <AvatarImage
                                                src="/flaz/landing/images/pusat-smm-panel-termurah.webp"
                                                alt={`Pusat Smm Panel Indonesia - ${item.name}`}
                                            />
                                            <AvatarFallback>{item.name.charAt(0).toUpperCase()}</AvatarFallback>
                                        </Avatar>
                                        <div>
                                            <p className="text-sm font-semibold">{item.name}</p>
                                            <p className="text-xs text-muted-foreground">{item.role}</p>
                                        </div>
                                    </div>
                                </CardContent>
                            </Card>
                        ))}
                    </div>
                </section>

                {/* FAQ */}
                <section className="relative overflow-hidden border-t bg-gradient-to-t from-primary/5 to-background">
                    <div className="mx-auto w-full max-w-7xl px-4 pt-14 pb-32">
                        <div className="grid gap-8 md:grid-cols-[minmax(0,320px)_1fr]">
                            <div className="space-y-2">
                                <h2 className="text-2xl font-semibold tracking-tight md:text-3xl">Pertanyaan Umum</h2>
                                <p className="text-sm text-muted-foreground">
                                    Berikut telah kami rangkum beberapa pertanyaan yang sering ditanyakan client
                                    terkait layanan kami.
                                </p>
                            </div>
                            <div className="space-y-3">
                                {faqItems.length > 0 ? (
                                    faqItems.map((item, index) => {
                                        const isOpen = openFaq === index;

                                        return (
                                            <Card key={`${item.question}-${index}`} className="shadow-sm">
                                                <button
                                                    type="button"
                                                    className="flex w-full cursor-pointer items-center justify-between gap-4 px-4 py-3 text-left"
                                                    aria-expanded={isOpen ? 'true' : 'false'}
                                                    aria-controls={`faq-answer-${index}`}
                                                    onClick={() => setOpenFaq(isOpen ? -1 : index)}
                                                >
                                                    <span className="text-sm font-medium">{item.question}</span>
                                                    <ChevronDown
                                                        className={cn(
                                                            'size-4 shrink-0 text-muted-foreground transition-transform',
                                                            isOpen && 'rotate-180',
                                                        )}
                                                        aria-hidden="true"
                                                    />
                                                </button>
                                                {isOpen && item.answer !== '' && (
                                                    <div
                                                        id={`faq-answer-${index}`}
                                                        className="border-t px-4 py-3 text-sm whitespace-pre-line text-muted-foreground"
                                                    >
                                                        {item.answer}
                                                    </div>
                                                )}
                                            </Card>
                                        );
                                    })
                                ) : (
                                    <p className="text-sm text-muted-foreground">
                                        Tidak ada pertanyaan dan jawaban yang tersedia saat ini.
                                    </p>
                                )}
                            </div>
                        </div>
                    </div>
                    <div className="landing-wave landing-wave-1" aria-hidden="true" />
                    <div className="landing-wave landing-wave-2" aria-hidden="true" />
                    <div className="landing-wave landing-wave-3" aria-hidden="true" />
                    <div className="landing-wave landing-wave-4" aria-hidden="true" />
                </section>
            </div>
        </GuestLayout>
    );
}
