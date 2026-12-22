import { Head, Link } from '@inertiajs/react';
import axios from 'axios';
import { ArrowLeft, Loader2, Search } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import CategoryCombobox from '../../../components/fetch-service/CategoryCombobox.jsx';
import ProviderCombobox, { normalizeCurrency, normalizeProfitType } from '../../../components/fetch-service/ProviderCombobox.jsx';
import { Alert, AlertDescription, AlertTitle } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Textarea } from '../../../components/ui/textarea.jsx';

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

function formatPrice(value) {
    if (value === null || value === undefined || value === '') return '-';
    const amount = Number(value);
    if (Number.isNaN(amount)) return String(value);

    return `Rp ${formatNumber(amount)}`;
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

function displayValue(value) {
    if (value === null || value === undefined || value === '') return '-';
    return String(value);
}

function flagBadge(value) {
    const truthy = value === true || value === 1 || value === '1' || value === 'true';
    return truthy ? <Badge variant="green">Ya</Badge> : <Badge variant="outline">Tidak</Badge>;
}

export default function FetchServiceById({ providers = [], categories = [] }) {
    const [providerId, setProviderId] = useState('');
    const [serviceIdsText, setServiceIdsText] = useState('');
    const [withCategory, setWithCategory] = useState(true);
    const [serviceCategoryId, setServiceCategoryId] = useState('');

    const [loading, setLoading] = useState(false);
    const [result, setResult] = useState(null);
    const [services, setServices] = useState([]);

    const selectedProvider = (providers || []).find((provider) => String(provider.id) === String(providerId)) ?? null;

    const handleProviderChange = (nextId) => {
        setProviderId(nextId);
        setServices([]);
        setResult(null);
    };

    const parseServiceIds = () =>
        Array.from(
            new Set(
                String(serviceIdsText)
                    .split(/[\s,;]+/)
                    .map((id) => id.trim())
                    .filter(Boolean),
            ),
        );

    const handleSubmit = async (event) => {
        event?.preventDefault?.();

        if (!providerId) {
            toast.error('Gagal!', { description: 'Pilih provider terlebih dahulu.' });
            return;
        }

        const serviceIds = parseServiceIds();
        if (serviceIds.length === 0) {
            toast.error('Gagal!', { description: 'Isi minimal satu ID layanan.' });
            return;
        }

        if (!withCategory && !serviceCategoryId) {
            toast.error('Gagal!', { description: 'Pilih kategori lokal atau aktifkan Fetch With Category.' });
            return;
        }

        setLoading(true);
        setResult(null);
        setServices([]);

        try {
            const payload = {
                api_id: providerId,
                service_ids: serviceIds.join(','),
                with_category: withCategory,
                ...(withCategory ? {} : { service_category_id: serviceCategoryId }),
            };

            const response = await postJson('/admin/fetch-service/by-id/fetch', payload);
            const data = response.data ?? {};

            if (data.status === 'success') {
                const fetched = Array.isArray(data.services) ? data.services : [];
                setServices(fetched);
                setResult({
                    inserted: data.inserted ?? 0,
                    skipped: data.skipped ?? 0,
                    message: data.message ?? null,
                });
                toast.success('Berhasil!', {
                    description: data.message ?? `${fetched.length} layanan berhasil diproses.`,
                });
                setServiceIdsText('');
            } else {
                const message = typeof data.message === 'string' ? data.message : 'Gagal memproses layanan.';
                toast.error('Gagal!', { description: message });
            }
        } catch (error) {
            toast.error('Gagal!', { description: extractError(error, 'Gagal mengambil layanan dari provider.') });
        } finally {
            setLoading(false);
        }
    };

    const columns = [
        {
            id: 'service_id',
            accessorKey: 'service_id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => displayValue(row.original.service_id),
        },
        {
            id: 'name',
            accessorKey: 'name',
            headerName: 'Nama',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Nama" />,
            cell: ({ row }) => (
                <span className="whitespace-normal font-medium text-foreground">
                    {displayValue(row.original.name)}
                </span>
            ),
        },
        {
            id: 'category',
            accessorKey: 'category',
            headerName: 'Kategori',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Kategori" />,
            cell: ({ row }) => displayValue(row.original.category),
        },
        {
            id: 'description',
            accessorKey: 'description',
            headerName: 'Deskripsi',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Deskripsi" />,
            cell: ({ row }) => (
                <span
                    className="block max-w-72 truncate whitespace-normal"
                    title={displayValue(row.original.description)}
                >
                    {displayValue(row.original.description)}
                </span>
            ),
        },
        {
            id: 'price',
            accessorKey: 'price',
            headerName: 'Harga',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Harga" />,
            cell: ({ row }) => formatPrice(row.original.price),
        },
        {
            id: 'min',
            accessorKey: 'min',
            headerName: 'Min',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Min" />,
            cell: ({ row }) => displayValue(row.original.min),
        },
        {
            id: 'max',
            accessorKey: 'max',
            headerName: 'Max',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Max" />,
            cell: ({ row }) => displayValue(row.original.max),
        },
        {
            id: 'type',
            accessorKey: 'type',
            headerName: 'Tipe',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tipe" />,
            cell: ({ row }) => displayValue(row.original.type),
        },
        {
            id: 'is_refill',
            accessorKey: 'is_refill',
            headerName: 'Refill',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Refill" />,
            cell: ({ row }) => flagBadge(row.original.is_refill),
        },
        {
            id: 'is_cancel',
            accessorKey: 'is_cancel',
            headerName: 'Cancel',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Cancel" />,
            cell: ({ row }) => flagBadge(row.original.is_cancel),
        },
    ];

    return (
        <AdminLayout title="Fetch Layanan By ID" breadcrumbs={[{ label: 'Fetch By ID', href: '/admin/fetch-service/by-id' }]}>
            <Head title="Fetch Layanan By ID" />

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
                            <CardTitle className="text-base">Fetch By ID</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <p className="text-sm text-muted-foreground">
                                Ambil layanan dari provider berdasarkan daftar ID layanan yang diisi manual.
                            </p>

                            <form onSubmit={handleSubmit} className="space-y-4">
                                <div className="grid gap-2">
                                    <Label htmlFor="byid-provider" isRequired>
                                        Provider
                                    </Label>
                                    <ProviderCombobox
                                        id="byid-provider"
                                        providers={providers}
                                        value={providerId}
                                        onChange={handleProviderChange}
                                        disabled={loading}
                                    />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="byid-service-ids" isRequired>
                                        ID Layanan Provider
                                    </Label>
                                    <Textarea
                                        id="byid-service-ids"
                                        value={serviceIdsText}
                                        onChange={(event) => setServiceIdsText(event.target.value)}
                                        placeholder="Pisahkan dengan koma atau baris baru, contoh: 101, 102, 105"
                                        className="min-h-[180px] font-mono text-sm"
                                        disabled={loading}
                                    />
                                    <p className="text-xs text-muted-foreground">
                                        Bisa berisi banyak ID, dipisah koma, spasi, atau baris baru. Duplikat otomatis diabaikan.
                                    </p>
                                </div>

                                <div className="flex items-center gap-2">
                                    <input
                                        id="byid-with-category"
                                        type="checkbox"
                                        checked={withCategory}
                                        onChange={(event) => setWithCategory(event.target.checked)}
                                        className="size-4 rounded border-input accent-primary"
                                        disabled={loading}
                                    />
                                    <Label htmlFor="byid-with-category" className="cursor-pointer font-normal">
                                        Fetch With Category
                                    </Label>
                                </div>

                                {!withCategory ? (
                                    <div className="grid gap-2">
                                        <Label htmlFor="byid-local-category" isRequired>
                                            Kategori Lokal
                                        </Label>
                                        <CategoryCombobox
                                            id="byid-local-category"
                                            options={categories}
                                            value={serviceCategoryId}
                                            onChange={setServiceCategoryId}
                                            placeholder="Pilih kategori lokal..."
                                            disabled={loading}
                                        />
                                        <p className="text-xs text-muted-foreground">
                                            Semua layanan yang di-fetch akan dimasukkan ke kategori lokal ini.
                                        </p>
                                    </div>
                                ) : (
                                    <p className="rounded-md border border-dashed bg-muted/40 px-3 py-2 text-xs text-muted-foreground">
                                        Kategori lokal akan dibuat/dicocokkan otomatis berdasarkan kategori dari provider.
                                    </p>
                                )}

                                <ProviderInfo provider={selectedProvider} />

                                <Button type="submit" className="w-full" disabled={loading}>
                                    {loading ? (
                                        <>
                                            <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                                            Memproses...
                                        </>
                                    ) : (
                                        <>
                                            <Search className="h-4 w-4" aria-hidden="true" />
                                            Submit
                                        </>
                                    )}
                                </Button>
                            </form>

                            {result && (
                                <Alert className="border-emerald-500/50 bg-emerald-500/10 text-emerald-700">
                                    <AlertTitle>Hasil Fetch</AlertTitle>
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

                {services.length > 0 && (
                    <div className="col-span-12">
                        <Card>
                            <CardHeader>
                                <CardTitle className="text-base">Hasil Layanan ({services.length})</CardTitle>
                            </CardHeader>
                            <CardContent>
                                <DataTable
                                    columns={columns}
                                    data={services}
                                    card={false}
                                    storageKey="table_fetch_service_by_id"
                                    emptyText="Belum ada layanan."
                                    showFilterToggle={false}
                                    getRowId={(row, index) => `${row?.service_id ?? 'row'}-${index}`}
                                />
                            </CardContent>
                        </Card>
                    </div>
                )}
            </div>
        </AdminLayout>
    );
}
