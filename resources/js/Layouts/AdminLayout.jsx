import { Link, usePage } from '@inertiajs/react';
import {
    ChartLine,
    ChevronRight,
    Cpu,
    CreditCard,
    FileText,
    Globe,
    Image as ImageIcon,
    LayoutDashboard,
    LogIn,
    LogOut,
    Monitor,
    Moon,
    Newspaper,
    PanelLeft,
    Server,
    Settings,
    ShoppingCart,
    Sun,
    Ticket,
    UserCog,
    Users,
    Wallet,
} from 'lucide-react';
import { useEffect, useState } from 'react';

import { Avatar, AvatarFallback } from '../components/ui/avatar.jsx';
import { Badge } from '../components/ui/badge.jsx';
import { Button } from '../components/ui/button.jsx';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '../components/ui/dropdown-menu.jsx';
import { Separator } from '../components/ui/separator.jsx';
import { cn } from '../lib/utils.js';

/**
 * Layout area admin Flazpedia — shell shadcn mengikuti pola wuzzuser
 * (app-layout + app-sidebar): sidebar inset p-2 dengan logo kotak primary,
 * panel utama rounded-xl shadow, header h-16 berisi tombol Menu + breadcrumb,
 * avatar dropdown admin, dan appearance dropdown Terang/Gelap/Sistem.
 * Struktur menu, label, urutan, dan badge dipertahankan persis layout admin
 * sebelumnya (turunan sidebar main_tes.php CI), termasuk item tanpa route
 * yang tetap tampil sebagai teks non-link.
 *
 * Kontrak: default export, menerima `children` (dan opsional `title`,
 * `breadcrumbs`, `websiteConfig`, `auth`).
 * Shared props yang dipakai: `websiteConfig` (title, short_title, logo,
 * logo_sm) dan `auth.admin` (full_name, username, level); `auth.user` hanya
 * fallback nama/email. Breadcrumb menerima item `{ label, href }` Flazpedia
 * maupun `{ title, href }` wuzzuser. Badge tiket dibaca defensif dari
 * `unreadTicketsCountAdmin` / `unread_ticket` bila tersedia berupa angka.
 *
 * Catatan migrasi: CSS tema CI (/flaz/admin/**) tidak lagi dimuat; seluruh
 * ikon memakai lucide-react dan link internal memakai <Link> Inertia.
 */

const THEME_KEY = 'flz-theme';
const THEME_MODE_KEY = 'flz-theme-mode';
const SIDEBAR_STORAGE_KEY = 'flz-admin-sidebar';

const MENU_ITEM_CLASS =
    'flex h-8 w-full items-center gap-2 rounded-md p-2 text-left text-sm font-medium transition-colors duration-300';
const MENU_ITEM_ACTIVE_CLASS = 'bg-gradient-to-b from-primary/75 to-primary text-primary-foreground';
const MENU_ITEM_IDLE_CLASS =
    'text-sidebar-foreground hover:bg-gradient-to-b hover:from-primary/75 hover:to-primary hover:text-primary-foreground';

const NAV_MENU = [
    { label: 'Dashboard', href: '/admin', icon: LayoutDashboard },
    {
        label: 'API',
        icon: Cpu,
        children: [
            { label: 'Provider', href: '/admin/api-providers' },
            { label: 'Fetch By ID', href: '/admin/fetch-service/by-id' },
            { label: 'Fetch Single', href: '/admin/fetch-service/single' },
            { label: 'Fetch Cat on Cat', href: '/admin/fetch-service/cat-on-cat' },
            { label: 'Fetch Massal per Kategori', href: '/admin/fetch-service/massal-by-category' },
            { label: 'Fetch Massal', href: '/admin/fetch-service/massal' },
            { label: 'Get Services', href: '/admin/fetch-service/get-services' },
        ],
    },
    {
        label: 'Layanan',
        icon: Server,
        children: [
            { label: 'Replace Keyword', href: '/admin/replace-keyword' },
            { label: 'Auto Description', href: '/admin/auto-desc' },
            { label: 'Rekomendasi Layanan', href: '/admin/service-recommended' },
            { label: 'Kategori Layanan', href: '/admin/service-category' },
            { label: 'Layanan', href: '/admin/service' },
            { label: 'Service Log', href: '/admin/service-log' },
            { label: 'Harga Khusus', href: '/admin/custom-prices' },
        ],
    },
    { label: 'Akun Bank', href: '/admin/bank-accounts', icon: CreditCard },
    { label: 'Admin', href: '/admin/admin', icon: UserCog },
    {
        label: 'Pengguna',
        icon: Users,
        children: [
            { label: 'List Pengguna', href: '/admin/user' },
            { label: 'Top Pengguna', href: '/admin/hall-of-fame' },
        ],
    },
    {
        label: 'Pesanan',
        icon: ShoppingCart,
        children: [
            { label: 'Pesanan', href: '/admin/order' },
            { label: 'Refill', href: '/admin/refill' },
            { label: 'Monitoring', href: '/admin/monitoring' },
        ],
    },
    {
        label: 'Deposit',
        icon: Wallet,
        children: [
            { label: 'Kirim Saldo', href: '/admin/deposit/direct' },
            { label: 'Metode Deposit', href: '/admin/deposit-method' },
            { label: 'Deposit', href: '/admin/deposit' },
        ],
    },
    {
        label: 'Laporan',
        icon: ChartLine,
        children: [
            { label: 'Laba Rugi', href: '/admin/profit-loss' },
            { label: 'Laporan Pesanan', href: '/admin/orders/report' },
            { label: 'Laporan Deposit', href: '/admin/deposits/report' },
        ],
    },
    { label: 'Tiket', href: '/admin/ticket', icon: Ticket, badge: true },
    {
        label: 'Log',
        icon: FileText,
        children: [
            { label: 'Refferal', href: '/admin/referral' },
            { label: 'Pengguna Daftar', href: '/admin/register-log' },
            { label: 'Pengguna Masuk', href: '/admin/login-user-log' },
            { label: 'Admin Masuk', href: '/admin/login-admin-log' },
            { label: 'Penggunaan Saldo', href: '/admin/balance-log' },
            { label: 'Mutasi Bank', href: '/admin/bank-mutation' },
            { label: 'Respon API', href: '/admin/services/providers/response' },
        ],
    },
    { label: 'Informasi', href: '/admin/info', icon: Newspaper },
    { label: 'Banner Promosi', href: '/admin/banner', icon: ImageIcon },
    { label: 'Halaman', href: '/admin/page', icon: Globe },
    { label: 'Konfigurasi Website', href: '/admin/website-config', icon: Settings },
];

function isActive(currentUrl, href) {
    if (!currentUrl || !href) {
        return false;
    }

    const path = currentUrl.split('?')[0];

    if (href === '/admin') {
        return path === '/admin' || path === '/admin/';
    }

    return path === href || path.startsWith(`${href}/`);
}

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

    const fileName = trimmed.split('/').pop();

    return fileName ? `/images/brand/${fileName}` : null;
}

function readThemeMode() {
    if (typeof window === 'undefined') {
        return 'light';
    }

    try {
        const storedMode = window.localStorage.getItem(THEME_MODE_KEY);

        if (storedMode === 'light' || storedMode === 'dark' || storedMode === 'system') {
            return storedMode;
        }

        const storedTheme = window.localStorage.getItem(THEME_KEY);

        if (storedTheme === 'dark' || storedTheme === 'light') {
            return storedTheme;
        }
    } catch (error) {
        // localStorage diblokir: pakai default terang.
    }

    return 'light';
}

function resolveTheme(mode) {
    if (mode === 'system') {
        if (typeof window !== 'undefined' && typeof window.matchMedia === 'function') {
            return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
        }

        return 'light';
    }

    return mode === 'dark' ? 'dark' : 'light';
}

// `flz-theme` menyimpan tema terang/gelap hasil resolve agar kompatibel
// dengan UserLayout; `flz-theme-mode` menyimpan preferensi (termasuk system).
function applyTheme(mode) {
    if (typeof document === 'undefined') {
        return;
    }

    const resolved = resolveTheme(mode);

    document.documentElement.classList.toggle('dark', resolved === 'dark');

    try {
        window.localStorage.setItem(THEME_KEY, resolved);
        window.localStorage.setItem(THEME_MODE_KEY, mode);
    } catch (error) {
        // localStorage diblokir: tema tetap berlaku untuk sesi berjalan.
    }
}

function AppearanceDropdown() {
    const [mode, setMode] = useState(readThemeMode);

    useEffect(() => {
        applyTheme(mode);

        if (mode !== 'system' || typeof window === 'undefined' || typeof window.matchMedia !== 'function') {
            return undefined;
        }

        const mediaQuery = window.matchMedia('(prefers-color-scheme: dark)');
        const handleChange = () => applyTheme('system');

        if (typeof mediaQuery.addEventListener === 'function') {
            mediaQuery.addEventListener('change', handleChange);

            return () => mediaQuery.removeEventListener('change', handleChange);
        }

        mediaQuery.addListener(handleChange);

        return () => mediaQuery.removeListener(handleChange);
    }, [mode]);

    let CurrentIcon = Monitor;

    if (mode === 'dark') {
        CurrentIcon = Moon;
    } else if (mode === 'light') {
        CurrentIcon = Sun;
    }

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="outline" size="icon" className="size-8" aria-label="Tema tampilan" title="Tema tampilan">
                    <CurrentIcon />
                    <span className="sr-only">Tema tampilan</span>
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuItem className="flex cursor-pointer items-center gap-2" onClick={() => setMode('light')}>
                    <Sun />
                    Terang
                </DropdownMenuItem>
                <DropdownMenuItem className="flex cursor-pointer items-center gap-2" onClick={() => setMode('dark')}>
                    <Moon />
                    Gelap
                </DropdownMenuItem>
                <DropdownMenuItem className="flex cursor-pointer items-center gap-2" onClick={() => setMode('system')}>
                    <Monitor />
                    Sistem
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

function readDesktopSidebarOpen() {
    if (typeof window === 'undefined') {
        return true;
    }

    try {
        const stored = window.localStorage.getItem(SIDEBAR_STORAGE_KEY);

        if (stored === 'collapsed' || stored === '0' || stored === 'false') {
            return false;
        }
    } catch (error) {
        // localStorage diblokir: sidebar desktop terbuka secara default.
    }

    return true;
}

function BrandLogo({ src, alt }) {
    const [broken, setBroken] = useState(false);

    useEffect(() => {
        setBroken(false);
    }, [src]);

    if (!src || broken) {
        return <Globe className="size-4" />;
    }

    return <img src={src} alt={alt || ''} className="size-full rounded-lg object-contain" onError={() => setBroken(true)} />;
}

function flattenMenu(items) {
    const flat = [];

    items.forEach((item) => {
        if (item.children) {
            item.children.forEach((child) => flat.push(child));
        } else {
            flat.push(item);
        }
    });

    return flat;
}

function NavItem({ item, currentUrl, unreadTicket, onNavigate }) {
    const Icon = item.icon;
    const active = isActive(currentUrl, item.href);
    const badge = item.badge ? Number(unreadTicket ?? 0) : 0;

    if (!item.href) {
        return (
            <span
                className={cn(MENU_ITEM_CLASS, 'cursor-not-allowed text-sidebar-foreground/50')}
                aria-disabled="true"
                title="Halaman belum tersedia"
            >
                {Icon && <Icon className="size-4 shrink-0" />}
                <span className="truncate">{item.label}</span>
            </span>
        );
    }

    return (
        <Link
            href={item.href}
            onClick={onNavigate}
            aria-current={active ? 'page' : undefined}
            className={cn(MENU_ITEM_CLASS, active ? MENU_ITEM_ACTIVE_CLASS : MENU_ITEM_IDLE_CLASS)}
        >
            {Icon && <Icon className="size-4 shrink-0" />}
            <span className="truncate">{item.label}</span>
            {badge > 0 && (
                <Badge variant="amber" className="ml-auto px-1.5">
                    {badge}
                </Badge>
            )}
        </Link>
    );
}

function NavGroup({ group, currentUrl, openMenus, onToggleMenu, onNavigate }) {
    const Icon = group.icon;
    const childActive = group.children.some((child) => isActive(currentUrl, child.href));
    const open = openMenus[group.label] ?? childActive;
    const highlighted = open || childActive;

    return (
        <div>
            <button
                type="button"
                aria-expanded={open}
                onClick={() => onToggleMenu(group.label, !open)}
                className={cn(MENU_ITEM_CLASS, highlighted ? MENU_ITEM_ACTIVE_CLASS : MENU_ITEM_IDLE_CLASS)}
            >
                {Icon && <Icon className="size-4 shrink-0" />}
                <span className="truncate">{group.label}</span>
                <ChevronRight className={cn('ml-auto size-4 shrink-0 transition-transform duration-200', open && 'rotate-90')} />
            </button>
            {open && (
                <div className="my-1 ml-3.5 flex min-w-0 translate-x-px flex-col gap-1 border-l border-sidebar-border px-2.5 py-0.5">
                    {group.children.map((child) => {
                        const childIsActive = isActive(currentUrl, child.href);

                        if (!child.href) {
                            return (
                                <span
                                    key={`${child.label}-none`}
                                    className="flex h-7 min-w-0 cursor-not-allowed items-center gap-2 overflow-hidden rounded-md px-2 text-sm text-muted-foreground opacity-60"
                                    aria-disabled="true"
                                    title="Halaman belum tersedia"
                                >
                                    <span className="truncate">{child.label}</span>
                                </span>
                            );
                        }

                        return (
                            <Link
                                key={`${child.label}-${child.href}`}
                                href={child.href}
                                onClick={onNavigate}
                                aria-current={childIsActive ? 'page' : undefined}
                                className={cn(
                                    'flex h-7 min-w-0 items-center gap-2 overflow-hidden rounded-md px-2 text-sm text-muted-foreground hover:text-primary',
                                    childIsActive && 'font-medium text-primary',
                                )}
                            >
                                <span className="truncate">{child.label}</span>
                            </Link>
                        );
                    })}
                </div>
            )}
        </div>
    );
}

export default function AdminLayout({ children, title, breadcrumbs, websiteConfig: websiteConfigProp, auth: authProp }) {
    const page = usePage();
    const websiteConfig = websiteConfigProp ?? page.props?.websiteConfig ?? {};
    const auth = authProp ?? page.props?.auth ?? {};
    const admin = auth?.admin ?? null;
    const user = auth?.user ?? null;

    const currentUrl = page.url ?? '';
    const siteTitle = websiteConfig.title || 'Flazpedia';
    const shortTitle = websiteConfig.short_title || '';
    const brandSubtitle = shortTitle && shortTitle !== siteTitle ? shortTitle : 'Panel Admin';
    const displayName = admin?.full_name || admin?.username || user?.full_name || user?.username || 'Admin';
    const adminLevel = admin?.level ?? null;
    const initial = displayName.charAt(0).toUpperCase();

    const logoLarge = resolveBrandImage(websiteConfig.logo);
    const logoSmall = resolveBrandImage(websiteConfig.logo_sm) ?? logoLarge;

    const [sidebarOpen, setSidebarOpen] = useState(false);
    const [desktopSidebarOpen, setDesktopSidebarOpen] = useState(readDesktopSidebarOpen);
    const [isDesktop, setIsDesktop] = useState(
        () => typeof window !== 'undefined' && window.matchMedia('(min-width: 768px)').matches,
    );
    const [openMenus, setOpenMenus] = useState({});

    const [csrfToken] = useState(() => {
        if (typeof document === 'undefined') {
            return null;
        }

        return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? null;
    });

    useEffect(() => {
        setSidebarOpen(false);
    }, [page.url]);

    useEffect(() => {
        try {
            window.localStorage.setItem(SIDEBAR_STORAGE_KEY, desktopSidebarOpen ? 'open' : 'collapsed');
        } catch (error) {
            // localStorage diblokir: state sidebar tetap berlaku per sesi.
        }
    }, [desktopSidebarOpen]);

    useEffect(() => {
        if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') {
            return undefined;
        }

        const mediaQuery = window.matchMedia('(min-width: 768px)');
        const handleChange = (event) => setIsDesktop(event.matches);

        if (typeof mediaQuery.addEventListener === 'function') {
            mediaQuery.addEventListener('change', handleChange);

            return () => mediaQuery.removeEventListener('change', handleChange);
        }

        mediaQuery.addListener(handleChange);

        return () => mediaQuery.removeListener(handleChange);
    }, []);

    // Tutup drawer mobile dengan Escape (pengganti perilaku Sheet).
    useEffect(() => {
        if (!sidebarOpen) {
            return undefined;
        }

        const handleKeyDown = (event) => {
            if (event.key === 'Escape') {
                setSidebarOpen(false);
            }
        };

        window.addEventListener('keydown', handleKeyDown);

        return () => window.removeEventListener('keydown', handleKeyDown);
    }, [sidebarOpen]);

    // Badge tiket defensif: hanya angka valid > 0 yang tampil.
    const unreadTicketRaw = page.props?.unreadTicketsCountAdmin ?? page.props?.unread_ticket;
    const unreadTicket =
        unreadTicketRaw === null || unreadTicketRaw === undefined || Number.isNaN(Number(unreadTicketRaw))
            ? 0
            : Number(unreadTicketRaw);

    // Judul halaman: prop `title` bila ada, lalu label menu paling spesifik
    // untuk URL aktif, fallback ke nama area.
    const activeMenuItem = flattenMenu(NAV_MENU)
        .filter((item) => item.href && isActive(currentUrl, item.href))
        .sort((a, b) => b.href.length - a.href.length)[0];
    const pageTitle = title || activeMenuItem?.label || 'Dashboard';

    // Breadcrumb: normalisasi `{ label, href }` Flazpedia dan `{ title, href }`
    // wuzzuser; fallback satu item (halaman saat ini) bila prop kosong.
    const normalizedBreadcrumbs = (Array.isArray(breadcrumbs) ? breadcrumbs : [])
        .map((item) => ({
            label: item?.label ?? item?.title ?? '',
            href: item?.href ?? null,
        }))
        .filter((item) => item.label);
    const breadcrumbItems =
        normalizedBreadcrumbs.length > 0
            ? normalizedBreadcrumbs
            : [{ label: pageTitle, href: currentUrl.split('?')[0] }];

    const toggleMenuState = (label, open) => {
        setOpenMenus((previous) => ({ ...previous, [label]: open }));
    };

    const closeSidebar = () => setSidebarOpen(false);

    const toggleSidebar = () => {
        if (typeof window !== 'undefined' && window.matchMedia('(min-width: 768px)').matches) {
            setDesktopSidebarOpen((open) => !open);
        } else {
            setSidebarOpen((open) => !open);
        }
    };

    const sidebarBrand = (
        <Link
            href="/admin"
            onClick={closeSidebar}
            className="flex w-full items-center gap-2 rounded-md p-2 text-left transition-colors hover:bg-sidebar-accent"
            aria-label={siteTitle}
        >
            <div className="flex size-8 shrink-0 items-center justify-center rounded-lg border-ring bg-primary text-sidebar-primary-foreground ring-[1.5px] ring-ring">
                <BrandLogo src={logoSmall} alt={siteTitle} />
            </div>
            <div className="grid min-w-0 flex-1 text-left text-sm leading-tight">
                <span className="truncate text-sm font-semibold text-primary">{siteTitle}</span>
                <span className="truncate text-xs">{brandSubtitle}</span>
            </div>
        </Link>
    );

    const sidebarContent = (
        <>
            <div className="shrink-0 p-2">{sidebarBrand}</div>

            <div className="flex min-h-0 flex-1 flex-col overflow-y-auto">
                <div className="p-2">
                    <div className="flex h-8 items-center rounded-md px-2 text-xs font-medium text-sidebar-foreground/70">
                        Menu
                    </div>
                    <nav className="flex w-full min-w-0 flex-col gap-1" aria-label="Menu admin">
                        {admin || user ? (
                            NAV_MENU.map((item) =>
                                item.children ? (
                                    <NavGroup
                                        key={item.label}
                                        group={item}
                                        currentUrl={currentUrl}
                                        openMenus={openMenus}
                                        onToggleMenu={toggleMenuState}
                                        onNavigate={closeSidebar}
                                    />
                                ) : (
                                    <NavItem
                                        key={item.label}
                                        item={item}
                                        currentUrl={currentUrl}
                                        unreadTicket={unreadTicket}
                                        onNavigate={closeSidebar}
                                    />
                                ),
                            )
                        ) : (
                            // Cabang tamu: href CI base_url('admin') -> /admin/login.
                            <Link
                                href="/admin/login"
                                onClick={closeSidebar}
                                className={cn(MENU_ITEM_CLASS, MENU_ITEM_IDLE_CLASS)}
                            >
                                <LogIn className="size-4 shrink-0" />
                                <span className="truncate">Login</span>
                            </Link>
                        )}
                    </nav>
                </div>
            </div>
        </>
    );

    const adminMenu = admin || user ? (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Avatar className="size-8 cursor-pointer rounded-lg">
                    <AvatarFallback className="rounded-lg text-xs font-semibold">{initial}</AvatarFallback>
                </Avatar>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-60">
                <DropdownMenuLabel className="p-0 font-normal">
                    <div className="flex items-center gap-2 px-1 py-1.5 text-left text-sm">
                        <Avatar className="size-8 rounded-lg">
                            <AvatarFallback className="rounded-lg text-xs font-semibold">{initial}</AvatarFallback>
                        </Avatar>
                        <div className="grid flex-1 leading-tight">
                            <span className="truncate font-semibold">{displayName}</span>
                            <span className="truncate text-xs text-muted-foreground">
                                {adminLevel || admin?.email || user?.email || 'Admin'}
                            </span>
                        </div>
                    </div>
                </DropdownMenuLabel>
                <DropdownMenuSeparator />
                <DropdownMenuItem asChild>
                    <Link href="/admin" className="flex w-full items-center gap-2">
                        <LayoutDashboard />
                        Dashboard
                    </Link>
                </DropdownMenuItem>
                <DropdownMenuItem asChild>
                    <Link href="/admin/admin" className="flex w-full items-center gap-2">
                        <UserCog />
                        Kelola Admin
                    </Link>
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                <form method="post" action="/admin/logout">
                    {csrfToken && <input type="hidden" name="_token" value={csrfToken} />}
                    <DropdownMenuItem asChild>
                        <button type="submit" className="flex w-full cursor-pointer items-center gap-2">
                            <LogOut />
                            Logout
                        </button>
                    </DropdownMenuItem>
                </form>
            </DropdownMenuContent>
        </DropdownMenu>
    ) : (
        <Button asChild size="sm" variant="outline">
            <Link href="/admin/login">
                <LogIn />
                Login Admin
            </Link>
        </Button>
    );

    return (
        <div className="group/sidebar-wrapper flex min-h-svh w-full min-w-0 max-w-full bg-sidebar">
            <aside
                className={cn(
                    'sticky top-0 hidden h-svh shrink-0 overflow-hidden transition-[width] duration-200 ease-linear md:block',
                    desktopSidebarOpen ? 'w-64 p-2' : 'w-0 p-0',
                )}
            >
                <div className="flex h-full w-60 flex-col bg-sidebar text-sidebar-foreground">{sidebarContent}</div>
            </aside>

            <div
                className={cn(
                    'relative m-2 flex min-h-[calc(100svh-1rem)] min-w-0 w-full max-w-full flex-1 flex-col overflow-x-clip rounded-xl bg-background shadow-sm',
                    desktopSidebarOpen ? 'ml-0' : 'ml-2',
                )}
            >
                <header className="flex h-16 min-w-0 max-w-full shrink-0 items-center gap-2">
                    <div className="flex w-full min-w-0 items-center gap-2 px-3 sm:px-4">
                        <Button
                            variant="outline"
                            className="h-8 shrink-0 gap-2 px-2.5 text-sm font-normal"
                            aria-label={isDesktop ? (desktopSidebarOpen ? 'Sembunyikan menu' : 'Tampilkan menu') : 'Buka menu'}
                            aria-expanded={isDesktop ? desktopSidebarOpen : sidebarOpen}
                            onClick={toggleSidebar}
                        >
                            <PanelLeft className="size-4" />
                            Menu
                        </Button>
                        <Separator orientation="vertical" className="mr-2 h-4 shrink-0" />
                        <nav className="hidden min-w-0 sm:block" aria-label="Breadcrumb">
                            <ol className="flex min-w-0 items-center gap-1.5 text-sm">
                                {breadcrumbItems.map((item, index) => {
                                    const isLast = index === breadcrumbItems.length - 1;

                                    return (
                                        <li key={`${item.label}-${index}`} className="flex items-center gap-1.5">
                                            {isLast ? (
                                                <span className="font-medium text-foreground">{item.label}</span>
                                            ) : item.href ? (
                                                <Link href={item.href} className="text-muted-foreground hover:text-foreground">
                                                    {item.label}
                                                </Link>
                                            ) : (
                                                <span className="text-muted-foreground">{item.label}</span>
                                            )}
                                            {!isLast && <ChevronRight className="size-3.5 text-muted-foreground" />}
                                        </li>
                                    );
                                })}
                            </ol>
                        </nav>
                        <div className="ml-auto flex shrink-0 items-center gap-2">
                            {adminMenu}
                            <AppearanceDropdown />
                        </div>
                    </div>
                </header>

                <main className="flex min-w-0 max-w-full flex-1 flex-col gap-4 p-4 pt-0">{children}</main>
            </div>

            {sidebarOpen && (
                <div className="fixed inset-0 z-40 md:hidden">
                    <div className="fixed inset-0 bg-black/50" aria-hidden="true" onClick={closeSidebar} />
                    <div
                        className="fixed inset-y-0 left-0 flex w-64 max-w-[80vw] flex-col bg-sidebar p-2 text-sidebar-foreground shadow-xl"
                        role="dialog"
                        aria-modal="true"
                        aria-label="Menu admin"
                    >
                        <div className="flex h-full w-full flex-col bg-sidebar text-sidebar-foreground">
                            {sidebarContent}
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
