import { Link, usePage } from '@inertiajs/react';
import {
    ChevronDown,
    Cpu,
    CreditCard,
    FileText,
    Globe,
    Image as ImageIcon,
    LayoutDashboard,
    LogIn,
    LogOut,
    Menu,
    Moon,
    Newspaper,
    Server,
    Settings,
    ShoppingCart,
    Sun,
    Ticket,
    UserCog,
    Users,
    Wallet,
    X,
} from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';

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
 * (sidebar kiri w-64 + topbar sticky, avatar dropdown, appearance toggle).
 * Struktur menu, label, urutan, dan badge dipertahankan persis layout admin
 * sebelumnya (turunan sidebar main_tes.php CI), termasuk item tanpa route
 * yang tetap tampil sebagai teks non-link.
 *
 * Kontrak: default export, menerima `children` (dan opsional `title`,
 * `websiteConfig`, `auth`).
 * Shared props yang dipakai: `websiteConfig` (title, short_title,
 * footer_website, footer) dan `auth.admin` (full_name, username, level);
 * `auth.user` hanya fallback nama. Badge tiket dibaca defensif dari
 * `unreadTicketsCountAdmin` / `unread_ticket` bila tersedia berupa angka.
 *
 * Catatan migrasi: CSS tema CI (/flaz/admin/**) tidak lagi dimuat; seluruh
 * ikon memakai lucide-react dan link internal memakai <Link> Inertia.
 */

const THEME_KEY = 'flz-theme';

// Ukuran logo dibatasi inline style: preflight Tailwind mengabaikan atribut
// height/width HTML sehingga tanpa ini logo bisa tampil jumbo.
const LOGO_STYLE = { height: 36, width: 'auto', maxWidth: 140, objectFit: 'contain' };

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
            { label: 'Laporan', href: '/admin/order/report' },
        ],
    },
    {
        label: 'Deposit',
        icon: Wallet,
        children: [
            { label: 'Kirim Saldo', href: '/admin/deposit/direct' },
            { label: 'Metode Deposit', href: '/admin/deposit-method' },
            { label: 'Deposit', href: '/admin/deposit' },
            { label: 'Laporan', href: '/admin/deposit/report' },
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

// Karakter Windows-1252 (0x80-0x9F) di luar rentang Latin-1 U+0080..U+00FF.
const CP1252_BYTES = new Map([
    ['€', 0x80],
    ['‚', 0x82],
    ['ƒ', 0x83],
    ['„', 0x84],
    ['…', 0x85],
    ['†', 0x86],
    ['‡', 0x87],
    ['ˆ', 0x88],
    ['‰', 0x89],
    ['Š', 0x8a],
    ['‹', 0x8b],
    ['Œ', 0x8c],
    ['Ž', 0x8e],
    ['‘', 0x91],
    ['’', 0x92],
    ['“', 0x93],
    ['”', 0x94],
    ['•', 0x95],
    ['–', 0x96],
    ['—', 0x97],
    ['˜', 0x98],
    ['™', 0x99],
    ['š', 0x9a],
    ['›', 0x9b],
    ['œ', 0x9c],
    ['ž', 0x9e],
    ['Ÿ', 0x9f],
]);

/**
 * Pulihkan mojibake UTF-8 <-> Latin-1/Windows-1252 (mis. "Â©" -> "©").
 * Hanya run karakter yang dapat dipetakan balik ke byte Latin-1/cp1252 lalu
 * membentuk sequence UTF-8 valid dengan karakter lebih sedikit yang diubah;
 * teks normal dan karakter asli lain (emoji, huruf Indonesia) dibiarkan.
 */
function repairMojibake(value) {
    if (typeof value !== 'string' || !value || typeof TextDecoder === 'undefined') {
        return value;
    }

    let current = value;

    // Ulangi maksimal 2x untuk menangani double-encoding.
    for (let pass = 0; pass < 2; pass += 1) {
        let result = '';
        let chars = '';
        let bytes = [];

        const flush = () => {
            if (!chars) {
                return;
            }

            const charCount = chars.length;

            if (charCount > 1) {
                try {
                    const decoded = new TextDecoder('utf-8', { fatal: true }).decode(Uint8Array.from(bytes));

                    if (decoded.length < charCount) {
                        result += decoded;
                        chars = '';
                        bytes = [];

                        return;
                    }
                } catch (error) {
                    // Bukan sequence UTF-8 valid: biarkan teks asli.
                }
            }

            result += chars;
            chars = '';
            bytes = [];
        };

        for (const char of current) {
            const codePoint = char.codePointAt(0);
            const mapped = codePoint >= 0x80 && codePoint <= 0xff ? codePoint : CP1252_BYTES.get(char);

            if (mapped === undefined) {
                flush();
                result += char;

                continue;
            }

            chars += char;
            bytes.push(mapped);
        }

        flush();

        if (result === current) {
            break;
        }

        current = result;
    }

    return current;
}

/**
 * convert_text CI hanya menukar {{ WEBSITE_TITLE }} dan {{ DATE_NOW }}
 * (-> tahun); hasil render tetap teks polos di sini, bukan HTML.
 * Mojibake legacy (mis. "Â©") diperbaiki saat render, tanpa ubah database.
 */
function convertFooterText(value, siteTitle, year) {
    if (typeof value !== 'string' || !value.trim()) {
        return null;
    }

    return repairMojibake(value)
        .replace(/\{\{\s*WEBSITE_TITLE\s*\}\}/gi, siteTitle)
        .replace(/\{\{\s*DATE_NOW\s*\}\}/gi, String(year))
        .trim();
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
        // localStorage diblokir: tema tetap berlaku untuk sesi berjalan.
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

function LogoImage({ src, alt }) {
    const [broken, setBroken] = useState(false);

    useEffect(() => {
        setBroken(false);
    }, [src]);

    if (!src || broken) {
        return null;
    }

    return <img src={src} alt={alt || ''} style={LOGO_STYLE} onError={() => setBroken(true)} />;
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
                className="flex cursor-not-allowed items-center gap-2 rounded-md px-3 py-2 text-sm text-sidebar-foreground/50"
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
            className={cn(
                'flex items-center gap-2 rounded-md px-3 py-2 text-sm transition-colors',
                active
                    ? 'bg-sidebar-accent font-medium text-sidebar-accent-foreground'
                    : 'text-sidebar-foreground/80 hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
            )}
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

function NavGroup({ group, currentUrl, unreadTicket, openMenus, onToggleMenu, onNavigate }) {
    const Icon = group.icon;
    const childActive = group.children.some((child) => isActive(currentUrl, child.href));
    const open = openMenus[group.label] ?? childActive;

    return (
        <div>
            <button
                type="button"
                aria-expanded={open}
                onClick={() => onToggleMenu(group.label, !open)}
                className={cn(
                    'flex w-full items-center gap-2 rounded-md px-3 py-2 text-sm transition-colors',
                    childActive
                        ? 'bg-sidebar-accent font-medium text-sidebar-accent-foreground'
                        : 'hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
                )}
            >
                {Icon && <Icon className="size-4 shrink-0" />}
                <span className="flex-1 truncate text-left">{group.label}</span>
                <ChevronDown className={cn('size-4 shrink-0 transition-transform', open && 'rotate-180')} />
            </button>
            {open && (
                <div className="mt-1 ml-4 space-y-1 border-l border-sidebar-border pl-2">
                    {group.children.map((child) => {
                        const childIsActive = isActive(currentUrl, child.href);

                        if (!child.href) {
                            return (
                                <span
                                    key={`${child.label}-none`}
                                    className="block rounded-md px-3 py-1.5 text-sm text-muted-foreground opacity-60"
                                    aria-disabled="true"
                                    title="Halaman belum tersedia"
                                >
                                    {child.label}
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
                                    'block rounded-md px-3 py-1.5 text-sm transition-colors',
                                    childIsActive
                                        ? 'bg-sidebar-accent font-medium text-sidebar-accent-foreground'
                                        : 'text-sidebar-foreground/80 hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
                                )}
                            >
                                {child.label}
                            </Link>
                        );
                    })}
                </div>
            )}
        </div>
    );
}

export default function AdminLayout({ children, title, websiteConfig: websiteConfigProp, auth: authProp }) {
    const page = usePage();
    const websiteConfig = websiteConfigProp ?? page.props?.websiteConfig ?? {};
    const auth = authProp ?? page.props?.auth ?? {};
    const admin = auth?.admin ?? null;
    const user = auth?.user ?? null;

    const currentUrl = page.url ?? '';
    const siteTitle = websiteConfig.title || 'Flazpedia';
    const brandText = websiteConfig.short_title || siteTitle;
    const displayName = admin?.full_name || admin?.username || user?.full_name || user?.username || 'Admin';
    const adminLevel = admin?.level ?? null;
    const initial = displayName.charAt(0).toUpperCase();
    const year = new Date().getFullYear();

    const logoLarge = resolveBrandImage(websiteConfig.logo);
    const logoSmall = resolveBrandImage(websiteConfig.logo_sm) ?? logoLarge;

    const [sidebarOpen, setSidebarOpen] = useState(false);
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

    const footerText = useMemo(() => {
        const converted =
            convertFooterText(websiteConfig.footer_website, siteTitle, year) ??
            convertFooterText(websiteConfig.footer, siteTitle, year) ??
            siteTitle;

        return converted.endsWith('.') ? converted : `${converted}.`;
    }, [websiteConfig.footer_website, websiteConfig.footer, siteTitle, year]);

    // Judul halaman: prop `title` bila ada, lalu label menu paling spesifik
    // untuk URL aktif, fallback ke nama area.
    const activeMenuItem = flattenMenu(NAV_MENU)
        .filter((item) => item.href && isActive(currentUrl, item.href))
        .sort((a, b) => b.href.length - a.href.length)[0];
    const pageTitle = title || activeMenuItem?.label || 'Dashboard';

    const toggleMenuState = (label, open) => {
        setOpenMenus((previous) => ({ ...previous, [label]: open }));
    };

    const closeSidebar = () => setSidebarOpen(false);

    const sidebarBrand = (
        <Link
            href="/admin"
            onClick={closeSidebar}
            className="flex items-center gap-2 rounded-md px-2 py-1.5 transition-colors hover:bg-sidebar-accent"
            aria-label={siteTitle}
        >
            <LogoImage src={logoSmall} alt={brandText} />
            <span className="truncate text-sm font-semibold">{brandText}</span>
        </Link>
    );

    const sidebarContent = (
        <>
            <div className="flex h-16 shrink-0 items-center gap-2 border-b border-sidebar-border px-3">
                {sidebarBrand}
                <Button variant="ghost" size="icon" className="ml-auto md:hidden" aria-label="Tutup menu" onClick={closeSidebar}>
                    <X />
                </Button>
            </div>

            <nav className="flex-1 overflow-y-auto px-3 py-3" aria-label="Menu admin">
                <p className="mb-1 px-3 text-xs font-semibold tracking-wider text-muted-foreground uppercase">Main Menu</p>
                {admin || user ? (
                    <div className="space-y-1">
                        {NAV_MENU.map((item) =>
                            item.children ? (
                                <NavGroup
                                    key={item.label}
                                    group={item}
                                    currentUrl={currentUrl}
                                    unreadTicket={unreadTicket}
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
                        )}
                    </div>
                ) : (
                    // Cabang tamu: href CI base_url('admin') -> /admin/login.
                    <Link
                        href="/admin/login"
                        onClick={closeSidebar}
                        className="flex items-center gap-2 rounded-md px-3 py-2 text-sm transition-colors hover:bg-sidebar-accent hover:text-sidebar-accent-foreground"
                    >
                        <LogIn className="size-4 shrink-0" />
                        <span className="truncate">Login</span>
                    </Link>
                )}
            </nav>

            <div className="shrink-0 border-t border-sidebar-border px-4 py-3">
                {admin || user ? (
                    <div className="mb-2 flex items-center gap-2">
                        <Avatar className="size-8">
                            <AvatarFallback className="text-xs font-semibold">{initial}</AvatarFallback>
                        </Avatar>
                        <div className="min-w-0">
                            <p className="truncate text-sm font-medium">{displayName}</p>
                            {adminLevel && <p className="truncate text-xs text-muted-foreground">{adminLevel}</p>}
                        </div>
                    </div>
                ) : null}
                <p className="text-xs text-muted-foreground">
                    &copy; {year} {brandText}
                </p>
            </div>
        </>
    );

    const adminMenu = admin || user ? (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="ghost" className="h-9 gap-2 px-1.5">
                    <Avatar className="size-8">
                        <AvatarFallback className="text-xs font-semibold">{initial}</AvatarFallback>
                    </Avatar>
                    <span className="hidden max-w-32 truncate text-sm font-medium sm:inline">{displayName}</span>
                    <ChevronDown className="size-4 text-muted-foreground" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-60">
                <DropdownMenuLabel className="p-0 font-normal">
                    <div className="flex items-center gap-2 px-1 py-1.5 text-left text-sm">
                        <Avatar className="size-8">
                            <AvatarFallback className="text-xs font-semibold">{initial}</AvatarFallback>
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
        <div className="min-h-screen bg-background">
            <div className="flex">
                <aside className="sticky top-0 hidden h-screen w-64 shrink-0 flex-col border-r border-sidebar-border bg-sidebar text-sidebar-foreground md:flex">
                    {sidebarContent}
                </aside>

                <div className="flex min-h-screen min-w-0 flex-1 flex-col">
                    <header className="sticky top-0 z-30 flex h-14 items-center gap-3 border-b bg-background/80 px-4 backdrop-blur">
                        <Button
                            variant="ghost"
                            size="icon"
                            className="size-9 md:hidden"
                            aria-label="Buka menu"
                            aria-expanded={sidebarOpen}
                            onClick={() => setSidebarOpen(true)}
                        >
                            <Menu />
                        </Button>

                        <div className="min-w-0">
                            <h1 className="truncate text-sm font-semibold">{pageTitle}</h1>
                            <p className="hidden truncate text-xs text-muted-foreground sm:block">Panel Admin {siteTitle}</p>
                        </div>

                        <div className="ml-auto flex items-center gap-2">
                            <ThemeToggle />
                            <Separator orientation="vertical" className="hidden h-6 sm:block" />
                            {adminMenu}
                        </div>
                    </header>

                    <main className="p-4 md:p-6">
                        <div className="w-full">{children}</div>
                    </main>

                    <footer className="border-t px-4 py-4 md:px-6">
                        <div className="w-full">
                            <p className="text-xs text-muted-foreground">{footerText}</p>
                        </div>
                    </footer>
                </div>
            </div>

            {sidebarOpen && (
                <div className="fixed inset-0 z-40 md:hidden">
                    <div className="fixed inset-0 bg-black/50" aria-hidden="true" onClick={closeSidebar} />
                    <div
                        className="fixed inset-y-0 left-0 flex w-64 max-w-[80vw] flex-col border-r border-sidebar-border bg-sidebar text-sidebar-foreground shadow-xl"
                        role="dialog"
                        aria-modal="true"
                        aria-label="Menu admin"
                    >
                        {sidebarContent}
                    </div>
                </div>
            )}
        </div>
    );
}
