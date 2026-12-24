import { Link, usePage } from '@inertiajs/react';
import { LogIn, Menu, Moon, Sun, UserPlus, X } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';

import { Button } from '../components/ui/button.jsx';
import { cn } from '../lib/utils.js';

/**
 * Layout publik (guest) Flazpedia — shell shadcn mengikuti pola wuzzuser
 * (header sticky + menu mobile berbasis state), tanpa sidebar.
 *
 * Kontrak: default export, menerima `children` (dan opsional `title`, serta
 * override `websiteConfig` / `auth` seperti sebelumnya).
 * Shared props yang dipakai: `websiteConfig` (title, short_title, logo,
 * logo_sm, footer_website, footer) dan `auth.user` (username, full_name).
 * Daftar halaman footer (more_pages) dibaca defensif dari page.props.
 *
 * Catatan migrasi: CSS tema CI (/flaz/selfs/**) dan variabel :root
 * --bs-primary (Bootstrap) TIDAK lagi dimuat — warna brand sudah menjadi
 * token `primary` di resources/css/app.css. Logo memakai inline style agar
 * preflight Tailwind (img { height: auto }) tidak membuatnya jumbo.
 */

const THEME_KEY = 'flz-theme';

// Nav publik: Beranda, Harga, Dokumentasi, plus Kontak (halaman
// statis /page/kontak yang sudah ada di layout sebelumnya).
const NAV_LINKS = [
    { label: 'Beranda', href: '/' },
    { label: 'Harga', href: '/price-list' },
    { label: 'Dokumentasi', href: '/api/documentation' },
    { label: 'Kontak', href: '/page/kontak' },
];

const LOGO_STYLE = { height: 36, width: 'auto', maxWidth: 140, objectFit: 'contain' };

function resolveBrandImage(value) {
    if (typeof value !== 'string') {
        return null;
    }

    const trimmed = value.trim();

    if (!trimmed) {
        return null;
    }

    if (/^(https?:)?\/\//i.test(trimmed) || trimmed.startsWith('data:')) {
        return trimmed;
    }

    if (trimmed.startsWith('/')) {
        return trimmed;
    }

    // Nilai lama CI berupa path (mis. assets/upload/<file>) atau nama file
    // polos: file fisiknya disalin ke /images/brand/<nama-file>.
    const fileName = trimmed.split('/').pop();

    return fileName ? `/images/brand/${fileName}` : null;
}

function cleanFooterText(text, siteTitle) {
    if (typeof text !== 'string' || !text.trim()) {
        return null;
    }

    return text
        .replace(/\u00c2\u00a9/g, '\u00a9')
        .replace(/\{\{\s*WEBSITE_TITLE\s*\}\}/gi, siteTitle)
        .trim();
}

function isActive(currentUrl, href) {
    if (!currentUrl) {
        return false;
    }

    const path = currentUrl.split('?')[0];

    if (href === '/') {
        return path === '/';
    }

    return path === href || path.startsWith(`${href}/`);
}

function readStoredTheme() {
    if (typeof window === 'undefined') {
        return 'light';
    }

    try {
        const stored = window.localStorage.getItem(THEME_KEY);

        return stored === 'dark' || stored === 'light' ? stored : 'light';
    } catch (error) {
        return 'light';
    }
}

function applyTheme(theme) {
    if (typeof document === 'undefined') {
        return;
    }

    document.documentElement.classList.toggle('dark', theme === 'dark');

    try {
        window.localStorage.setItem(THEME_KEY, theme);
    } catch (error) {
        // localStorage diblokir (mode privat): tema tetap berlaku per sesi.
    }
}

function ThemeToggle() {
    const [theme, setTheme] = useState(readStoredTheme);

    useEffect(() => {
        applyTheme(theme);
    }, [theme]);

    const isDark = theme === 'dark';

    return (
        <Button
            variant="ghost"
            size="icon"
            className="size-9"
            aria-label={isDark ? 'Mode terang' : 'Mode gelap'}
            title={isDark ? 'Mode terang' : 'Mode gelap'}
            onClick={() => setTheme(isDark ? 'light' : 'dark')}
        >
            {isDark ? <Sun /> : <Moon />}
        </Button>
    );
}

function Logo({ src, alt, onBroken }) {
    if (!src) {
        return null;
    }

    return <img src={src} alt={alt} style={LOGO_STYLE} onError={onBroken} />;
}

export default function GuestLayout({ children, title, websiteConfig: websiteConfigProp, auth: authProp, style }) {
    const page = usePage();
    const websiteConfig = websiteConfigProp ?? page.props?.websiteConfig ?? {};
    const auth = authProp ?? page.props?.auth ?? {};
    const user = auth?.user ?? null;

    const brandText = websiteConfig.short_title || websiteConfig.title || 'Flazpedia';
    const siteTitle = websiteConfig.title || websiteConfig.short_title || 'Flazpedia';
    // Resolver lama dipertahankan: logo lebih dulu, lalu logo_sm.
    const logoSrc = useMemo(
        () => resolveBrandImage(websiteConfig.logo) ?? resolveBrandImage(websiteConfig.logo_sm),
        [websiteConfig.logo, websiteConfig.logo_sm],
    );

    const [logoBroken, setLogoBroken] = useState(false);
    const [navOpen, setNavOpen] = useState(false);

    useEffect(() => {
        setLogoBroken(false);
        setNavOpen(false);
    }, [logoSrc, page.url]);

    // Tutup menu mobile dengan Escape.
    useEffect(() => {
        if (!navOpen) {
            return undefined;
        }

        const handleKeyDown = (event) => {
            if (event.key === 'Escape') {
                setNavOpen(false);
            }
        };

        window.addEventListener('keydown', handleKeyDown);

        return () => window.removeEventListener('keydown', handleKeyDown);
    }, [navOpen]);

    const currentUrl = page.url ?? '';
    const year = new Date().getFullYear();
    const footerText =
        cleanFooterText(websiteConfig.footer_website, siteTitle) ?? cleanFooterText(websiteConfig.footer, siteTitle);

    // Tautan halaman footer CI berasal dari page_model ($more_pages).
    const morePages = Array.isArray(page.props?.more_pages) ? page.props.more_pages : [];

    const brand = (
        <Link href="/" className="flex min-w-0 items-center gap-2" aria-label={siteTitle} title={title || siteTitle}>
            {logoSrc && !logoBroken ? (
                <Logo src={logoSrc} alt={siteTitle} onBroken={() => setLogoBroken(true)} />
            ) : (
                <span className="text-base font-semibold tracking-tight text-primary">{brandText}</span>
            )}
            {logoSrc && !logoBroken && <span className="hidden text-sm font-semibold sm:inline">{brandText}</span>}
        </Link>
    );

    const navLinks = (mobile) =>
        NAV_LINKS.map((link) => {
            const active = isActive(currentUrl, link.href);

            return (
                <Link
                    key={link.href}
                    href={link.href}
                    aria-current={active ? 'page' : undefined}
                    onClick={mobile ? () => setNavOpen(false) : undefined}
                    className={cn(
                        'rounded-md px-3 py-2 text-sm transition-colors',
                        mobile && 'block',
                        active
                            ? 'bg-accent font-medium text-accent-foreground'
                            : 'text-muted-foreground hover:bg-accent hover:text-accent-foreground',
                    )}
                >
                    {link.label}
                </Link>
            );
        });

    const authActions = (mobile) =>
        user ? (
            <>
                <span
                    className={cn(
                        'flex items-center gap-2 text-sm text-muted-foreground',
                        mobile && 'px-3 py-2',
                    )}
                    title={user.username || user.full_name || undefined}
                >
                    <span className="flex size-8 items-center justify-center rounded-full bg-primary/10 text-xs font-semibold uppercase text-primary">
                        {(user.full_name || user.username || 'U').charAt(0)}
                    </span>
                    <span className="truncate">{user.full_name || user.username}</span>
                </span>
                <Button asChild size="sm" variant="outline" className={cn(mobile && 'w-full')}>
                    <Link href="/dashboard" onClick={mobile ? () => setNavOpen(false) : undefined}>
                        Dashboard
                    </Link>
                </Button>
            </>
        ) : (
            <>
                <Button asChild size="sm" variant="ghost" className={cn(mobile && 'w-full justify-start')}>
                    <Link href="/login" onClick={mobile ? () => setNavOpen(false) : undefined}>
                        <LogIn />
                        Masuk
                    </Link>
                </Button>
                <Button asChild size="sm" className={cn(mobile && 'w-full justify-start')}>
                    <Link href="/register" onClick={mobile ? () => setNavOpen(false) : undefined}>
                        <UserPlus />
                        Register
                    </Link>
                </Button>
            </>
        );

    return (
        <div className="flex min-h-screen w-full max-w-full flex-col overflow-x-clip bg-background" style={style}>
            <header className="sticky top-0 z-30 border-b bg-background/80 backdrop-blur">
                <div className="mx-auto flex h-16 w-full max-w-7xl min-w-0 items-center gap-3 px-4">
                    {brand}

                    <nav className="ml-auto hidden items-center gap-1 md:flex" aria-label="Navigasi utama">
                        {navLinks(false)}
                    </nav>

                    <div className="ml-auto flex shrink-0 items-center gap-2 md:ml-3">
                        <ThemeToggle />
                        <div className="hidden items-center gap-2 md:flex">{authActions(false)}</div>
                        <Button
                            variant="ghost"
                            size="icon"
                            className="md:hidden"
                            aria-label={navOpen ? 'Tutup menu' : 'Buka menu'}
                            aria-expanded={navOpen}
                            onClick={() => setNavOpen((open) => !open)}
                        >
                            {navOpen ? <X /> : <Menu />}
                        </Button>
                    </div>
                </div>

                {navOpen && (
                    <div className="border-t px-4 py-3 md:hidden">
                        <nav className="flex flex-col gap-1" aria-label="Navigasi utama (mobile)">
                            {navLinks(true)}
                        </nav>
                        <div className="mt-3 flex flex-col gap-2 border-t pt-3">{authActions(true)}</div>
                    </div>
                )}
            </header>

            <main className="min-w-0 w-full max-w-full flex-1">{children}</main>

            <footer className="border-t bg-muted/30">
                <div className="mx-auto w-full max-w-7xl px-4 py-6">
                    {footerText && <p className="mb-3 text-sm text-muted-foreground">{footerText}</p>}
                    <div className="flex flex-col gap-3 text-sm text-muted-foreground sm:flex-row sm:items-center sm:justify-between">
                        <p className="m-0">
                            &copy; {year} {siteTitle}
                        </p>
                        {morePages.length > 0 && (
                            <ul className="flex flex-wrap items-center gap-x-4 gap-y-1">
                                {morePages.map((morePage) => (
                                    <li key={morePage.slug ?? morePage.title}>
                                        {morePage.slug ? (
                                            <Link
                                                href={`/page/${morePage.slug}`}
                                                className="transition-colors hover:text-foreground"
                                            >
                                                {morePage.title}
                                            </Link>
                                        ) : (
                                            <span>{morePage.title}</span>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                </div>
            </footer>
        </div>
    );
}
