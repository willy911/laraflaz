import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

function flashMessage(value) {
    if (typeof value === 'string') {
        return value;
    }

    return value?.msg ?? value?.message ?? null;
}

function FieldError({ errors, name }) {
    if (!errors?.[name]) {
        return null;
    }

    return <p className="text-sm text-destructive">{errors[name]}</p>;
}

function formatNumber(value) {
    return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(Number(value ?? 0));
}

function toNumber(value) {
    const parsed = Number(value);

    return Number.isFinite(parsed) ? parsed : 0;
}

function providerInfo(service) {
    if (!service) {
        return '-';
    }

    const providerName = String(service.provider_name ?? '').trim();
    const providerProfit = toNumber(service.provider_profit);
    const profitText =
        service.provider_profit_type === 'persen'
            ? `${formatNumber(providerProfit)}%`
            : `Rp ${formatNumber(providerProfit)}`;

    return providerName ? `${providerName} • ${profitText}` : profitText;
}

export default function CustomPriceForm({ customPrice = null, users = [], services = [] }) {
    const page = usePage();
    const errors = page.props?.errors ?? {};
    const isEdit = customPrice !== null;
    const title = isEdit ? `Edit Harga Khusus #${customPrice.id}` : 'Tambah Harga Khusus';
    const errorMessage = flashMessage(Object.values(errors)[0]);
    const initialDiscount = customPrice?.discount_percent ?? customPrice?.discount ?? 0;

    const { data, setData, post, put, processing } = useForm({
        user_id: customPrice?.user_id ?? '',
        service_id: customPrice?.service_id ?? '',
        discount: initialDiscount,
    });

    const selectedService = services.find((service) => String(service.id) === String(data.service_id));
    const apiPrice = selectedService
        ? toNumber(
              selectedService.base_price ??
                  Math.max(0, toNumber(selectedService.price) - toNumber(selectedService.profit)),
          )
        : 0;
    const providerProfit = selectedService ? toNumber(selectedService.profit) : 0;
    const discountPercent = Math.min(100, Math.max(0, toNumber(data.discount)));
    const gross = apiPrice + providerProfit;
    const discountAmount = (gross * discountPercent) / 100;
    const finalPrice = Math.max(0, Math.round((gross - discountAmount) * 100) / 100);

    function submit(event) {
        event.preventDefault();
        if (isEdit) {
            put(`/admin/custom-prices/${customPrice.id}`, { preserveScroll: true });
        } else {
            post('/admin/custom-prices', { preserveScroll: true });
        }
    }

    return (
        <AdminLayout>
            <Head title={title} />

            <div className="mx-auto w-full max-w-3xl space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">{title}</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Harga akhir = (Harga API + Profit provider) − Diskon%. Profit mengikuti pengaturan provider;
                        admin hanya mengisi Diskon (%).
                    </p>
                    {isEdit && customPrice?.is_dynamic === false && (
                        <p className="mt-1 text-xs text-muted-foreground">
                            Baris lama (harga tetap) akan dikonversi ke mode diskon mengikuti harga &amp; profit provider
                            saat disimpan.
                        </p>
                    )}
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Data Harga Khusus</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={submit} className="grid gap-4">
                            <div className="grid gap-2">
                                <Label htmlFor="custom-price-user">Pengguna</Label>
                                <select
                                    id="custom-price-user"
                                    value={data.user_id}
                                    onChange={(event) => setData('user_id', event.target.value)}
                                    className={SELECT_CLASS}
                                    aria-invalid={errors.user_id ? true : undefined}
                                >
                                    <option value="">Pilih pengguna</option>
                                    {users.map((user) => (
                                        <option key={user.id} value={user.id}>
                                            {user.username}
                                        </option>
                                    ))}
                                </select>
                                <FieldError errors={errors} name="user_id" />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="custom-price-service">Layanan</Label>
                                <select
                                    id="custom-price-service"
                                    value={data.service_id}
                                    onChange={(event) => setData('service_id', event.target.value)}
                                    className={SELECT_CLASS}
                                    aria-invalid={errors.service_id ? true : undefined}
                                >
                                    <option value="">Pilih layanan</option>
                                    {services.map((service) => (
                                        <option key={service.id} value={service.id}>
                                            {service.name}
                                        </option>
                                    ))}
                                </select>
                                <FieldError errors={errors} name="service_id" />
                            </div>

                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="grid gap-2">
                                    <Label htmlFor="custom-price-api">Harga API</Label>
                                    <Input
                                        id="custom-price-api"
                                        type="text"
                                        readOnly
                                        value={selectedService ? formatNumber(apiPrice) : '-'}
                                        className="bg-muted/50"
                                        aria-label="Harga API layanan terpilih"
                                    />
                                    <p className="text-xs text-muted-foreground">
                                        Harga dasar layanan (harga jual − profit provider), read-only dan otomatis
                                        mengikuti perubahan layanan.
                                    </p>
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="custom-price-provider-profit">Profit Provider</Label>
                                    <Input
                                        id="custom-price-provider-profit"
                                        type="text"
                                        readOnly
                                        value={selectedService ? formatNumber(providerProfit) : '-'}
                                        className="bg-muted/50"
                                        aria-label="Profit provider layanan terpilih"
                                    />
                                    <p className="text-xs text-muted-foreground">
                                        {selectedService
                                            ? `${providerInfo(selectedService)} → profit mengikuti provider (read-only).`
                                            : 'Pilih layanan untuk melihat profit provider.'}
                                    </p>
                                </div>
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="custom-price-discount">Diskon (%)</Label>
                                <Input
                                    id="custom-price-discount"
                                    type="number"
                                    step="any"
                                    min="0"
                                    max="100"
                                    value={data.discount}
                                    onChange={(event) => setData('discount', event.target.value)}
                                    aria-invalid={errors.discount ? true : undefined}
                                />
                                <FieldError errors={errors} name="discount" />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="custom-price-final">Harga Akhir</Label>
                                <Input
                                    id="custom-price-final"
                                    type="text"
                                    readOnly
                                    value={selectedService ? formatNumber(finalPrice) : '-'}
                                    className="bg-muted/50 font-semibold"
                                    aria-label="Preview harga akhir"
                                />
                                <p className="text-xs text-muted-foreground">
                                    {selectedService
                                        ? `Preview realtime: (Harga API ${formatNumber(apiPrice)} + Profit Provider ${formatNumber(providerProfit)}) × (1 − ${formatNumber(discountPercent)}%) = ${formatNumber(finalPrice)} (diskon ${formatNumber(discountAmount)}).`
                                        : 'Pilih layanan untuk melihat preview harga akhir.'}
                                </p>
                            </div>

                            <div className="flex flex-wrap items-center gap-2 pt-2">
                                <Button type="submit" disabled={processing}>
                                    {processing ? 'Menyimpan…' : 'Submit'}
                                </Button>
                                <Button variant="outline" asChild>
                                    <Link href="/admin/custom-prices">
                                        <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                                        Batal
                                    </Link>
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
