import { Head, Link, usePage } from '@inertiajs/react';
import { CircleAlert, CircleCheck } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';

import BreadcrumbJsonLd from '../../components/seo/BreadcrumbJsonLd.jsx';
import { Alert, AlertDescription } from '../../components/ui/alert.jsx';
import { Card, CardContent } from '../../components/ui/card.jsx';
import { cn } from '../../lib/utils.js';

/**
 * Shell halaman auth — pola visual wuzzuser
 * `components/layouts/auth-layout.jsx` + `pages/user/auth/{signin,signup,
 * forgot-password,reset-password}.jsx`: panel brand di kiri (desktop) dan
 * form card di kanan, Card + CardContent, ikon di dalam input, error teks
 * merah kecil, tombol full width dengan spinner.
 *
 * Branding Flazpedia: gradien `from-primary`, logo dari shared
 * `websiteConfig.logo` / `logo_sm`, tagline dari
 * `landing_slogan_text` / `landing_title`.
 *
 * Hanya PRESENTASI. Field, useForm, handler submit, flash, dan referral
 * tetap dimiliki masing-masing halaman.
 */

function resolveBrandSources(value) {
    if (typeof value !== 'string') {
        return [];
    }

    const trimmed = value.trim();

    if (!trimmed) {
        return [];
    }

    // URL absolut / data URI dipakai apa adanya.
    if (/^(https?:)?\/\//i.test(trimmed) || trimmed.startsWith('data:')) {
        return [trimmed];
    }

    if (trimmed.startsWith('/')) {
        return [trimmed];
    }

    // Nilai lama CI berupa path (mis. assets/upload/<file>) atau nama file
    // polos: coba /images/<nama>, lalu fallback /images/brand/<basename>.
    const fileName = trimmed.split('/').pop();

    if (!fileName) {
        return [];
    }

    return [`/images/${fileName}`, `/images/brand/${fileName}`];
}

/** Teks error kecil di bawah field (pola InputError wuzzuser). */
export function InputError({ message, className }) {
    if (!message) {
        return null;
    }

    return <p className={cn('text-sm font-medium text-destructive', className)}>{message}</p>;
}

/**
 * Flash CI (`flash.responseError` / `flash.responseSuccess`) — bentuk Alert
 * shadcn dengan warna semantik; isi pesan tidak diubah.
 */
export function AuthAlerts({ error, success }) {
    if (!error && !success) {
        return null;
    }

    return (
        <div className="grid gap-3">
            {error && (
                <Alert variant="destructive">
                    <CircleAlert />
                    <AlertDescription>{error}</AlertDescription>
                </Alert>
            )}
            {success && (
                <Alert className="border-emerald-500/40 text-emerald-700 dark:text-emerald-400">
                    <CircleCheck />
                    <AlertDescription className="text-emerald-700/90 dark:text-emerald-400/90">
                        {success}
                    </AlertDescription>
                </Alert>
            )}
        </div>
    );
}

function BrandLogo({ src, alt, onError, className }) {
    if (!src) {
        return null;
    }

    // Kirim src yang gagal (bukan event) agar functional updater bisa
    // memastikan error hanya menaikkan indeks untuk source yang sama sekali.
    return <img src={src} alt={alt} onError={() => onError?.(src)} className={cn('object-contain', className)} />;
}

export default function AuthLayout({ title, heading, description, children, breadcrumbItems = [] }) {
    const { websiteConfig } = usePage().props ?? {};
    const brandText = websiteConfig?.short_title || websiteConfig?.title || 'Flazpedia';
    const siteTitle = websiteConfig?.title || websiteConfig?.short_title || 'Flazpedia';
    const tagline =
        websiteConfig?.landing_slogan_text ||
        websiteConfig?.landing_title ||
        'Layanan digital cepat, aman, dan terpercaya.';

    // Resolver lama GuestLayout: logo lebih dulu, lalu logo_sm.
    const sources = useMemo(() => {
        const primary = resolveBrandSources(websiteConfig?.logo);

        return primary.length > 0 ? primary : resolveBrandSources(websiteConfig?.logo_sm);
    }, [websiteConfig?.logo, websiteConfig?.logo_sm]);

    const [sourceIndex, setSourceIndex] = useState(0);

    useEffect(() => {
        setSourceIndex(0);
    }, [sources]);

    const logoSrc = sources[sourceIndex] ?? null;
    // Dua elemen <BrandLogo> (desktop + mobile) bisa memicu onError untuk src
    // yang sama; hanya naikkan indeks bila source di indeks saat ini memang
    // source yang gagal, supaya fallback tidak terlewat.
    const handleLogoError = (failedSrc) =>
        setSourceIndex((index) => (sources[index] === failedSrc ? index + 1 : index));
    const year = new Date().getFullYear();

    const brand = (
        <Link href="/" className="flex items-center gap-3" aria-label={siteTitle} title={siteTitle}>
            {logoSrc ? (
                <span className="flex size-11 items-center justify-center rounded-lg bg-background/95 p-1.5 shadow-sm">
                    <BrandLogo src={logoSrc} alt={siteTitle} onError={handleLogoError} className="h-full w-auto" />
                </span>
            ) : (
                <span className="flex size-11 items-center justify-center rounded-lg bg-background/15 text-lg font-bold uppercase ring-1 ring-primary-foreground/25">
                    {brandText.charAt(0)}
                </span>
            )}
            <span className="text-lg font-semibold tracking-tight">{brandText}</span>
        </Link>
    );

    return (
        <>
            <Head title={title}>
                <BreadcrumbJsonLd items={breadcrumbItems} />
            </Head>

            <div className="grid min-h-svh bg-background md:grid-cols-2">
                {/* Panel brand — desktop saja */}
                <aside className="relative hidden flex-col justify-between overflow-hidden bg-gradient-to-br from-primary to-primary/80 p-10 text-primary-foreground md:flex">
                    <div
                        aria-hidden="true"
                        className="pointer-events-none absolute -right-24 -top-24 size-72 rounded-full bg-white/10 blur-3xl"
                    />
                    <div
                        aria-hidden="true"
                        className="pointer-events-none absolute -bottom-32 -left-16 size-96 rounded-full bg-black/10 blur-3xl"
                    />

                    <div className="relative">{brand}</div>

                    <div className="relative max-w-md space-y-4">
                        <p className="text-3xl font-semibold leading-tight tracking-tight">{tagline}</p>
                        <p className="text-sm text-primary-foreground/80">
                            Satu akun untuk semua layanan {siteTitle}.
                        </p>
                    </div>

                    <p className="relative text-xs text-primary-foreground/70">
                        &copy; {year} {siteTitle}
                    </p>
                </aside>

                {/* Panel form */}
                <main className="flex items-center justify-center p-6 md:p-10">
                    <div className="w-full max-w-md">
                        {/* Header ringkas — mobile */}
                        <div className="mb-6 flex flex-col items-center gap-2 text-center md:hidden">
                            <Link
                                href="/"
                                className="flex items-center gap-2 text-base font-semibold"
                                aria-label={siteTitle}
                            >
                                {logoSrc && (
                                    <BrandLogo
                                        src={logoSrc}
                                        alt={siteTitle}
                                        onError={handleLogoError}
                                        className="h-9 w-auto max-w-32"
                                    />
                                )}
                                <span className="text-primary">{brandText}</span>
                            </Link>
                        </div>

                        <Card className="w-full max-w-md">
                            <CardContent className="p-6 md:p-8">
                                {(heading || description) && (
                                    <div className="mb-6 space-y-1 text-center">
                                        {heading && (
                                            <h1 className="text-xl font-semibold tracking-tight">{heading}</h1>
                                        )}
                                        {description && (
                                            <p className="text-sm leading-relaxed text-muted-foreground">
                                                {description}
                                            </p>
                                        )}
                                    </div>
                                )}

                                {children}
                            </CardContent>
                        </Card>
                    </div>
                </main>
            </div>
        </>
    );
}
