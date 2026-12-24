import { Link, router, usePage } from '@inertiajs/react';
import {
    Activity,
    ArrowLeftRight,
    Banknote,
    Check,
    ChevronDown,
    ChevronRight,
    Code,
    Crown,
    FileText,
    Globe,
    History,
    Home,
    LayoutDashboard,
    LogIn,
    LogOut,
    Megaphone,
    Moon,
    Newspaper,
    PanelLeft,
    RefreshCw,
    Server,
    Settings,
    ShoppingCart,
    Sun,
    Ticket,
    UserPlus,
    Users,
    Wallet,
    X,
} from 'lucide-react';
import { Fragment, useEffect, useMemo, useState } from 'react';

import { Avatar, AvatarFallback } from '../components/ui/avatar.jsx';
import { Badge } from '../components/ui/badge.jsx';
import { Button } from '../components/ui/button.jsx';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '../components/ui/dialog.jsx';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '../components/ui/dropdown-menu.jsx';
import { brandThemeStyle, cn, formatDateTime, formatRupiah } from '../lib/utils.js';

/**
 * Layout area pengguna Flazpedia — shell shadcn mengikuti pola wuzzuser
 * (app-layout + app-sidebar): sidebar kiri w-64 + topbar sticky, avatar
 * dropdown, appearance toggle. Struktur menu, label, urutan, badge, popup
 * informasi, dan perilaku logout dipertahankan dari layout CI sebelumnya.
 *
 * Kontrak: default export, menerima `children` (dan opsional `title`,
 * `websiteConfig`, `auth`).
 * Shared props yang dipakai: `websiteConfig` (title, short_title, logo,
 * logo_sm, hall_of_fame_show, monitoring_show, register_show), `auth.user`
 * (username, full_name, email, balance, level, is_read_popup), serta data
 * opsional `info_popup`, `unread_ticket`, `more_pages` yang tetap dibaca
 * defensif dari page.props.
 *
 * Catatan migrasi: CSS tema CI (/flaz/selfs/**) tidak lagi dimuat; seluruh
 * ikon memakai lucide-react dan link internal memakai <Link> Inertia.
 */

const THEME_KEY = 'flz-theme';

// Warna badge kategori popup informasi mengikuti `Lib::status_info()` CI.
const POPUP_CATEGORY_VARIANTS = {
    info: 'blue',
    service: 'default',
    maintenance: 'red',
    update: 'amber',
};

function popupCategoryVariant(category) {
    const key = String(category ?? '').trim().toLowerCase();

    return POPUP_CATEGORY_VARIANTS[key] ?? 'secondary';
}

// Ukuran logo dibatasi inline style: preflight Tailwind mengabaikan atribut
// height/width HTML sehingga tanpa ini logo bisa tampil jumbo.
const LOGO_STYLE = { height: 28, width: 'auto', maxWidth: 28, objectFit: 'contain' };

function isActive(currentUrl, href) {
    if (!currentUrl || !href) {
        return false;
    }

    const path = currentUrl.split('?')[0];

    if (href === '/dashboard') {
        return path === '/dashboard' || path === '/dashboard/' || path === '/';
    }

    // Subroute order (`/order/history`, `/order/refill-history`, dst.) punya
    // menu sendiri, jadi "Buat Pesanan" hanya aktif tepat di `/order`.
    if (href === '/order') {
        return path === '/order' || path === '/order/';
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

// Sanitasi konten HTML popup informasi (data admin legacy) tanpa dependency:
// hanya tag/atribut aman yang lolos, sisanya dibuang atau di-unwrap.
const POPUP_ALLOWED_TAGS = new Set([
    'p',
    'br',
    'strong',
    'b',
    'em',
    'i',
    'u',
    's',
    'del',
    'ins',
    'span',
    'div',
    'ul',
    'ol',
    'li',
    'a',
    'h1',
    'h2',
    'h3',
    'h4',
    'h5',
    'h6',
    'blockquote',
    'code',
    'pre',
    'hr',
    'small',
    'sub',
    'sup',
]);

const POPUP_DANGEROUS_TAGS = new Set([
    'script',
    'style',
    'iframe',
    'object',
    'embed',
    'form',
    'input',
    'button',
    'textarea',
    'select',
    'option',
    'link',
    'meta',
    'base',
    'svg',
    'math',
    'template',
    'noscript',
]);

function escapePopupHtml(value) {
    return value
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function sanitizePopupHref(value) {
    if (typeof value !== 'string') {
        return null;
    }

    const trimmed = value.trim();

    if (!trimmed) {
        return null;
    }

    // Path relatif tunggal atau anchor halaman.
    if (trimmed.startsWith('/') && !trimmed.startsWith('//') && !trimmed.startsWith('/\\')) {
        return trimmed;
    }

    if (trimmed.startsWith('#')) {
        return trimmed;
    }

    if (/^(https?:\/\/|mailto:|tel:)/i.test(trimmed)) {
        return trimmed;
    }

    return null;
}

function sanitizePopupChildren(parent) {
    // Snapshot diperlukan karena node bisa dihapus/di-unwrap saat iterasi.
    const children = Array.from(parent.childNodes);

    children.forEach((node) => {
        // Komentar HTML tidak perlu ikut dirender.
        if (node.nodeType === 8) {
            parent.removeChild(node);
            return;
        }

        if (node.nodeType !== 1) {
            return;
        }

        const tag = node.tagName.toLowerCase();

        if (POPUP_DANGEROUS_TAGS.has(tag)) {
            parent.removeChild(node);
            return;
        }

        if (!POPUP_ALLOWED_TAGS.has(tag)) {
            // Tag netral: buang pembungkusnya, pertahankan isi yang sudah disaring.
            sanitizePopupChildren(node);

            const fragment = (parent.ownerDocument ?? document).createDocumentFragment();

            while (node.firstChild) {
                fragment.appendChild(node.firstChild);
            }

            parent.replaceChild(fragment, node);
            return;
        }

        const rawHref = tag === 'a' ? node.getAttribute('href') : null;

        // Semua atribut (on*, style, class, dst.) dibuang.
        while (node.attributes.length > 0) {
            node.removeAttribute(node.attributes[0].name);
        }

        if (tag === 'a') {
            const safeHref = sanitizePopupHref(rawHref);

            if (safeHref) {
                node.setAttribute('href', safeHref);
                node.setAttribute('target', '_blank');
                node.setAttribute('rel', 'noopener noreferrer nofollow');
            }
        }

        sanitizePopupChildren(node);
    });
}

/**
 * Render konten HTML legacy popup sebagai HTML terformat yang aman.
 * Non-string/kosong -> ''. Saat SSR (tanpa DOM) teks di-escape agar aman.
 */
function sanitizePopupHtml(value) {
    if (typeof value !== 'string' || value === '') {
        return '';
    }

    if (typeof document === 'undefined') {
        return escapePopupHtml(value);
    }

    const template = document.createElement('template');
    template.innerHTML = value;

    sanitizePopupChildren(template.content);

    return template.innerHTML;
}

/**
 * Tampilkan tanggal popup: format Indonesia bila tanggal bisa diparse,
 * selain itu teks asli dari server (jangan menelan informasi).
 */
function displayDateTime(value) {
    const formatted = formatDateTime(value);

    if (formatted !== '-') {
        return formatted;
    }

    return value ? String(value) : null;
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
            variant="outline"
            size="icon"
            className="size-9 rounded-xl"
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

/**
 * Daftar menu user — label, urutan, dan pengelompokan dipertahankan persis
 * layout sebelumnya (turunan sidebar new.php CI). Hanya ikon yang berganti
 * ke lucide-react.
 */
function buildMenu({ websiteConfig, user, morePages }) {
    const sitemapItem = (hrefOfSlug) => ({
        label: 'Sitemap',
        icon: Globe,
        children: morePages.map((morePage) => ({
            label: morePage?.title,
            href: morePage?.slug ? hrefOfSlug(morePage.slug) : null,
        })),
    });

    if (!user) {
        const guestItems = [
            { label: 'Halaman Utama', href: '/', icon: Home },
            { label: 'Login', href: '/login', icon: LogIn },
        ];

        if (websiteConfig.register_show === 'on') {
            guestItems.push({ label: 'Register', href: '/register', icon: UserPlus });
        }

        guestItems.push({ label: 'Daftar Harga', href: '/price-list', icon: Server });

        if (morePages.length > 0) {
            guestItems.push(sitemapItem((slug) => `/page/${slug}`));
        }

        return [{ label: null, items: guestItems }];
    }

    const menu = [];

    // Staff hanya bila level <> 'Member'.
    if (user.level && user.level !== 'Member') {
        menu.push({
            label: 'Staff',
            items: [
                {
                    label: 'Menu Staff',
                    icon: Users,
                    children: [
                        { label: 'Tambah Pengguna', href: '/staff/users/create', icon: UserPlus },
                        { label: 'Transfer Saldo', href: '/staff/users/create', icon: ArrowLeftRight },
                        { label: 'Refferal', href: '/staff/referral', icon: Users },
                    ],
                },
            ],
        });
    }

    const mainItems = [{ label: 'Dasbor', href: '/dashboard', icon: LayoutDashboard }];

    if (websiteConfig.hall_of_fame_show === 'on') {
        mainItems.push({ label: 'Peringkat', href: '/hall-of-fame', icon: Crown });
    }

    mainItems.push(
        { label: 'Buat Pesanan', href: '/order', icon: ShoppingCart },
        { label: 'Riwayat Pemesanan', href: '/order/history', icon: History },
        { label: 'Refill', href: '/order/refill-history', icon: RefreshCw },
        { label: 'Deposit', href: '/deposit/new', icon: Wallet },
        { label: 'Riwayat Deposit', href: '/deposit/history', icon: Banknote },
        { label: 'Tiket', href: '/ticket', icon: Ticket, badge: true },
        { label: 'Layanan', href: '/price-list', icon: Server },
        { label: 'Berita', href: '/info', icon: Newspaper },
        { label: 'Pembaruan Layanan', href: '/service-log', icon: FileText },
    );

    if (websiteConfig.monitoring_show === 'on') {
        mainItems.push({ label: 'Monitoring Layanan', href: '/monitoring', icon: Activity });
    }

    mainItems.push({ label: 'Dokumentasi API', href: '/api/documentation', icon: Code });

    menu.push({ label: 'Menu', items: mainItems });

    menu.push({
        label: 'Akun',
        items: [
            { label: 'Pengaturan', href: '/user/settings', icon: Settings },
            { label: 'Mutasi Saldo', href: '/user/log-balance-usage', icon: Banknote },
            { label: 'Log Login', href: '/user/log-login', icon: LogIn },
        ],
    });

    if (morePages.length > 0) {
        menu.push({ label: 'Sitemap', items: [sitemapItem((slug) => `/page/${slug}`)] });
    }

    return menu;
}

function flattenMenu(menu) {
    const flat = [];

    menu.forEach((section) => {
        section.items.forEach((item) => {
            if (item.children) {
                item.children.forEach((child) => flat.push(child));
            } else {
                flat.push(item);
            }
        });
    });

    return flat;
}

function NavItem({ item, currentUrl, unreadTicket, onNavigate }) {
    const Icon = item.icon;
    const active = isActive(currentUrl, item.href);
    const badge = item.badge ? Number(unreadTicket ?? 0) : 0;

    const className = cn(
        'flex items-center gap-2 rounded-xl px-3 py-2 text-sm transition-colors',
        active
            ? 'bg-white/15 font-medium text-white shadow-sm'
            : 'text-white/80 hover:bg-white/10 hover:text-white',
    );

    if (!item.href) {
        return (
            <span className={cn(className, 'cursor-not-allowed text-white/50 opacity-60')} aria-disabled="true" title="Halaman belum tersedia">
                {Icon && <Icon className="size-4 shrink-0" />}
                <span className="truncate">{item.label}</span>
            </span>
        );
    }

    return (
        <Link href={item.href} onClick={onNavigate} aria-current={active ? 'page' : undefined} className={className}>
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

function NavGroup({ group, currentUrl, unreadTicket, openGroups, onToggleGroup, onNavigate }) {
    const Icon = group.icon;
    const childActive = group.children.some((child) => isActive(currentUrl, child.href));
    const open = openGroups[group.label] ?? childActive;

    return (
        <div>
            <button
                type="button"
                aria-expanded={open}
                onClick={() => onToggleGroup(group.label, !open)}
                className={cn(
                    'flex w-full items-center gap-2 rounded-xl px-3 py-2 text-sm transition-colors',
                    childActive
                        ? 'bg-white/15 font-medium text-white shadow-sm'
                        : 'text-white/80 hover:bg-white/10 hover:text-white',
                )}
            >
                {Icon && <Icon className="size-4 shrink-0" />}
                <span className="flex-1 truncate text-left">{group.label}</span>
                <ChevronDown className={cn('size-4 shrink-0 transition-transform', open && 'rotate-180')} />
            </button>
            {open && (
                <div className="mt-1 ml-4 space-y-1 pl-2">
                    {group.children.map((child) => {
                        const childIsActive = isActive(currentUrl, child.href);

                        if (!child.href || !child.label) {
                            return (
                                <span
                                    key={`${child.label}-none`}
                                    className="block rounded-xl px-3 py-1.5 text-sm text-white/50 opacity-60"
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
                                    'block rounded-xl px-3 py-1.5 text-sm transition-colors',
                                    childIsActive
                                        ? 'bg-white/15 font-medium text-white'
                                        : 'text-white/80 hover:bg-white/10 hover:text-white',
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

function SidebarNav({ menu, currentUrl, unreadTicket, openGroups, onToggleGroup, onNavigate }) {
    return (
        <nav className="flex-1 overflow-y-auto px-3 py-4" aria-label="Menu pengguna">
            {menu.map((section, sectionIndex) => (
                <Fragment key={section.label ?? `guest-${sectionIndex}`}>
                    {section.label && (
                        <p className="mt-4 mb-1 px-3 text-[11px] font-semibold tracking-wider text-white/60 uppercase first:mt-0">
                            {section.label}
                        </p>
                    )}
                    <div className="space-y-1">
                        {section.items.map((item) =>
                            item.children ? (
                                <NavGroup
                                    key={item.label}
                                    group={item}
                                    currentUrl={currentUrl}
                                    unreadTicket={unreadTicket}
                                    openGroups={openGroups}
                                    onToggleGroup={onToggleGroup}
                                    onNavigate={onNavigate}
                                />
                            ) : (
                                <NavItem
                                    key={item.label}
                                    item={item}
                                    currentUrl={currentUrl}
                                    unreadTicket={unreadTicket}
                                    onNavigate={onNavigate}
                                />
                            ),
                        )}
                    </div>
                </Fragment>
            ))}
        </nav>
    );
}

export default function UserLayout({ children, title, websiteConfig: websiteConfigProp, auth: authProp }) {
    const page = usePage();
    const websiteConfig = websiteConfigProp ?? page.props?.websiteConfig ?? {};
    const auth = authProp ?? page.props?.auth ?? {};
    const user = auth?.user ?? null;

    const currentUrl = page.url ?? '';
    const siteTitle = websiteConfig.title || websiteConfig.short_title || 'Flazpedia';
    const brandText = websiteConfig.short_title || websiteConfig.title || 'Flazpedia';
    const brandSubtitle = 'SMM Panel Termurah Indonesia';
    const displayName = user?.full_name || user?.username || 'Pengguna';
    const initial = displayName.charAt(0).toUpperCase();
    const rawBalance = formatRupiah(user?.balance);
    const balanceText = rawBalance === '-' ? 'Rp 0' : rawBalance;
    const year = new Date().getFullYear();

    const logoLarge = resolveBrandImage(websiteConfig.logo);
    const logoSmall = resolveBrandImage(websiteConfig.logo_sm) ?? logoLarge;
    const dashboardHref = user ? '/dashboard' : '/';
    const themeStyle = brandThemeStyle(websiteConfig.landing_color_bg);

    const [sidebarOpen, setSidebarOpen] = useState(false);
    const [desktopSidebarOpen, setDesktopSidebarOpen] = useState(true);
    const [openGroups, setOpenGroups] = useState({});
    const [popupDismissed, setPopupDismissed] = useState(false);
    const [savingPopup, setSavingPopup] = useState(false);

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

    const morePages = Array.isArray(page.props?.more_pages) ? page.props.more_pages : [];
    const menu = useMemo(
        () => buildMenu({ websiteConfig, user, morePages }),
        [websiteConfig, user, morePages],
    );

    const unreadTicketRaw = page.props?.unreadTicketsCount ?? page.props?.unread_ticket;
    const unreadTicket =
        unreadTicketRaw === null || unreadTicketRaw === undefined || Number.isNaN(Number(unreadTicketRaw))
            ? 0
            : Number(unreadTicketRaw);

    // Popup informasi: hanya bila user belum membaca DAN info_popup tersedia
    // sebagai array (paritas layout CI, termasuk saat daftar kosong).
    const infoPopup = page.props?.info_popup ?? page.props?.infoPopup ?? null;
    const isReadPopup = user?.is_read_popup;
    const popupItems = Array.isArray(infoPopup) ? infoPopup : [];
    const showPopup =
        !popupDismissed &&
        Boolean(user) &&
        Array.isArray(infoPopup) &&
        (isReadPopup === 0 || isReadPopup === '0' || isReadPopup === false);

    // Judul halaman: prop `title` (bila halaman mengirimkannya), lalu label
    // menu yang paling spesifik untuk URL aktif, fallback ke judul situs.
    const activeMenuItem = flattenMenu(menu)
        .filter((item) => item.href && isActive(currentUrl, item.href))
        .sort((a, b) => b.href.length - a.href.length)[0];
    const pageTitle = title || activeMenuItem?.label || siteTitle;

    const toggleGroup = (group, open) => {
        setOpenGroups((previous) => ({ ...previous, [group]: open }));
    };

    const closeSidebar = () => setSidebarOpen(false);

    const markPopupRead = () => {
        setSavingPopup(true);

        router.post(
            '/user/read-popup',
            {},
            {
                preserveScroll: true,
                onSuccess: () => setPopupDismissed(true),
                onFinish: () => setSavingPopup(false),
            },
        );
    };

    const sidebarBrand = (
        <Link
            href={dashboardHref}
            onClick={closeSidebar}
            className="flex min-w-0 items-center gap-3 rounded-xl px-2 py-1.5 transition-colors hover:bg-white/10"
            aria-label={siteTitle}
        >
            <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-white/10 p-1.5 ring-1 ring-white/15">
                <LogoImage src={logoSmall} alt={brandText} />
            </span>
            <span className="min-w-0">
                <span className="block truncate text-sm font-semibold">{brandText}</span>
                <span className="block truncate text-[11px] text-white/70">{brandSubtitle}</span>
            </span>
        </Link>
    );

    const sidebarContent = (
        <>
            <div className="flex min-h-16 shrink-0 items-center gap-2 px-3 py-3">
                {sidebarBrand}
                <Button
                    variant="ghost"
                    size="icon"
                    className="ml-auto text-white hover:bg-white/15 hover:text-white md:hidden"
                    aria-label="Tutup menu"
                    onClick={closeSidebar}
                >
                    <X />
                </Button>
            </div>

            <SidebarNav
                menu={menu}
                currentUrl={currentUrl}
                unreadTicket={unreadTicket}
                openGroups={openGroups}
                onToggleGroup={toggleGroup}
                onNavigate={closeSidebar}
            />

            <div className="shrink-0 px-4 py-3">
                <p className="text-xs text-white/70">
                    &copy; {year} {brandText}
                </p>
            </div>
        </>
    );

    const balanceChip = user ? (
        <Link
            href="/deposit/new"
            className="hidden items-center gap-1.5 rounded-xl border bg-muted/40 px-2.5 py-1.5 text-xs font-medium transition-colors hover:bg-accent sm:flex"
            title="Sisa saldo — buka halaman deposit"
        >
            <Wallet className="size-3.5 text-muted-foreground" />
            <span className="text-muted-foreground">Saldo</span>
            <span className="font-semibold">{balanceText}</span>
        </Link>
    ) : null;

    const userMenu = user ? (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="outline" className="h-9 gap-2 rounded-xl px-1.5">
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
                                {user.email || user.username}
                            </span>
                        </div>
                    </div>
                </DropdownMenuLabel>
                <DropdownMenuSeparator />
                <DropdownMenuItem asChild>
                    <Link href="/user/settings" className="flex w-full items-center gap-2">
                        <Settings />
                        Profil
                    </Link>
                </DropdownMenuItem>
                <DropdownMenuItem asChild>
                    <Link href="/dashboard" className="flex w-full items-center gap-2">
                        <LayoutDashboard />
                        Dashboard
                    </Link>
                </DropdownMenuItem>
                <DropdownMenuItem asChild>
                    <Link href="/deposit/new" className="flex w-full items-center gap-2">
                        <Wallet />
                        Sisa Saldo: <span className="font-semibold">{balanceText}</span>
                    </Link>
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                <form method="post" action="/logout">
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
        <div className="flex items-center gap-2">
            <Button asChild variant="ghost" size="sm">
                <Link href="/login">
                    <LogIn />
                    Masuk
                </Link>
            </Button>
            <Button asChild size="sm">
                <Link href="/register">
                    <UserPlus />
                    Register
                </Link>
            </Button>
        </div>
    );

    return (
        <div className="user-sidebar min-h-screen w-full max-w-full bg-fixed" style={themeStyle}>
            <div className="flex min-w-0 w-full max-w-full">
                <aside
                    className={cn(
                        'sticky top-0 hidden h-screen w-64 shrink-0 flex-col text-white md:flex',
                        !desktopSidebarOpen && 'md:hidden',
                    )}
                >
                    {sidebarContent}
                </aside>

                <div
                    className={cn(
                        'flex min-h-screen min-w-0 w-full max-w-full flex-1 flex-col overflow-x-clip bg-muted px-3 pt-3 pb-4 dark:bg-background md:sticky md:top-0 md:h-screen md:overflow-y-auto md:px-4 md:pt-4',
                        desktopSidebarOpen && 'md:rounded-tl-[32px] md:rounded-bl-[32px]',
                    )}
                >
                    <header className="sticky top-3 z-30 flex h-14 min-w-0 max-w-full items-center gap-2 rounded-2xl bg-transparent sm:gap-3 md:top-4">
                        <Button
                            variant="outline"
                            className="h-9 shrink-0 gap-2 rounded-xl px-3 md:hidden"
                            aria-label="Buka menu"
                            aria-expanded={sidebarOpen}
                            onClick={() => setSidebarOpen(true)}
                        >
                            <PanelLeft className="size-4" />
                            <span className="hidden sm:inline">Menu</span>
                        </Button>

                        <Button
                            variant="outline"
                            className="hidden h-9 shrink-0 gap-2 rounded-xl px-3 md:inline-flex"
                            aria-label={desktopSidebarOpen ? 'Sembunyikan menu' : 'Tampilkan menu'}
                            aria-expanded={desktopSidebarOpen}
                            onClick={() => setDesktopSidebarOpen((open) => !open)}
                        >
                            <PanelLeft className="size-4" />
                            <span>Menu</span>
                        </Button>

                        <div className="flex min-w-0 flex-1 items-center gap-1.5 text-sm">
                            <span className="hidden truncate text-muted-foreground sm:inline">{siteTitle}</span>
                            <ChevronRight className="hidden size-3.5 shrink-0 text-muted-foreground sm:block" />
                            <h1 className="min-w-0 truncate text-sm font-semibold">{pageTitle}</h1>
                        </div>

                        <div className="ml-auto flex shrink-0 items-center gap-2">
                            {balanceChip}
                            <ThemeToggle />
                            {userMenu}
                        </div>
                    </header>

                    <main className="min-w-0 max-w-full flex-1 py-4 md:py-6">
                        <div className="min-w-0 w-full max-w-full">{children}</div>
                    </main>
                </div>
            </div>

            {sidebarOpen && (
                <div className="fixed inset-0 z-40 md:hidden">
                    <div className="fixed inset-0 bg-black/50" aria-hidden="true" onClick={closeSidebar} />
                    <div
                        className="user-sidebar fixed inset-y-0 left-0 flex w-64 max-w-[80vw] flex-col text-white shadow-2xl"
                        role="dialog"
                        aria-modal="true"
                        aria-label="Menu pengguna"
                    >
                        {sidebarContent}
                    </div>
                </div>
            )}

            <Dialog
                open={showPopup}
                onOpenChange={(open) => {
                    if (!open) {
                        setPopupDismissed(true);
                    }
                }}
            >
                <DialogContent className="sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <Megaphone className="size-4" />
                            Informasi
                        </DialogTitle>
                        <DialogDescription>Informasi terbaru dari {siteTitle}.</DialogDescription>
                    </DialogHeader>

                    <div className="max-h-[50vh] space-y-3 overflow-y-auto pr-1">
                        {popupItems.map((item, index) => {
                            const createdAt = item?.created_at ?? item?.createdAt;
                            const content = item?.content ?? item?.text ?? item?.title ?? '';
                            const category = typeof item?.category === 'string' ? item.category : null;

                            return (
                                <div key={item?.id ?? index} className="rounded-lg border bg-muted/30 p-3 text-sm">
                                    <div className="mb-1 flex flex-wrap items-center gap-2">
                                        {category && <Badge variant={popupCategoryVariant(category)}>{category}</Badge>}
                                        {createdAt && (
                                            <span className="text-xs text-muted-foreground">{displayDateTime(createdAt)}</span>
                                        )}
                                    </div>
                                    <div
                                        className="prose prose-sm max-w-none text-sm break-words [&_a]:text-primary [&_a]:underline [&_p]:my-1 [&_p:first-child]:mt-0 [&_p:last-child]:mb-0"
                                        dangerouslySetInnerHTML={{ __html: sanitizePopupHtml(content) }}
                                    />
                                </div>
                            );
                        })}

                        {popupItems.length === 0 && (
                            <p className="py-6 text-center text-sm text-muted-foreground">Belum ada informasi</p>
                        )}
                    </div>

                    <DialogFooter>
                        <Button variant="outline" onClick={() => setPopupDismissed(true)}>
                            Tutup
                        </Button>
                        <Button onClick={markPopupRead} disabled={savingPopup}>
                            <Check />
                            {savingPopup ? 'Menyimpan...' : 'Saya Sudah Membaca'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
