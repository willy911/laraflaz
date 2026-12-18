import { Head, useForm } from '@inertiajs/react';
import {
    AtSign,
    Boxes,
    Camera,
    CircleCheck,
    Gamepad2,
    Image as ImageIcon,
    ListOrdered,
    Music2,
    Play,
    RotateCcw,
    ShoppingCart,
    Tags,
    Users,
} from 'lucide-react';
import { useState } from 'react';
import Combobox from '../../../components/order/combobox.jsx';
import { Alert, AlertDescription } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Textarea } from '../../../components/ui/textarea.jsx';
import UserLayout from '../../../Layouts/UserLayout.jsx';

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

function estimatedTotal(service, totalQuantity) {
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

export default function OrderMassal({ services = [] }) {
    const { data, setData, post, processing, errors } = useForm({
        service_id: '',
        data_order: '',
    });

    const [showFilterCategory, setShowFilterCategory] = useState(false);
    const [categoryName, setCategoryName] = useState('');
    const [platformKeyword, setPlatformKeyword] = useState('');

    const categories = [...new Set(services.map((service) => service.category_name).filter(Boolean))];

    const visibleServices = services.filter((service) => {
        const matchCategory = !categoryName || service.category_name === categoryName;
        const matchPlatform =
            !platformKeyword || String(service.category_name ?? '').toLowerCase().includes(platformKeyword);

        return matchCategory && matchPlatform;
    });

    const categoryOptions = categories.map((category) => ({ value: category, label: category }));

    const serviceOptions = visibleServices.map((service) => ({
        value: String(service.id),
        label: serviceOptionLabel(service),
    }));

    const selectedService = services.find((service) => String(service.id) === String(data.service_id));
    const lines = orderLines(data.data_order);
    const validRows = lines.map((line) => parseOrderRow(line)).filter(Boolean);
    const invalidLineCount = lines.length - validRows.length;
    const totalQuantity = validRows.reduce((sum, row) => sum + row.quantity, 0);
    const estimate = estimatedTotal(selectedService, totalQuantity);
    const isFixedUnitPrice =
        Number(selectedService?.max) === 1 ||
        selectedService?.type === 'Package' ||
        selectedService?.type === 'Custom Comments Package';

    const pickCategory = (value) => {
        setCategoryName(value);
        setPlatformKeyword('');
        setData('service_id', '');
    };

    const pickPlatform = (keyword) => {
        setPlatformKeyword(keyword);
        setCategoryName('');
        setData('service_id', '');
    };

    const resetForm = () => {
        setCategoryName('');
        setPlatformKeyword('');
        setData({
            service_id: '',
            data_order: '',
        });
    };

    const submit = (event) => {
        event.preventDefault();
        post(window.location.pathname, {
            transform: () => ({
                service_id: data.service_id,
                data_order: data.data_order,
            }),
        });
    };

    return (
        <UserLayout>
            <Head title="Pemesanan Massal" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-semibold tracking-tight">Buat Pesanan Massal</h1>
                    <p className="text-sm text-muted-foreground">
                        Satu layanan untuk banyak target sekaligus — satu target per baris.
                    </p>
                </div>

                <Alert className="border-amber-500/40 bg-amber-50 text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">
                    <Boxes />
                    <AlertDescription className="text-amber-800 dark:text-amber-200/90">
                        <b>Info:</b> Fitur ini digunakan untuk melakukan pesanan dengan layanan yang sama tetapi dengan
                        lebih dari satu target atau banyak target.
                    </AlertDescription>
                </Alert>

                <Card>
                    <CardHeader className="flex flex-row items-center justify-between space-y-0">
                        <CardTitle className="flex items-center gap-2 text-base">
                            <ShoppingCart className="size-4" /> Buat Pesanan
                        </CardTitle>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => setShowFilterCategory((show) => !show)}
                        >
                            <Tags /> Kategori
                        </Button>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <form method="post" id="main-form" onSubmit={submit} className="grid gap-4">
                            {showFilterCategory && (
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
                            )}

                            <div className="grid gap-4 md:grid-cols-2">
                                <div className="space-y-2">
                                    <Label htmlFor="category">
                                        Kategori <span className="text-destructive">*</span>
                                    </Label>
                                    <Combobox
                                        id="category"
                                        options={categoryOptions}
                                        value={categoryName}
                                        onChange={pickCategory}
                                        placeholder="Pilih..."
                                        searchPlaceholder="Cari kategori..."
                                        emptyText="Tidak ada data ditemukan."
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="service">
                                        Layanan <span className="text-destructive">*</span>
                                    </Label>
                                    <Combobox
                                        id="service"
                                        options={serviceOptions}
                                        value={String(data.service_id || '')}
                                        onChange={(value) => setData('service_id', value)}
                                        placeholder={
                                            categoryName || platformKeyword
                                                ? 'Pilih layanan...'
                                                : 'Pilih kategori dahulu...'
                                        }
                                        searchPlaceholder="Cari layanan..."
                                        emptyText="Tidak ada data ditemukan."
                                    />
                                    <ErrorText>{errors.service_id}</ErrorText>
                                </div>
                            </div>

                            <div className="space-y-2">
                                <Label>Deskripsi Layanan</Label>
                                <p
                                    id="description"
                                    className="rounded-md border bg-muted/40 p-3 text-sm break-words whitespace-pre-line"
                                >
                                    {selectedService?.description || '-'}
                                </p>
                            </div>

                            {selectedService && (
                                <div className="space-y-2 rounded-lg border bg-muted/30 p-4 text-sm">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Badge variant="secondary">
                                            Harga: {formatRupiah(selectedService.price)}
                                            {isFixedUnitPrice ? ' (per unit)' : ' / 1K'}
                                        </Badge>
                                        <Badge variant="secondary">Min: {selectedService.min}</Badge>
                                        <Badge variant="secondary">Max: {selectedService.max}</Badge>
                                        <Badge variant="secondary">Tipe: {selectedService.type || 'Default'}</Badge>
                                    </div>
                                    <p className="text-muted-foreground">
                                        Estimasi:{' '}
                                        <span className="font-semibold text-foreground">{formatRupiah(estimate)}</span>{' '}
                                        untuk {validRows.length} baris
                                    </p>
                                </div>
                            )}

                            <div className="space-y-2">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <Label htmlFor="data-order">
                                        Target|Jumlah Pesan <span className="text-destructive">*</span>
                                    </Label>
                                    <Badge variant="secondary">{lines.length} baris</Badge>
                                </div>
                                <Textarea
                                    name="data_order"
                                    id="data-order"
                                    rows="10"
                                    placeholder={'contoh:\ntarget1|1000\ntarget2|500'}
                                    value={data.data_order}
                                    onChange={(event) => setData('data_order', event.target.value)}
                                    aria-invalid={Boolean(errors.data_order || errors.targets)}
                                />
                                <p className="text-xs text-muted-foreground">
                                    Format tiap baris <code>Target|Jumlah Pesan</code>, maksimal 50 baris.
                                </p>
                                {invalidLineCount > 0 && (
                                    <p className="text-xs text-amber-600 dark:text-amber-400">
                                        {invalidLineCount} baris tidak valid — pastikan formatnya Target|Jumlah Pesan
                                        dengan jumlah berupa angka lebih dari 0.
                                    </p>
                                )}
                                <ErrorText>{errors.data_order}</ErrorText>
                                <ErrorText>{errors.targets}</ErrorText>
                            </div>

                            <div className="flex flex-col-reverse gap-2 border-t pt-4 sm:flex-row sm:justify-end">
                                <Button type="reset" variant="outline" className="cursor-pointer" onClick={resetForm}>
                                    <RotateCcw /> Reset
                                </Button>
                                <Button type="submit" disabled={processing}>
                                    <CircleCheck />
                                    {processing ? 'Mohon Tunggu...' : 'Submit'}
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>
            </div>
        </UserLayout>
    );
}
