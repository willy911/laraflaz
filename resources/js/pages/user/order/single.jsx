import { Head, Link, useForm, usePage } from '@inertiajs/react';
import {
    AtSign,
    BadgeCheck,
    Boxes,
    Camera,
    Check,
    CircleCheck,
    CircleX,
    Clock,
    Gamepad2,
    Image as ImageIcon,
    Info,
    ListOrdered,
    Loader2,
    Music2,
    Play,
    RotateCcw,
    ShoppingBag,
    ShoppingCart,
    Users,
    Wallet,
} from 'lucide-react';
import { useState } from 'react';
import Combobox from '../../../components/order/combobox.jsx';
import { Alert, AlertDescription, AlertTitle } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '../../../components/ui/dialog.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '../../../components/ui/tabs.jsx';
import { Textarea } from '../../../components/ui/textarea.jsx';
import { cn } from '../../../lib/utils.js';
import UserLayout from '../../../Layouts/UserLayout.jsx';
import { formatDurationRecent } from '../../guest/_shared.js';

function formatRupiah(value) {
    const amount = Number(value);

    if (Number.isNaN(amount)) {
        return 'Rp 0';
    }

    return `Rp ${new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(amount)}`;
}

function serviceOptionLabel(service) {
    return `#${service.id} - ${service.name} - ${formatRupiah(service.price)}`;
}

function servicePriceValue(service) {
    const raw = service?.price;

    if (raw === null || raw === undefined || (typeof raw === 'string' && raw.trim() === '')) {
        return Number.POSITIVE_INFINITY;
    }

    const price = Number(raw);

    return Number.isFinite(price) ? price : Number.POSITIVE_INFINITY;
}

function sortServicesByPrice(services) {
    return [...services].sort((a, b) => {
        const priceA = servicePriceValue(a);
        const priceB = servicePriceValue(b);

        if (priceA !== priceB) {
            return priceA < priceB ? -1 : 1;
        }

        const nameDiff = String(a?.name ?? '').localeCompare(String(b?.name ?? ''));

        if (nameDiff !== 0) {
            return nameDiff;
        }

        return String(a?.id ?? '').localeCompare(String(b?.id ?? ''), undefined, { numeric: true });
    });
}

function formatNumber(value) {
    const amount = Number(value);

    if (Number.isNaN(amount)) {
        return '0';
    }

    return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(amount);
}

function countNonEmptyLines(value) {
    if (!value) {
        return 0;
    }

    return value.split(/\r\n|\r|\n/).filter((line) => line.trim() !== '').length;
}

function orderLines(value) {
    if (!value) {
        return [];
    }

    return value
        .split(/\r\n|\r|\n/)
        .map((line) => line.trim())
        .filter((line) => line !== '');
}

function parseOrderRow(line) {
    const parts = line.split('|');

    if (parts.length !== 2) {
        return null;
    }

    const target = parts[0].trim();
    const quantityText = parts[1].trim();
    const quantity = Number(quantityText);

    if (target === '' || quantityText === '' || !Number.isFinite(quantity) || quantity <= 0) {
        return null;
    }

    return { target, quantity };
}

function estimatedMassalTotal(service, totalQuantity) {
    if (!service || !totalQuantity) {
        return 0;
    }

    const price = Number(service.price);

    if (Number.isNaN(price)) {
        return 0;
    }

    const perUnit =
        Number(service.max) === 1 || service.type === 'Package' || service.type === 'Custom Comments Package'
            ? price
            : price / 1000;

    return totalQuantity * perUnit;
}

function estimatedPrice(service, data) {
    if (!service) {
        return 0;
    }

    const type = service.type;
    let quantity = Number(data.quantity);

    if (type === 'Custom Comments') {
        quantity = countNonEmptyLines(data.comments || data.custom_comments);
    } else if (type === 'Comment Replies') {
        quantity = countNonEmptyLines(data.comment_replies);
    } else if (type === 'Mentions Custom List') {
        quantity = countNonEmptyLines(data.mentions_custom_list || data.usernames);
    } else if (type === 'Package') {
        quantity = Number(service.max) || 1;
    } else if (type === 'Custom Comments Package') {
        quantity = 1;
    }

    if (Number.isNaN(quantity) || quantity <= 0) {
        return 0;
    }

    if (Number(service.max) === 1 || type === 'Package' || type === 'Custom Comments Package') {
        return quantity * Number(service.price);
    }

    return quantity * (Number(service.price) / 1000);
}

function initialQuantityFor(service) {
    if (service?.type === 'Package') {
        return String(service.max || 1);
    }

    if (service?.type === 'Custom Comments Package') {
        return '1';
    }

    if (Number(service?.max) === 1) {
        return '1';
    }

    return '';
}

function refillBadge(service) {
    if (!service || service.is_refill === undefined || service.is_refill === null || service.is_refill === '') {
        return (
            <span className="inline-flex items-center gap-1 text-xs text-muted-foreground">
                <Info className="size-3.5" /> Refill Button
            </span>
        );
    }

    if (String(service.is_refill) === '1') {
        return (
            <Badge variant="green" className="gap-1 font-medium">
                <BadgeCheck /> Refill
            </Badge>
        );
    }

    return (
        <Badge variant="red" className="gap-1 font-medium">
            <CircleX /> Refill
        </Badge>
    );
}

function cancelBadge(service) {
    if (!service || service.is_cancel === undefined || service.is_cancel === null || service.is_cancel === '') {
        return (
            <span className="inline-flex items-center gap-1 text-xs text-muted-foreground">
                <Info className="size-3.5" /> Cancel Button
            </span>
        );
    }

    if (String(service.is_cancel) === '1') {
        return (
            <Badge variant="green" className="gap-1 font-medium">
                <BadgeCheck /> Cancel
            </Badge>
        );
    }

    return (
        <Badge variant="red" className="gap-1 font-medium">
            <CircleX /> Cancel
        </Badge>
    );
}

const INFO_CONTENT_CLASS =
    'text-sm leading-relaxed text-muted-foreground [&_p]:mb-2 [&_ul]:mb-2 [&_ul]:list-disc [&_ul]:pl-5 [&_ol]:mb-2 [&_ol]:list-decimal [&_ol]:pl-5 [&_li]:mb-1 [&_strong]:font-semibold [&_b]:font-semibold [&_a]:text-primary [&_a]:underline [&_h1]:mb-2 [&_h1]:text-base [&_h1]:font-semibold [&_h1]:text-foreground [&_h2]:mb-2 [&_h2]:text-base [&_h2]:font-semibold [&_h2]:text-foreground [&_h3]:mb-1.5 [&_h3]:text-sm [&_h3]:font-semibold [&_h3]:text-foreground [&_h4]:mb-1 [&_h4]:text-sm [&_h4]:font-semibold [&_h4]:text-foreground [&_img]:my-2 [&_img]:h-auto [&_img]:max-w-full [&_table]:my-2 [&_table]:w-full [&_td]:border [&_td]:p-1.5 [&_th]:border [&_th]:p-1.5';

const PLATFORM_FILTERS = [
    { keyword: 'instagram', label: 'Instagram', icon: Camera },
    { keyword: 'tiktok', label: 'Tiktok', icon: Music2 },
    { keyword: 'facebook', label: 'Facebook', icon: Users },
    { keyword: 'youtube', label: 'Youtube', icon: Play },
    { keyword: 'shopee', label: 'Shopee', icon: ShoppingCart },
    { keyword: 'twitter', label: 'Twitter', icon: AtSign },
    { keyword: 'twitch', label: 'Twitch', icon: Gamepad2 },
    { keyword: 'pinterest', label: 'Pinterest', icon: ImageIcon },
    { keyword: 'spotify', label: 'Spotify', icon: Music2 },
    { keyword: 'telegram', label: 'Telegram', icon: AtSign },
    { keyword: '', label: 'Semua', icon: ListOrdered },
];

function ErrorText({ children }) {
    if (!children) {
        return null;
    }

    return <p className="text-sm text-destructive">{children}</p>;
}

function ServiceInfoTab({ service, isFixedUnitPrice }) {
    const timeText = service.average_time || service.time || '';
    const avgQty = Number(service.avg_quantity) || 0;
    const hasRefill = String(service.is_refill) === '1';
    const hasCancel = String(service.is_cancel) === '1';
    const recentSuccess = Array.isArray(service.recent_success) ? service.recent_success.slice(0, 3) : [];

    return (
        <div className="space-y-3 rounded-xl border p-4">
            <div className="grid grid-cols-2 gap-4 border-b pb-3">
                <div className="min-w-0">
                    <p className="text-sm text-muted-foreground">Harga</p>
                    <p className="text-primary text-base font-semibold break-words">
                        Rp{' '}
                        <span id="price">
                            {formatNumber(service.price)}
                            {isFixedUnitPrice ? '' : ' / 1K'}
                        </span>
                    </p>
                </div>
                <div className="grid items-center gap-0.5 text-sm">
                    <div className="grid grid-cols-[52px_1fr] items-center gap-0.5">
                        <span className="text-muted-foreground">Refill</span>
                        <span className="flex items-center gap-1">
                            <span className="text-muted-foreground">:</span>
                            <span
                                className={cn(
                                    'text-[13px] font-medium',
                                    hasRefill ? 'text-green-600' : 'text-rose-500',
                                )}
                            >
                                {hasRefill ? 'Ya' : 'Tidak'}
                            </span>
                        </span>
                    </div>
                    <div className="grid grid-cols-[52px_1fr] items-center gap-0.5">
                        <span className="text-muted-foreground">Cancel</span>
                        <span className="flex items-center gap-1">
                            <span className="text-muted-foreground">:</span>
                            <span
                                className={cn(
                                    'text-[13px] font-medium',
                                    hasCancel ? 'text-green-600' : 'text-rose-500',
                                )}
                            >
                                {hasCancel ? 'Ya' : 'Tidak'}
                            </span>
                        </span>
                    </div>
                </div>
            </div>

            <div className="border-b pb-3">
                <p className="text-sm text-muted-foreground">Waktu Rata-Rata</p>
                {!timeText && avgQty <= 0 ? (
                    <span className="text-sm text-destructive">Belum ada data.</span>
                ) : (
                    <p className="text-sm break-words">
                        <span id="time" className="font-semibold text-emerald-600">
                            {timeText}
                        </span>
                        {avgQty > 0 ? (
                            <>
                                {' '}
                                dengan jumlah rata-rata pesanan{' '}
                                <span className="font-semibold text-emerald-600">{formatNumber(avgQty)}</span>
                            </>
                        ) : (
                            ''
                        )}
                    </p>
                )}
                {recentSuccess.length > 0 && (
                    <div className="mt-3 space-y-1">
                        <p className="text-xs font-semibold text-muted-foreground">Pesanan Terakhir</p>
                        <ul className="list-disc space-y-1 pl-5 text-sm text-muted-foreground marker:text-primary/60">
                            {recentSuccess.map((row, index) => (
                                <li key={`${row.updated_at ?? index}-${index}`} className="break-words">
                                    Selesai dalam waktu {formatDurationRecent(row.duration_seconds)}, {row.ago} (Jumlah
                                    Pesanan: {formatNumber(row.quantity)})
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </div>

            <div>
                <p className="text-sm text-muted-foreground">Deskripsi</p>
                <p id="description" className="text-primary text-sm font-medium break-words whitespace-pre-line">
                    {service.description || '-'}
                </p>
            </div>
        </div>
    );
}

function OrderSummaryTab({ service }) {
    const stats = service?.stats ?? {};
    const total = Math.max(0, Number(stats.total_orders ?? 0));

    const cards = [
        {
            label: 'Total',
            count: total,
            showPercent: false,
            icon: ShoppingBag,
            iconClass: 'text-primary',
            labelClass: 'text-primary',
            gradientClass: 'from-primary/10 to-transparent sm:col-span-2',
        },
        {
            label: 'Menunggu',
            count: Number(stats.pending ?? 0),
            showPercent: true,
            icon: Clock,
            iconClass: 'text-yellow-500',
            labelClass: 'text-yellow-600',
            gradientClass: 'from-yellow-100/70 to-transparent dark:from-yellow-500/10',
        },
        {
            label: 'Sedang Diproses',
            count: Number(stats.processing ?? 0) + Number(stats.in_progress ?? 0),
            showPercent: true,
            icon: Loader2,
            iconClass: 'text-blue-600',
            labelClass: 'text-blue-600',
            gradientClass: 'from-blue-100/70 to-transparent dark:from-blue-500/10',
        },
        {
            label: 'Berhasil',
            count: Number(stats.success ?? 0),
            showPercent: true,
            icon: CircleCheck,
            iconClass: 'text-green-600',
            labelClass: 'text-green-600',
            gradientClass: 'from-green-100/70 to-transparent dark:from-green-500/10',
        },
        {
            label: 'Gagal',
            count: Number(stats.partial ?? 0) + Number(stats.error ?? 0),
            showPercent: true,
            icon: CircleX,
            iconClass: 'text-red-600',
            labelClass: 'text-red-600',
            gradientClass: 'from-red-100/70 to-transparent dark:from-red-500/10',
        },
    ];

    return (
        <div className="rounded-xl border p-4">
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                {cards.map((card) => {
                    const Icon = card.icon;
                    const pct = total > 0 ? Math.round((card.count / total) * 100) : 0;

                    return (
                        <div
                            key={card.label}
                            className={cn(
                                'flex items-center justify-between rounded-xl border bg-gradient-to-b p-4 shadow-sm',
                                card.gradientClass,
                            )}
                        >
                            <div className="flex min-w-0 items-center gap-3">
                                <div className="rounded-lg border bg-background/70 p-2 shadow-inner">
                                    <Icon className={cn('size-6', card.iconClass)} />
                                </div>
                                <div className="min-w-0">
                                    <div className={cn('text-sm font-semibold', card.labelClass)}>{card.label}</div>
                                    <div className={cn('text-xs', card.labelClass)}>
                                        {card.showPercent ? `${pct}%` : ''} ({formatNumber(card.count)} Pesanan)
                                    </div>
                                </div>
                            </div>
                        </div>
                    );
                })}
            </div>
        </div>
    );
}

export default function OrderSingle({ services = [], initialServiceId = null }) {
    const { auth, websiteConfig } = usePage().props;

    const orderInfoRaw = websiteConfig?.order_info;
    const orderInfo = typeof orderInfoRaw === 'string' ? orderInfoRaw : '';
    const hasOrderInfo = orderInfo.trim() !== '';
    const orderInfoType = websiteConfig?.order_info_type ?? '';
    const showOrderInfoInline = hasOrderInfo && orderInfoType !== 'modal';
    const showOrderInfoModal = hasOrderInfo && orderInfoType === 'modal';

    // Preselect dari controller (?id=... di /order). Controller sudah
    // memvalidasi terhadap layanan aktif; cek ulang terhadap services di
    // sini hanya agar nilai combobox selalu cocok dengan salah satu opsi.
    // Menginisialisasi service_id dari prop menjalankan jalur yang sama
    // dengan pilihan manual: selectedService/estimasi terisi dari data.
    const preselectedServiceId =
        initialServiceId != null &&
        services.some((service) => String(service.id) === String(initialServiceId))
            ? String(initialServiceId)
            : '';

    const preselectedService = preselectedServiceId
        ? services.find((service) => String(service.id) === preselectedServiceId)
        : null;

    const { data, setData, post, processing, errors } = useForm({
        service_id: preselectedServiceId,
        target: '',
        quantity: initialQuantityFor(preselectedService),
        comments: '',
        custom_comments: '',
        custom_link: '',
        usernames: '',
        hashtags: '',
        hastag: '',
        poll: '',
        username: '',
        mentions_custom_list: '',
        comment_replies: '',
        data_order: '',
        order_mode: 'single',
    });

    const [categoryName, setCategoryName] = useState(preselectedService?.category_name ?? '');
    const [platformKeyword, setPlatformKeyword] = useState('');
    const [showTargetModal, setShowTargetModal] = useState(false);
    const [orderMode, setOrderMode] = useState('single');
    const [favoritesOnly, setFavoritesOnly] = useState(false);

    const favoriteServices = services.filter((service) => Boolean(service.is_favorite));
    const hasNoFavorites = favoriteServices.length === 0;
    const baseServices = favoritesOnly ? favoriteServices : services;
    const sortedServices = sortServicesByPrice(baseServices);

    const categories = [...new Set(baseServices.map((service) => service.category_name).filter(Boolean))];

    // Platform yang aktif menyaring daftar kategori (bukan hanya daftar
    // layanan), meniru tombol group platform di wuzzuser.
    const platformCategories = platformKeyword
        ? [
              ...new Set(
                  baseServices
                      .filter((service) =>
                          String(service.category_name ?? '')
                              .toLowerCase()
                              .includes(platformKeyword),
                      )
                      .map((service) => service.category_name)
                      .filter(Boolean),
              ),
          ]
        : categories;

    const visibleServices = sortedServices.filter((service) => {
        const matchCategory = !categoryName || service.category_name === categoryName;
        const matchPlatform =
            !platformKeyword || String(service.category_name ?? '').toLowerCase().includes(platformKeyword);

        return matchCategory && matchPlatform;
    });

    const categoryOptions = platformCategories.map((category) => ({ value: category, label: category }));

    const searchServiceOptions = sortedServices.map((service) => ({
        value: String(service.id),
        label: serviceOptionLabel(service),
    }));

    const serviceOptions = visibleServices.map((service) => ({
        value: String(service.id),
        label: serviceOptionLabel(service),
    }));

    const selectedService = services.find((service) => String(service.id) === String(data.service_id));
    const estimate = estimatedPrice(selectedService, data);

    const massLines = orderLines(data.data_order);
    const massValidRows = massLines.map((line) => parseOrderRow(line)).filter(Boolean);
    const massInvalidLineCount = massLines.length - massValidRows.length;
    const massTotalQuantity = massValidRows.reduce((sum, row) => sum + row.quantity, 0);
    const massEstimate = estimatedMassalTotal(selectedService, massTotalQuantity);
    const displayedEstimate = orderMode === 'mass' ? massEstimate : estimate;

    // Payload key field tambahan harus tetap ada walau disembunyikan, jadi
    // reset meniru reset() CI: kosongkan semua nilai layanan sebelumnya.
    const emptyServiceFields = (serviceId, quantity) => ({
        service_id: serviceId,
        quantity,
        comments: '',
        custom_comments: '',
        custom_link: '',
        usernames: '',
        hashtags: '',
        hastag: '',
        poll: '',
        username: '',
        mentions_custom_list: '',
        comment_replies: '',
    });

    const applyService = (service) => {
        setCategoryName(service?.category_name ?? '');
        setData((current) => ({
            ...current,
            ...emptyServiceFields(service ? String(service.id) : '', initialQuantityFor(service)),
        }));
    };

    const pickServiceById = (value) => {
        const found = baseServices.find((service) => String(service.id) === String(value));

        if (!found) {
            return;
        }

        setPlatformKeyword('');
        applyService(found);
    };

    const pickService = (value) => {
        const found = baseServices.find((service) => String(service.id) === String(value));

        applyService(found ?? null);
    };

    const pickCategory = (value) => {
        setCategoryName(value);
        setData((current) => ({ ...current, ...emptyServiceFields('', '') }));
    };

    const pickPlatform = (keyword) => {
        setPlatformKeyword(keyword);
        setCategoryName('');
        setData((current) => ({ ...current, ...emptyServiceFields('', '') }));
    };

    const resetForm = () => {
        setData({
            service_id: '',
            target: '',
            quantity: '',
            comments: '',
            custom_comments: '',
            custom_link: '',
            usernames: '',
            hashtags: '',
            hastag: '',
            poll: '',
            username: '',
            mentions_custom_list: '',
            comment_replies: '',
            data_order: '',
            order_mode: orderMode,
        });
    };

    const changeOrderMode = (mode) => {
        if (mode === orderMode) {
            return;
        }

        setOrderMode(mode);
        setCategoryName('');
        setPlatformKeyword('');
        setData((current) => ({
            ...current,
            ...emptyServiceFields('', ''),
            data_order: '',
            order_mode: mode,
        }));
    };

    const toggleFavoritesOnly = () => {
        setFavoritesOnly((favorite) => !favorite);
        setCategoryName('');
        setPlatformKeyword('');
        setData((current) => ({
            ...current,
            ...emptyServiceFields('', ''),
        }));
    };

    const submit = (event) => {
        event.preventDefault();

        if (orderMode === 'mass') {
            post('/order', { preserveScroll: true, preserveState: true });

            return;
        }

        post('/order');
    };

    const authBalance = auth?.user?.balance;
    const serviceType = selectedService?.type || '';
    const isFixedUnitPrice =
        Number(selectedService?.max) === 1 ||
        serviceType === 'Package' ||
        serviceType === 'Custom Comments Package';
    const isCustomComments = serviceType === 'Custom Comments';
    const isCustomCommentsPackage = serviceType === 'Custom Comments Package';
    const isCommentReplies = serviceType === 'Comment Replies';
    const isMentionsCustomList = serviceType === 'Mentions Custom List';
    const showCustomComments = isCustomComments || isCustomCommentsPackage;
    const showCustomLink = serviceType === 'Custom Link';
    // Quantity dikunci untuk tipe yang jumlahnya diturunkan dari isi field
    // (atau harga per unit), tetap readOnly agar nilainya ikut terkirim.
    const quantityLocked =
        isCustomComments || isCommentReplies || isMentionsCustomList || isFixedUnitPrice;

    return (
        <UserLayout>
            <Head title="Pemesanan Baru" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-semibold tracking-tight">Buat Pesanan</h1>
                    <p className="text-sm text-muted-foreground">
                        Pilih kategori dan layanan, lalu isi target pesanan Anda. Saldo terpotong otomatis setelah
                        pesanan dibuat.
                    </p>
                </div>

                <Alert className="border-amber-500/40 bg-amber-50 text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">
                    <Info />
                    <AlertTitle className="font-semibold uppercase">Penting!</AlertTitle>
                    <AlertDescription className="text-amber-800 dark:text-amber-200/90">
                        Halo, sebelum membuat pesanan disarankan untuk membaca <b>Informasi</b> terlebih dahulu,{' '}
                        {showOrderInfoModal ? (
                            <>
                                <b>Informasi</b> terletak disebelah kanan form. Klik tombol{' '}
                                <b>Cara Pemesanan</b>
                            </>
                        ) : showOrderInfoInline ? (
                            <>
                                <b>Informasi</b> terletak disebelah kanan form pesanan, atau dibagian bawah form
                                apabila Anda membuka halaman ini melalui smartphone.
                            </>
                        ) : (
                            <>
                                <b>Informasi</b> terletak disebelah kanan form pesanan.
                            </>
                        )}
                    </AlertDescription>
                </Alert>

                <div className="grid gap-6 lg:grid-cols-3">
                    <div className="min-w-0 space-y-6 lg:col-span-2">
                        <Card>
                            <CardHeader>
                                <CardTitle className="flex items-center gap-2 text-base">
                                    <ShoppingCart className="size-4" /> Buat Pesanan
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-4">
                                <form method="post" id="main-form" onSubmit={submit} className="grid min-w-0 grid-cols-1 gap-4">
                                    <div
                                        className="-mx-4 flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-b border-dashed pb-3 sm:flex-nowrap"
                                        role="group"
                                        aria-label="Mode pemesanan"
                                    >
                                        <div className="flex items-center gap-2 pl-4">
                                            <button
                                                type="button"
                                                role="checkbox"
                                                aria-checked={orderMode === 'single'}
                                                onClick={() => changeOrderMode('single')}
                                                className="group flex cursor-pointer select-none items-center gap-2"
                                            >
                                                <span
                                                    className={cn(
                                                        'flex size-4 shrink-0 items-center justify-center rounded-full border transition-colors',
                                                        orderMode === 'single'
                                                            ? 'border-primary bg-primary text-primary-foreground'
                                                            : 'border-input bg-background group-hover:border-primary/60',
                                                    )}
                                                >
                                                    {orderMode === 'single' && (
                                                        <Check className="size-3" strokeWidth={3} aria-hidden="true" />
                                                    )}
                                                </span>
                                                <span className="text-sm font-medium">Pesanan Tunggal</span>
                                            </button>
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <button
                                                type="button"
                                                role="checkbox"
                                                aria-checked={orderMode === 'mass'}
                                                onClick={() => changeOrderMode('mass')}
                                                className="group flex cursor-pointer select-none items-center gap-2"
                                            >
                                                <span
                                                    className={cn(
                                                        'flex size-4 shrink-0 items-center justify-center rounded-full border transition-colors',
                                                        orderMode === 'mass'
                                                            ? 'border-primary bg-primary text-primary-foreground'
                                                            : 'border-input bg-background group-hover:border-primary/60',
                                                    )}
                                                >
                                                    {orderMode === 'mass' && (
                                                        <Check className="size-3" strokeWidth={3} aria-hidden="true" />
                                                    )}
                                                </span>
                                                <span className="text-sm font-medium">Pesanan Massal</span>
                                            </button>
                                        </div>
                                        <div className="flex items-center gap-2 pr-4">
                                            <button
                                                type="button"
                                                role="checkbox"
                                                aria-checked={favoritesOnly}
                                                onClick={toggleFavoritesOnly}
                                                className="group flex cursor-pointer select-none items-center gap-2"
                                            >
                                                <span
                                                    className={cn(
                                                        'flex size-4 shrink-0 items-center justify-center rounded-full border transition-colors',
                                                        favoritesOnly
                                                            ? 'border-primary bg-primary text-primary-foreground'
                                                            : 'border-input bg-background group-hover:border-primary/60',
                                                    )}
                                                >
                                                    {favoritesOnly && (
                                                        <Check className="size-3" strokeWidth={3} aria-hidden="true" />
                                                    )}
                                                </span>
                                                <span className="text-sm font-medium">Layanan Favorit</span>
                                            </button>
                                        </div>
                                    </div>

                                    <div className="space-y-2">
                                        <div className="grid grid-cols-2 gap-2 md:grid-cols-3">
                                            {PLATFORM_FILTERS.map((platform) => {
                                                const Icon = platform.icon;
                                                const active = platformKeyword === platform.keyword;

                                                return (
                                                    <Button
                                                        key={platform.label}
                                                        type="button"
                                                        size="sm"
                                                        variant={active ? 'default' : 'outline'}
                                                        className="w-full justify-start"
                                                        onClick={() => pickPlatform(platform.keyword)}
                                                    >
                                                        <Icon />
                                                        {platform.label}
                                                    </Button>
                                                );
                                            })}
                                        </div>
                                    </div>

                                    <div className="space-y-2">
                                        <Label htmlFor="service-search">Cari ID / Layanan</Label>
                                        <Combobox
                                            id="service-search"
                                            options={searchServiceOptions}
                                            value=""
                                            onChange={pickServiceById}
                                            placeholder="Cari ID / Layanan..."
                                            searchPlaceholder="Ketik ID atau nama layanan..."
                                            emptyText="Layanan tidak ditemukan."
                                            queryHint="Ketik ID atau nama layanan untuk mulai mencari."
                                            requireQuery
                                            strictFilter
                                        />
                                    </div>

                                    <div className="space-y-2">
                                        <Label htmlFor="category">
                                            Kategori <span className="text-destructive">*</span>
                                        </Label>
                                        <Combobox
                                            id="category"
                                            options={categoryOptions}
                                            value={categoryName}
                                            onChange={pickCategory}
                                            placeholder={
                                                favoritesOnly && hasNoFavorites
                                                    ? 'Belum ada kategori favorit.'
                                                    : 'Pilih kategori'
                                            }
                                            searchPlaceholder="Cari kategori..."
                                            emptyText="Tidak ada data ditemukan."
                                        />
                                        {favoritesOnly && hasNoFavorites && (
                                            <p className="text-xs text-muted-foreground">
                                                Belum ada layanan favorit. Tandai layanan dengan ikon bintang di
                                                halaman{' '}
                                                <Link href="/price-list" className="text-primary underline">
                                                    Harga
                                                </Link>
                                                .
                                            </p>
                                        )}
                                    </div>

                                    <div className="space-y-2">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <Label htmlFor="service">
                                                Layanan <span className="text-destructive">*</span>
                                            </Label>
                                            <span className="flex flex-wrap items-center gap-2">
                                                <span id="refill">{refillBadge(selectedService)}</span>
                                                <span id="cancel">{cancelBadge(selectedService)}</span>
                                            </span>
                                        </div>
                                        <Combobox
                                            id="service"
                                            options={serviceOptions}
                                            value={String(data.service_id || '')}
                                            onChange={pickService}
                                            placeholder={
                                                favoritesOnly && hasNoFavorites
                                                    ? 'Belum ada layanan favorit.'
                                                    : categoryName || platformKeyword
                                                      ? 'Pilih layanan...'
                                                      : 'Pilih kategori dahulu...'
                                            }
                                            searchPlaceholder="Cari layanan..."
                                            emptyText={
                                                favoritesOnly && hasNoFavorites
                                                    ? 'Belum ada layanan favorit.'
                                                    : 'Tidak ada data ditemukan.'
                                            }
                                        />
                                        <ErrorText>{errors.service_id}</ErrorText>
                                    </div>

                                    {selectedService && (
                                        <Tabs defaultValue="details" className="min-w-0 gap-3">
                                            <TabsList className="grid h-10 w-full grid-cols-2 rounded-xl bg-muted p-1">
                                                <TabsTrigger value="details" className="rounded-lg">
                                                    Informasi Layanan
                                                </TabsTrigger>
                                                <TabsTrigger value="summary" className="rounded-lg">
                                                    Ringkasan Pesanan
                                                </TabsTrigger>
                                            </TabsList>
                                            <TabsContent value="details" className="min-w-0">
                                                <ServiceInfoTab
                                                    service={selectedService}
                                                    isFixedUnitPrice={isFixedUnitPrice}
                                                />
                                            </TabsContent>
                                            <TabsContent value="summary" className="min-w-0">
                                                <OrderSummaryTab service={selectedService} />
                                            </TabsContent>
                                        </Tabs>
                                    )}

                                    {orderMode === 'mass' && (
                                        <div className="space-y-2">
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <Label htmlFor="data_order">
                                                    Target|Jumlah Pesan <span className="text-destructive">*</span>
                                                </Label>
                                                <Badge variant="secondary">{massLines.length} baris</Badge>
                                            </div>
                                            <Textarea
                                                name="data_order"
                                                id="data_order"
                                                rows="10"
                                                placeholder={'contoh:\ntarget1|1000\ntarget2|500'}
                                                value={data.data_order}
                                                onChange={(event) => setData('data_order', event.target.value)}
                                                aria-invalid={Boolean(errors.data_order || errors.targets)}
                                            />
                                            <p className="text-xs text-muted-foreground">
                                                Format tiap baris <code>Target|Jumlah Pesan</code>, maksimal 50 baris.
                                            </p>
                                            {massLines.length > 50 && (
                                                <p className="text-xs text-amber-600 dark:text-amber-400">
                                                    Maksimal 50 baris per pesanan massal.
                                                </p>
                                            )}
                                            {massInvalidLineCount > 0 && (
                                                <p className="text-xs text-amber-600 dark:text-amber-400">
                                                    {massInvalidLineCount} baris tidak valid — pastikan formatnya
                                                    Target|Jumlah Pesan dengan jumlah berupa angka lebih dari 0.
                                                </p>
                                            )}
                                            <ErrorText>{errors.data_order}</ErrorText>
                                            <ErrorText>{errors.targets}</ErrorText>
                                        </div>
                                    )}

                                    {orderMode === 'single' && (
                                        <>
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <div className="space-y-2">
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <Label htmlFor="target">
                                                    Target <span className="text-destructive">*</span>
                                                </Label>
                                                <button
                                                    type="button"
                                                    className="inline-flex cursor-pointer items-center gap-1 text-xs font-medium text-primary hover:underline"
                                                    onClick={() => setShowTargetModal(true)}
                                                >
                                                    <Info className="size-3.5" /> Contoh Target Pesanan
                                                </button>
                                            </div>
                                            <Input
                                                type="text"
                                                name="target"
                                                id="target"
                                                value={data.target}
                                                onChange={(event) => setData('target', event.target.value)}
                                                aria-invalid={Boolean(errors.target)}
                                            />
                                            <p className="hidden text-xs text-destructive" id="note_custom_link">
                                                Masukkan link foto atau postingan, contoh:
                                                https://www.instagram.com/p/CNfS_EUF40A/
                                            </p>
                                            <ErrorText>{errors.target}</ErrorText>
                                        </div>
                                        <div className="space-y-2">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <Label htmlFor="quantity">
                                                    Jumlah Pesanan <span className="text-destructive">*</span>
                                                </Label>
                                                <Badge variant="secondary" id="min">
                                                    Min: {selectedService ? selectedService.min : 0}
                                                </Badge>
                                                <Badge variant="secondary" id="max">
                                                    Max: {selectedService ? selectedService.max : 0}
                                                </Badge>
                                            </div>
                                            <Input
                                                type="number"
                                                name="quantity"
                                                id="quantity"
                                                min="0"
                                                value={data.quantity}
                                                readOnly={quantityLocked}
                                                className={quantityLocked ? 'bg-muted' : undefined}
                                                onChange={(event) => setData('quantity', event.target.value)}
                                                aria-invalid={Boolean(errors.quantity)}
                                            />
                                            <ErrorText>{errors.quantity}</ErrorText>
                                        </div>
                                    </div>

                                    {showCustomComments && (
                                        <div className="space-y-2" id="input_custom_comments">
                                            <Label htmlFor="custom_comments">
                                                Komentar <span className="text-destructive">*</span>
                                            </Label>
                                            <Textarea
                                                name="custom_comments"
                                                rows="5"
                                                id="custom_comments"
                                                value={data.custom_comments}
                                                onChange={(event) => {
                                                    const value = event.target.value;
                                                    const lineCount = countNonEmptyLines(value);

                                                    setData((current) => ({
                                                        ...current,
                                                        comments: value,
                                                        custom_comments: value,
                                                        ...(isCustomComments
                                                            ? { quantity: lineCount > 0 ? String(lineCount) : '' }
                                                            : {}),
                                                    }));
                                                }}
                                                aria-invalid={Boolean(errors.comments || errors.custom_comments)}
                                            />
                                            <ErrorText>{errors.comments}</ErrorText>
                                            <ErrorText>{errors.custom_comments}</ErrorText>
                                        </div>
                                    )}

                                    {serviceType === 'Mentions' && (
                                        <div className="space-y-2">
                                            <Label htmlFor="usernames">
                                                Usernames <span className="text-destructive">*</span>
                                            </Label>
                                            <Textarea
                                                name="usernames"
                                                id="usernames"
                                                rows="4"
                                                placeholder="*Usernames list separated by Enter."
                                                value={data.usernames}
                                                onChange={(event) => setData('usernames', event.target.value)}
                                            />
                                            <ErrorText>{errors.usernames}</ErrorText>
                                        </div>
                                    )}

                                    {serviceType === 'Mentions with Hashtags' && (
                                        <>
                                            <div className="space-y-2">
                                                <Label htmlFor="usernames_hashtags">
                                                    Usernames <span className="text-destructive">*</span>
                                                </Label>
                                                <Textarea
                                                    name="usernames"
                                                    id="usernames_hashtags"
                                                    rows="4"
                                                    placeholder="*Usernames list separated by Enter."
                                                    value={data.usernames}
                                                    onChange={(event) => setData('usernames', event.target.value)}
                                                />
                                                <ErrorText>{errors.usernames}</ErrorText>
                                            </div>
                                            <div className="space-y-2">
                                                <Label htmlFor="hashtags">
                                                    Hashtags <span className="text-destructive">*</span>
                                                </Label>
                                                <Textarea
                                                    name="hashtags"
                                                    id="hashtags"
                                                    rows="4"
                                                    placeholder="*Hashtags list separated by Enter."
                                                    value={data.hashtags}
                                                    onChange={(event) => setData('hashtags', event.target.value)}
                                                />
                                                <ErrorText>{errors.hashtags}</ErrorText>
                                            </div>
                                        </>
                                    )}

                                    {serviceType === 'Mentions Custom List' && (
                                        <div className="space-y-2">
                                            <Label htmlFor="mentions_custom_list">
                                                Usernames <span className="text-destructive">*</span>
                                            </Label>
                                            <Textarea
                                                name="mentions_custom_list"
                                                id="mentions_custom_list"
                                                rows="4"
                                                placeholder="*Usernames list separated by Enter."
                                                value={data.mentions_custom_list}
                                                onChange={(event) => {
                                                    const value = event.target.value;
                                                    const lineCount = countNonEmptyLines(value);

                                                    setData((current) => ({
                                                        ...current,
                                                        mentions_custom_list: value,
                                                        // Backend menghitung quantity Mentions Custom
                                                        // List dari custom_link lebih dulu, jadi
                                                        // samakan nilainya agar tidak terbaca kosong.
                                                        custom_link: value,
                                                        quantity: lineCount > 0 ? String(lineCount) : '',
                                                    }));
                                                }}
                                            />
                                            <ErrorText>{errors.mentions_custom_list}</ErrorText>
                                        </div>
                                    )}

                                    {serviceType === 'Mentions Hashtag' && (
                                        <div className="space-y-2">
                                            <Label htmlFor="hashtag">
                                                Hashtag <span className="text-destructive">*</span>
                                            </Label>
                                            <Input
                                                type="text"
                                                name="hashtags"
                                                id="hashtag"
                                                value={data.hashtags}
                                                onChange={(event) => setData('hashtags', event.target.value)}
                                            />
                                            <p className="text-xs text-destructive">*The hashtag you want to send.</p>
                                        </div>
                                    )}

                                    {(serviceType === 'Mentions User Followers' || serviceType === 'Comment Likes') && (
                                        <div className="space-y-2">
                                            <Label htmlFor="username">
                                                Username <span className="text-destructive">*</span>
                                            </Label>
                                            <Input
                                                type="text"
                                                name="username"
                                                id="username"
                                                value={data.username}
                                                onChange={(event) => setData('username', event.target.value)}
                                            />
                                            <p className="text-xs text-destructive">
                                                {serviceType === 'Comment Likes'
                                                    ? '*Username of the comment owner.'
                                                    : '*Username of the person you want to mention.'}
                                            </p>
                                        </div>
                                    )}

                                    {serviceType === 'Poll' && (
                                        <div className="space-y-2">
                                            <Label htmlFor="poll">
                                                Answer Number <span className="text-destructive">*</span>
                                            </Label>
                                            <Input
                                                type="text"
                                                name="poll"
                                                id="poll"
                                                value={data.poll}
                                                onChange={(event) => setData('poll', event.target.value)}
                                            />
                                            <p className="text-xs text-destructive">*Answer number of the poll.</p>
                                        </div>
                                    )}

                                    {serviceType === 'Comment Replies' && (
                                        <>
                                            <div className="space-y-2">
                                                <Label htmlFor="username_replies">
                                                    Username <span className="text-destructive">*</span>
                                                </Label>
                                                <Input
                                                    type="text"
                                                    name="username"
                                                    id="username_replies"
                                                    value={data.username}
                                                    onChange={(event) => setData('username', event.target.value)}
                                                />
                                                <p className="text-xs text-destructive">*Username of the comment owner.</p>
                                            </div>
                                            <div className="space-y-2">
                                                <Label htmlFor="comment_replies">
                                                    Comments <span className="text-destructive">*</span>
                                                </Label>
                                                <Textarea
                                                    name="comment_replies"
                                                    id="comment_replies"
                                                    rows="4"
                                                    placeholder="*Comments list separated by Enter."
                                                    value={data.comment_replies}
                                                    onChange={(event) => {
                                                        const value = event.target.value;
                                                        const lineCount = countNonEmptyLines(value);

                                                        setData((current) => ({
                                                            ...current,
                                                            comment_replies: value,
                                                            quantity:
                                                                lineCount > 0 ? String(lineCount) : '',
                                                        }));
                                                    }}
                                                />
                                                <ErrorText>{errors.comment_replies}</ErrorText>
                                            </div>
                                        </>
                                    )}

                                    {showCustomLink && (
                                        <div className="space-y-2" id="input_custom_link">
                                            <Label htmlFor="custom_link">Custom Link</Label>
                                            <Input
                                                type="text"
                                                name="custom_link"
                                                id="custom_link"
                                                value={data.custom_link}
                                                onChange={(event) => setData('custom_link', event.target.value)}
                                                aria-invalid={Boolean(errors.custom_link)}
                                            />
                                            <ErrorText>{errors.custom_link}</ErrorText>
                                        </div>
                                    )}
                                        </>
                                    )}

                                    <div className="flex flex-col gap-1 rounded-lg border bg-primary/5 p-4 sm:flex-row sm:items-center sm:justify-between">
                                        <div>
                                            <p className="text-sm font-medium">Total Harga</p>
                                            <p className="text-xs text-muted-foreground">
                                                {orderMode === 'mass'
                                                    ? 'Estimasi otomatis dari layanan dan total jumlah baris.'
                                                    : 'Estimasi otomatis dari layanan dan jumlah pesanan.'}
                                            </p>
                                        </div>
                                        <div className="flex items-baseline gap-1">
                                            <span className="text-sm text-muted-foreground">Rp</span>
                                            <span id="total-price" className="text-2xl font-semibold tracking-tight">
                                                {formatNumber(displayedEstimate)}
                                            </span>
                                        </div>
                                    </div>

                                    <div className="flex flex-col-reverse gap-2 border-t pt-4 sm:flex-row sm:justify-end">
                                        <Button type="reset" variant="outline" className="cursor-pointer" onClick={resetForm}>
                                            <RotateCcw /> Ulangi
                                        </Button>
                                        <Button type="submit" disabled={processing}>
                                            {orderMode === 'mass' ? <Boxes /> : <ShoppingCart />}
                                            {processing
                                                ? 'Mohon Tunggu...'
                                                : orderMode === 'mass'
                                                  ? 'Pesan Massal'
                                                  : 'Pesan'}
                                        </Button>
                                    </div>
                                </form>
                            </CardContent>
                        </Card>
                    </div>

                    <div className="min-w-0 space-y-6">
                        <Card>
                            <CardHeader className={cn(showOrderInfoModal && 'flex-row items-center justify-between space-y-0')}>
                                <CardTitle className="flex items-center gap-2 text-base">
                                    <Info className="size-4" /> Informasi
                                </CardTitle>
                                {showOrderInfoModal && (
                                    <Dialog>
                                        <DialogTrigger asChild>
                                            <Button type="button" size="sm" variant="outline">
                                                <Info className="size-4" aria-hidden="true" />
                                                Cara Pemesanan
                                            </Button>
                                        </DialogTrigger>
                                        <DialogContent className="sm:max-w-2xl">
                                            <DialogHeader>
                                                <DialogTitle className="flex items-center gap-2 font-semibold">
                                                    <Info className="size-4" aria-hidden="true" />
                                                    Cara Pemesanan
                                                </DialogTitle>
                                            </DialogHeader>
                                            <div
                                                className={cn(
                                                    INFO_CONTENT_CLASS,
                                                    'max-h-[60vh] overflow-y-auto pr-1',
                                                )}
                                                dangerouslySetInnerHTML={{ __html: orderInfo }}
                                            />
                                            <div className="mt-4 flex justify-end">
                                                <DialogClose asChild>
                                                    <Button type="button" variant="secondary">
                                                        Tutup
                                                    </Button>
                                                </DialogClose>
                                            </div>
                                        </DialogContent>
                                    </Dialog>
                                )}
                            </CardHeader>
                            <CardContent className="space-y-4">
                                <div className="rounded-lg border bg-muted/30 p-3">
                                    <p className="flex items-center gap-1.5 text-xs text-muted-foreground">
                                        <Wallet className="size-3.5" /> Sisa Saldo Anda
                                    </p>
                                    <p className="mt-1 text-xl font-semibold tracking-tight">
                                        {formatRupiah(authBalance)}
                                    </p>
                                </div>
                                {showOrderInfoInline ? (
                                    <div
                                        className={INFO_CONTENT_CLASS}
                                        dangerouslySetInnerHTML={{ __html: orderInfo }}
                                    />
                                ) : (
                                    !showOrderInfoModal && (
                                        <p className="text-sm text-muted-foreground">
                                            Pilih kategori terlebih dahulu, kemudian pilih layanan. Perhatikan
                                            minimal dan maksimal jumlah pesanan pada label Jumlah Pesanan, serta
                                            contoh target pesanan sebelum menekan tombol Pesan.
                                        </p>
                                    )
                                )}
                            </CardContent>
                        </Card>
                    </div>
                </div>
            </div>

            <Dialog open={showTargetModal} onOpenChange={setShowTargetModal}>
                <DialogContent className="sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <Info className="size-4" /> Contoh Target Pesanan
                        </DialogTitle>
                        <DialogDescription>
                            Format target yang diterima untuk masing-masing platform.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="max-h-[60vh] space-y-4 overflow-y-auto pr-1 text-sm">
                        <div className="space-y-1.5">
                            <h5 className="font-semibold">- Instagram</h5>
                            <ul className="list-disc space-y-1 pl-5 text-muted-foreground">
                                <li>
                                    <b className="text-foreground">Instagram Followers, Story, Live Video, Profile Visits</b> :{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">username</code>
                                </li>
                                <li>
                                    <b className="text-foreground">Instagram Likes, Views, Comments, Impressions, Saves, TV</b> :{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">
                                        https://www.instagram.com/p/one
                                    </code>
                                </li>
                            </ul>
                        </div>
                        <div className="space-y-1.5">
                            <h5 className="font-semibold">- Youtube</h5>
                            <ul className="list-disc space-y-1 pl-5 text-muted-foreground">
                                <li>
                                    <b className="text-foreground">Youtube Likes, Views, Shares, Komentar</b> :{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">
                                        https://www.youtube.com/watch?v=video-one
                                    </code>
                                </li>
                                <li>
                                    <b className="text-foreground">Youtube Live Steam</b> :{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">
                                        https://www.youtube.com/watch?v=video-one
                                    </code>
                                </li>
                                <li>
                                    <b className="text-foreground">Youtube Subscribers</b> :{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">
                                        https://www.youtube.com/channel/username
                                    </code>
                                </li>
                            </ul>
                        </div>
                        <div className="space-y-1.5">
                            <h5 className="font-semibold">- Facebook</h5>
                            <ul className="list-disc space-y-1 pl-5 text-muted-foreground">
                                <li>
                                    <b className="text-foreground">Facebook Page Likes, Page Followers</b> :{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">
                                        https://www.facebook.com/fanspage
                                    </code>
                                </li>
                                <li>
                                    <b className="text-foreground">Facebook Post Likes, Post Video</b> :{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">
                                        https://www.facebook.com/username/posts/one
                                    </code>
                                </li>
                                <li>
                                    <b className="text-foreground">Facebook Followers, Friends</b> :{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">
                                        https://www.facebook.com/username
                                    </code>
                                </li>
                                <li>
                                    <b className="text-foreground">Facebook Group Members</b> :{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">
                                        https://www.facebook.com/groups/group-one
                                    </code>
                                </li>
                            </ul>
                        </div>
                        <div className="space-y-1.5">
                            <h5 className="font-semibold">- Twitter</h5>
                            <ul className="list-disc space-y-1 pl-5 text-muted-foreground">
                                <li>
                                    <b className="text-foreground">Twitter Followers</b> :{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">username</code>
                                </li>
                                <li>
                                    <b className="text-foreground">Twitter Retweet, Favorite</b> :{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">
                                        https://twitter.com/username/status/tweet-one
                                    </code>
                                </li>
                            </ul>
                        </div>
                        <div className="space-y-1.5">
                            <h5 className="font-semibold">- Tik Tok</h5>
                            <ul className="list-disc space-y-1 pl-5 text-muted-foreground">
                                <li>
                                    <b className="text-foreground">Tik Tok Followers</b> :{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">
                                        username tiktok tanpa @ , contoh : yuzuriha_natsu
                                    </code>
                                </li>
                                <li>
                                    <b className="text-foreground">Tik Tok Likes / Views</b> :{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">
                                        https://vt.tiktok.com/video-one
                                    </code>
                                </li>
                            </ul>
                        </div>
                        <div className="space-y-1.5">
                            <h5 className="font-semibold">- Shopee</h5>
                            <ul className="list-disc space-y-1 pl-5 text-muted-foreground">
                                <li>
                                    <b className="text-foreground">Shopee Followers</b> :{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">username</code>
                                </li>
                                <li>
                                    <b className="text-foreground">Shopee Product Likes</b> :{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">
                                        https://shopee.co.id/product-one
                                    </code>
                                </li>
                            </ul>
                        </div>
                        <div className="space-y-1.5">
                            <h5 className="font-semibold">- Tokopedia</h5>
                            <ul className="list-disc space-y-1 pl-5 text-muted-foreground">
                                <li>
                                    <b className="text-foreground">Tokopedia Followers</b> :{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">
                                        https://www.tokopedia.com/username
                                    </code>
                                </li>
                                <li>
                                    <b className="text-foreground">Tokopedia Wishlist, Favorite</b> :{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">
                                        https://www.tokopedia.com/username/product-one
                                    </code>
                                </li>
                            </ul>
                        </div>
                        <div className="space-y-1.5">
                            <h5 className="font-semibold">- Website Traffic</h5>
                            <ul className="list-disc space-y-1 pl-5 text-muted-foreground">
                                <li>
                                    <b className="text-foreground">Website Traffic</b> :{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">
                                        https://website.com/page/site/pertanyaan-umum
                                    </code>
                                </li>
                            </ul>
                        </div>
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setShowTargetModal(false)}>
                            Close
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </UserLayout>
    );
}
