import { Head, Link } from '@inertiajs/react';
import axios from 'axios';
import { ArrowLeft, Download, Loader2 } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import CategoryCombobox from '../../../components/fetch-service/CategoryCombobox.jsx';
import ProviderCombobox, { normalizeCurrency, normalizeProfitType } from '../../../components/fetch-service/ProviderCombobox.jsx';
import { Alert, AlertDescription, AlertTitle } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Label } from '../../../components/ui/label.jsx';

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}

async function postJson(url, payload) {
    return axios.post(url, payload, {
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrfToken(),
            'Content-Type': 'application/json',
        },
        withCredentials: true,
    });
}

function extractError(error, fallback = 'Terjadi kesalahan.') {
    const data = error?.response?.data;

    if (data?.errors && typeof data.errors === 'object') {
        const first = Object.values(data.errors)[0];
        if (Array.isArray(first) && first[0]) return String(first[0]);
        if (typeof first === 'string') return first;
    }

    const message = data?.message;
    if (typeof message === 'string' && message.trim()) return message;
    if (message && typeof message === 'object') return JSON.stringify(message);

    return fallback;
}

function formatNumber(value) {
    const amount = Number(value);
    if (Number.isNaN(amount)) return '-';

    return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(amount);
}

function profitDisplay(provider) {
    const value = Number(provider?.profit) || 0;

    if (normalizeProfitType(provider?.profit_type) === 'persen') {
        return `${formatNumber(value)}%`;
    }

    return `Rp ${formatNumber(value)}`;
}

function ProviderInfo({ provider }) {
    if (!provider) return null;

    const currency = normalizeCurrency(provider.currency);
    const kurs = Number(provider.kurs) || 0;

    return (
        <div className="bg-muted/40 space-y-1 rounded-md border p-2 text-xs">
            <div className="flex items-center justify-between gap-2">
                <span className="text-muted-foreground">Provider</span>
                <span className="font-medium">{provider.name ?? `Provider #${provider.id}`}</span>
            </div>
            <div className="flex items-center justify-between gap-2">
                <span className="text-muted-foreground">Profit</span>
                <span className="font-medium">{profitDisplay(provider)}</span>
            </div>
            <div className="flex items-center justify-between gap-2">
                <span className="text-muted-foreground">Mata uang</span>
                <span className="font-medium">{currency === 'dollar_us' ? 'USD' : 'IDR'}</span>
            </div>
            <div className="flex items-center justify-between gap-2">
                <span className="text-muted-foreground">Kurs</span>
                <span className="font-medium">
                    {currency === 'dollar_us' ? (kurs > 0 ? formatNumber(kurs) : '-') : '1'}
                </span>
            </div>
            <p className="text-muted-foreground pt-1">
                Profit, mata uang, dan kurs mengikuti pengaturan provider dan dihitung otomatis saat layanan di-fetch.
            </p>
        </div>
    );
}

export default function FetchServiceCatOnCat({ providers = [], categories = [] }) {
    const [providerId, setProviderId] = useState('');
    const [apiCategories, setApiCategories] = useState([]);
    const [categoriesLoading, setCategoriesLoading] = useState(false);
    const [categoryApi, setCategoryApi] = useState('');

    const [serviceCategoryId, setServiceCategoryId] = useState('');

    const [importing, setImporting] = useState(false);
    const [result, setResult] = useState(null);

    const selectedProvider = (providers || []).find((provider) => String(provider.id) === String(providerId)) ?? null;

    const loadCategories = async (apiId) => {
        setCategoriesLoading(true);
        setApiCategories([]);
        try {
            const response = await postJson('/admin/fetch-service/cat-on-cat/categories', { api_id: apiId });
            const data = response.data ?? {};

            if (data.status === 'success') {
                setApiCategories(Array.isArray(data.categories) ? data.categories : []);
            } else {
                toast.error('Gagal!', { description: typeof data.message === 'string' ? data.message : 'Gagal memuat kategori.' });
            }
        } catch (error) {
            toast.error('Gagal!', { description: extractError(error, 'Gagal memuat kategori provider.') });
        } finally {
            setCategoriesLoading(false);
        }
    };

    const handleProviderChange = (nextId) => {
        setProviderId(nextId);
        setCategoryApi('');
        setApiCategories([]);
        setResult(null);

        if (nextId) {
            loadCategories(nextId);
        }
    };

    const handleImport = async () => {
        if (!providerId) {
            toast.error('Gagal!', { description: 'Pilih provider terlebih dahulu.' });
            return;
        }
        if (!categoryApi) {
            toast.error('Gagal!', { description: 'Pilih kategori API sumber.' });
            return;
        }
        if (!serviceCategoryId) {
            toast.error('Gagal!', { description: 'Pilih kategori lokal tujuan.' });
            return;
        }

        setImporting(true);
        setResult(null);

        try {
            const payload = {
                api_id: providerId,
                category_api: categoryApi,
                service_category_id: serviceCategoryId,
            };

            const response = await postJson('/admin/fetch-service/cat-on-cat/import', payload);
            const data = response.data ?? {};

            if (data.status === 'success') {
                setResult({
                    inserted: data.inserted ?? 0,
                    skipped: data.skipped ?? 0,
                    message: data.message ?? null,
                });
                toast.success('Berhasil!', {
                    description:
                        data.message ?? `${data.inserted ?? 0} layanan ditambahkan, ${data.skipped ?? 0} dilewati.`,
                });
            } else {
                toast.error('Gagal!', { description: typeof data.message === 'string' ? data.message : 'Gagal mengimport layanan.' });
            }
        } catch (error) {
            toast.error('Gagal!', { description: extractError(error, 'Gagal mengimport layanan.') });
        } finally {
            setImporting(false);
        }
    };

    return (
        <AdminLayout title="Fetch Layanan Cat on Cat" breadcrumbs={[{ label: 'Fetch Cat on Cat', href: '/admin/fetch-service/cat-on-cat' }]}>
            <Head title="Fetch Layanan Cat on Cat" />

            <div className="mx-auto grid w-full grid-cols-12 items-start gap-4">
                <div className="col-span-12">
                    <Button asChild variant="outline" size="sm">
                        <Link href="/admin/service">
                            <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                            Kembali
                        </Link>
                    </Button>
                </div>

                <div className="col-span-12 lg:col-span-6">
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Fetch Cat on Cat</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <p className="text-sm text-muted-foreground">
                                Ambil layanan dari kategori API tertentu dan masukkan ke kategori lokal yang dipilih.
                            </p>

                            <div className="grid gap-2">
                                <Label htmlFor="catoncat-provider" isRequired>
                                    Provider
                                </Label>
                                <ProviderCombobox
                                    id="catoncat-provider"
                                    providers={providers}
                                    value={providerId}
                                    onChange={handleProviderChange}
                                    disabled={importing}
                                />
                            </div>

                            {providerId && (
                                <div className="grid gap-2">
                                    <Label htmlFor="catoncat-api-category" isRequired>
                                        Kategori API (Sumber)
                                    </Label>
                                    <CategoryCombobox
                                        id="catoncat-api-category"
                                        options={apiCategories}
                                        value={categoryApi}
                                        onChange={setCategoryApi}
                                        placeholder={categoriesLoading ? 'Memuat kategori...' : 'Pilih kategori API...'}
                                        emptyText={categoriesLoading ? 'Memuat kategori...' : 'Kategori tidak ditemukan.'}
                                        disabled={categoriesLoading || importing}
                                    />
                                </div>
                            )}

                            <div className="grid gap-2">
                                <Label htmlFor="catoncat-local-category" isRequired>
                                    Kategori Lokal (Tujuan)
                                </Label>
                                <CategoryCombobox
                                    id="catoncat-local-category"
                                    options={categories}
                                    value={serviceCategoryId}
                                    onChange={setServiceCategoryId}
                                    placeholder="Pilih kategori lokal..."
                                    disabled={importing}
                                />
                            </div>

                            <ProviderInfo provider={selectedProvider} />

                            <Button type="button" className="w-full" onClick={handleImport} disabled={importing || categoriesLoading}>
                                {importing ? (
                                    <>
                                        <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                                        Memproses...
                                    </>
                                ) : (
                                    <>
                                        <Download className="h-4 w-4" aria-hidden="true" />
                                        Proses Import
                                    </>
                                )}
                            </Button>

                            {result && (
                                <Alert className="border-emerald-500/50 bg-emerald-500/10 text-emerald-700">
                                    <AlertTitle>Hasil Import</AlertTitle>
                                    <AlertDescription>
                                        <div className="flex flex-wrap items-center gap-2">
                                            <Badge variant="green">Ditambahkan: {result.inserted}</Badge>
                                            <Badge variant="amber">Dilewati: {result.skipped}</Badge>
                                            {result.message && <span className="text-sm">{result.message}</span>}
                                        </div>
                                    </AlertDescription>
                                </Alert>
                            )}
                        </CardContent>
                    </Card>
                </div>
            </div>
        </AdminLayout>
    );
}
