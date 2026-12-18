import { Head, Link } from '@inertiajs/react';
import axios from 'axios';
import { ArrowLeft, Download, Loader2 } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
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

export default function FetchServiceMassal({ providers = [] }) {
    const [providerId, setProviderId] = useState('');

    const [importing, setImporting] = useState(false);
    const [result, setResult] = useState(null);

    const selectedProvider = (providers || []).find((provider) => String(provider.id) === String(providerId)) ?? null;

    const handleProviderChange = (nextId) => {
        setProviderId(nextId);
        setResult(null);
    };

    const handleImport = async () => {
        if (!providerId) {
            toast.error('Gagal!', { description: 'Pilih provider terlebih dahulu.' });
            return;
        }

        setImporting(true);
        setResult(null);

        try {
            const response = await postJson('/admin/fetch-service/massal/import', { api_id: providerId });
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
            toast.error('Gagal!', { description: extractError(error, 'Gagal mengimport semua layanan.') });
        } finally {
            setImporting(false);
        }
    };

    return (
        <AdminLayout title="Fetch Layanan Massal" breadcrumbs={[{ label: 'Fetch Massal', href: '/admin/fetch-service/massal' }]}>
            <Head title="Fetch Layanan Massal" />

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
                            <CardTitle className="text-base">Fetch Massal (Semua Layanan)</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <p className="text-sm text-muted-foreground">
                                Import <strong>semua</strong> layanan dari provider. Kategori lokal akan dibuat otomatis berdasarkan nama
                                kategori API. Layanan yang sudah ada akan dilewati.
                            </p>

                            <div className="grid gap-2">
                                <Label htmlFor="massal-provider" isRequired>
                                    Provider
                                </Label>
                                <ProviderCombobox
                                    id="massal-provider"
                                    providers={providers}
                                    value={providerId}
                                    onChange={handleProviderChange}
                                    disabled={importing}
                                />
                            </div>

                            <ProviderInfo provider={selectedProvider} />

                            <Button type="button" className="w-full" onClick={handleImport} disabled={importing}>
                                {importing ? (
                                    <>
                                        <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                                        Memproses semua layanan...
                                    </>
                                ) : (
                                    <>
                                        <Download className="h-4 w-4" aria-hidden="true" />
                                        Import Semua Layanan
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
