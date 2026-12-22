import { Head, Link } from '@inertiajs/react';
import axios from 'axios';
import { ArrowLeft, Loader2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { toast } from 'sonner';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import CategoryCombobox from '../../../components/fetch-service/CategoryCombobox.jsx';
import ProviderCombobox, { providerDefaults } from '../../../components/fetch-service/ProviderCombobox.jsx';
import { Alert, AlertDescription, AlertTitle } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Checkbox } from '../../../components/ui/checkbox.jsx';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '../../../components/ui/dialog.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { cn } from '../../../lib/utils.js';

const PAGE_SIZE_OPTIONS = [50, 100, 200, 500];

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

function formatPrice(value) {
    if (value === null || value === undefined || value === '') return '-';
    const amount = Number(value);
    if (Number.isNaN(amount)) return String(value);

    return `Rp ${new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(amount)}`;
}

function formatNumber(value) {
    const amount = Number(value);
    if (Number.isNaN(amount)) return '-';

    return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 4 }).format(amount);
}

function displayValue(value) {
    if (value === null || value === undefined || value === '') return '-';
    return String(value);
}

function serviceKey(service) {
    return String(service?.service_id ?? service?.id ?? '');
}

function servicePrice(service) {
    return service?.original_price ?? service?.price;
}

function currencyLabel(currency) {
    return currency === 'dollar_us' ? 'USD' : 'IDR';
}

function profitLabel(defaults) {
    if (!defaults) return '-';

    return defaults.profit_type === 'persen' ? `${formatNumber(defaults.profit)}%` : formatPrice(defaults.profit);
}

function ProviderProfitInfo({ provider, className = '' }) {
    const defaults = useMemo(() => (provider ? providerDefaults(provider) : null), [provider]);

    if (!provider || !defaults) return null;

    return (
        <div className={cn('bg-muted/40 space-y-1 rounded-md border p-2 text-xs', className)}>
            <div className="flex items-center justify-between gap-2">
                <span className="text-muted-foreground">Provider</span>
                <span className="truncate font-medium">{provider.name ?? '-'}</span>
            </div>
            <div className="flex items-center justify-between gap-2">
                <span className="text-muted-foreground">Profit</span>
                <span className="font-medium">{profitLabel(defaults)}</span>
            </div>
            <div className="flex items-center justify-between gap-2">
                <span className="text-muted-foreground">Mata uang</span>
                <span className="font-medium">{currencyLabel(defaults.currency)}</span>
            </div>
            <div className="flex items-center justify-between gap-2">
                <span className="text-muted-foreground">Kurs</span>
                <span className="font-medium">{formatNumber(defaults.kurs)}</span>
            </div>
            <p className="text-muted-foreground pt-1">Profit mengikuti pengaturan provider.</p>
        </div>
    );
}

export default function FetchServiceSingle({ providers = [], categories = [] }) {
    const [providerId, setProviderId] = useState('');
    const [apiCategories, setApiCategories] = useState([]);
    const [categoriesLoading, setCategoriesLoading] = useState(false);
    const [category, setCategory] = useState('');

    const [services, setServices] = useState([]);
    const [servicesLoading, setServicesLoading] = useState(false);
    const [selectedIds, setSelectedIds] = useState(() => new Set());

    const [dialogOpen, setDialogOpen] = useState(false);
    const [dialogMode, setDialogMode] = useState('bulk');
    const [selectedService, setSelectedService] = useState(null);
    const [serviceCategoryId, setServiceCategoryId] = useState('');

    const [importing, setImporting] = useState(false);
    const [result, setResult] = useState(null);

    const selectedProvider = useMemo(
        () => providers.find((provider) => String(provider.id) === String(providerId)) ?? null,
        [providers, providerId],
    );

    const validServiceKeys = useMemo(
        () => new Set(services.map(serviceKey).filter(Boolean)),
        [services],
    );

    const rowSelection = useMemo(
        () =>
            Object.fromEntries(
                Array.from(selectedIds)
                    .filter((key) => validServiceKeys.has(key))
                    .map((key) => [String(key), true]),
            ),
        [selectedIds, validServiceKeys],
    );

    const handleRowSelectionChange = (selection) => {
        const nextIds = Object.keys(selection ?? {}).filter((key) => selection[key] && validServiceKeys.has(key));

        setSelectedIds(new Set(nextIds));
    };

    const loadCategories = async (apiId) => {
        setCategoriesLoading(true);
        setApiCategories([]);
        try {
            const response = await postJson('/admin/fetch-service/single/categories', { api_id: apiId });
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
        setCategory('');
        setApiCategories([]);
        setServices([]);
        setSelectedIds(new Set());
        setResult(null);

        if (nextId) {
            loadCategories(nextId);
        }
    };

    const handleCategoryChange = (nextCategory) => {
        setCategory(nextCategory);
        setServices([]);
        setSelectedIds(new Set());
        setResult(null);
    };

    const handleFetchServices = async () => {
        if (!providerId) {
            toast.error('Gagal!', { description: 'Pilih provider terlebih dahulu.' });
            return;
        }

        setServicesLoading(true);
        setServices([]);
        setSelectedIds(new Set());
        setResult(null);

        try {
            const response = await postJson('/admin/fetch-service/single/services', {
                api_id: providerId,
                category: category || '',
            });
            const data = response.data ?? {};

            if (data.status === 'success') {
                const list = Array.isArray(data.services) ? data.services : [];
                setServices(list);
                toast.success('Berhasil!', {
                    description: data.message ?? `${list.length} layanan berhasil diambil.`,
                });
            } else {
                toast.error('Gagal!', { description: typeof data.message === 'string' ? data.message : 'Gagal memuat layanan.' });
            }
        } catch (error) {
            toast.error('Gagal!', { description: extractError(error, 'Gagal mengambil layanan dari provider.') });
        } finally {
            setServicesLoading(false);
        }
    };

    const clearSelection = () => {
        setSelectedIds(new Set());
    };

    const openBulkDialog = () => {
        if (selectedIds.size === 0) {
            toast.error('Gagal!', { description: 'Pilih minimal satu layanan untuk ditambahkan.' });
            return;
        }

        setDialogMode('bulk');
        setSelectedService(null);
        setServiceCategoryId('');
        setDialogOpen(true);
    };

    const openSingleDialog = (service) => {
        setDialogMode('single');
        setSelectedService(service);
        setServiceCategoryId('');
        setDialogOpen(true);
    };

    const handleDialogOpenChange = (open) => {
        setDialogOpen(open);
        if (!open) {
            setSelectedService(null);
            setServiceCategoryId('');
        }
    };

    const handleImport = async () => {
        if (!providerId) {
            toast.error('Gagal!', { description: 'Pilih provider terlebih dahulu.' });
            return;
        }

        const ids = dialogMode === 'bulk' ? Array.from(selectedIds) : selectedService ? [serviceKey(selectedService)] : [];

        if (ids.length === 0) {
            toast.error('Gagal!', { description: 'Pilih minimal satu layanan untuk ditambahkan.' });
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
                service_ids: ids,
                service_category_id: serviceCategoryId,
            };

            const response = await postJson('/admin/fetch-service/single/import', payload);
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

                if (dialogMode === 'bulk') {
                    setSelectedIds(new Set());
                } else {
                    const importedKey = ids[0];
                    setSelectedIds((previous) => {
                        const next = new Set(previous);
                        next.delete(importedKey);
                        return next;
                    });
                }

                setDialogOpen(false);
                setSelectedService(null);
                setServiceCategoryId('');
            } else {
                toast.error('Gagal!', { description: typeof data.message === 'string' ? data.message : 'Gagal mengimport layanan.' });
            }
        } catch (error) {
            toast.error('Gagal!', { description: extractError(error, 'Gagal mengimport layanan.') });
        } finally {
            setImporting(false);
        }
    };

    const categoryEmptyText = categoriesLoading
        ? 'Memuat kategori...'
        : providerId
          ? '(provider tidak mengirim kategori)'
          : 'Pilih provider terlebih dahulu.';

    const columns = [
        {
            id: 'select',
            header: ({ table }) => (
                <Checkbox
                    checked={
                        table.getIsAllPageRowsSelected()
                            ? true
                            : table.getIsSomePageRowsSelected()
                              ? 'indeterminate'
                              : false
                    }
                    onCheckedChange={(checked) => table.toggleAllPageRowsSelected(Boolean(checked))}
                    disabled={services.length === 0}
                    aria-label="Pilih semua layanan di halaman ini"
                />
            ),
            cell: ({ row }) => (
                <Checkbox
                    checked={row.getIsSelected()}
                    onCheckedChange={(checked) => row.toggleSelected(Boolean(checked))}
                    aria-label={`Pilih layanan ${displayValue(row.original.name)}`}
                />
            ),
            enableSorting: false,
            enableHiding: false,
            width: '40px',
        },
        {
            id: 'service_id',
            accessorFn: (row) => serviceKey(row),
            headerName: 'ID Layanan',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID Layanan" />,
            cell: ({ row }) => <span className="font-mono text-xs">{displayValue(serviceKey(row.original))}</span>,
            width: '100px',
        },
        {
            id: 'name',
            accessorKey: 'name',
            headerName: 'Nama',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Nama" />,
            cell: ({ row }) => (
                <span className="block max-w-[320px] truncate" title={displayValue(row.original.name)}>
                    {displayValue(row.original.name)}
                </span>
            ),
        },
        {
            id: 'price',
            accessorFn: (row) => servicePrice(row),
            headerName: 'Harga',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Harga" />,
            cell: ({ row }) => formatPrice(servicePrice(row.original)),
            width: '140px',
        },
        {
            id: 'min',
            accessorKey: 'min',
            headerName: 'Min',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Min" />,
            cell: ({ row }) => displayValue(row.original.min),
            width: '80px',
        },
        {
            id: 'max',
            accessorKey: 'max',
            headerName: 'Max',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Max" />,
            cell: ({ row }) => displayValue(row.original.max),
            width: '80px',
        },
        {
            id: 'actions',
            headerName: 'Aksi',
            enableSorting: false,
            enableHiding: false,
            header: () => <div className="text-[13px]">Aksi</div>,
            cell: ({ row }) => (
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    className="h-7 text-xs"
                    onClick={() => openSingleDialog(row.original)}
                    disabled={importing}
                >
                    + Tambah
                </Button>
            ),
            width: '110px',
        },
    ];

    return (
        <AdminLayout title="Fetch Layanan Single" breadcrumbs={[{ label: 'Fetch Single', href: '/admin/fetch-service/single' }]}>
            <Head title="Fetch Layanan Single" />

            <div className="mx-auto grid w-full grid-cols-12 items-start gap-4">
                <div className="col-span-12">
                    <Button asChild variant="outline" size="sm">
                        <Link href="/admin/service">
                            <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                            Kembali
                        </Link>
                    </Button>
                </div>

                <div className="col-span-12 lg:col-span-3">
                    <Card>
                        <CardHeader className="pb-4">
                            <CardTitle className="text-base">Filter Layanan</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <div className="grid gap-2">
                                <Label htmlFor="single-provider" isRequired>
                                    Nama Provider
                                </Label>
                                <ProviderCombobox
                                    id="single-provider"
                                    providers={providers}
                                    value={providerId}
                                    onChange={handleProviderChange}
                                    placeholder="Pilih Provider..."
                                    disabled={servicesLoading || importing}
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="single-category" isRequired>
                                    Kategori
                                </Label>
                                <CategoryCombobox
                                    id="single-category"
                                    options={apiCategories}
                                    value={category}
                                    onChange={handleCategoryChange}
                                    allowAllLabel="Semua Kategori"
                                    placeholder={categoriesLoading ? 'Memuat kategori...' : 'Pilih kategori...'}
                                    emptyText={categoryEmptyText}
                                    disabled={!providerId || categoriesLoading || servicesLoading || importing}
                                />
                                {categoriesLoading && (
                                    <span className="text-muted-foreground flex items-center gap-1 text-xs">
                                        <Loader2 className="h-3 w-3 animate-spin" aria-hidden="true" /> Memuat kategori...
                                    </span>
                                )}
                            </div>

                            {selectedProvider && <ProviderProfitInfo provider={selectedProvider} />}

                            <Button type="button" className="w-full" onClick={handleFetchServices} disabled={servicesLoading || importing}>
                                {servicesLoading ? (
                                    <>
                                        <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                                        Mengambil...
                                    </>
                                ) : (
                                    'Ambil Layanan'
                                )}
                            </Button>
                        </CardContent>
                    </Card>
                </div>

                <div className="col-span-12 lg:col-span-9">
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 py-3">
                            <CardTitle className="text-base">Hasil</CardTitle>
                            {services.length > 0 && (
                                <span className="text-muted-foreground text-xs">{services.length} layanan</span>
                            )}
                        </CardHeader>
                        <CardContent className="p-0">
                            {services.length < 1 ? (
                                <div className="text-muted-foreground p-8 text-center">Belum ada data layanan.</div>
                            ) : (
                                <div className="flex h-full flex-col">
                                    {selectedIds.size > 0 && (
                                        <div className="bg-primary/5 flex flex-wrap items-center justify-between gap-2 border-b px-3 py-2 text-sm">
                                            <span className="text-muted-foreground">{selectedIds.size} layanan dipilih</span>
                                            <div className="flex gap-2">
                                                <Button type="button" size="sm" onClick={openBulkDialog}>
                                                    Tambah Terpilih ({selectedIds.size})
                                                </Button>
                                                <Button type="button" size="sm" variant="outline" onClick={clearSelection}>
                                                    Batal pilih
                                                </Button>
                                            </div>
                                        </div>
                                    )}

                                    {result && (
                                        <div className="p-3">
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
                                        </div>
                                    )}

                                    <div className="p-3">
                                        <DataTable
                                            columns={columns}
                                            data={services}
                                            card={false}
                                            storageKey="table_fetch_service_single_services"
                                            emptyText="Belum ada data layanan."
                                            showFilterToggle={false}
                                            defaultPageSize={50}
                                            pageSizeOptions={PAGE_SIZE_OPTIONS}
                                            rowSelection={rowSelection}
                                            onRowSelectionChange={handleRowSelectionChange}
                                            getRowId={(row, index) => serviceKey(row) || `__row-${index}`}
                                        />
                                    </div>
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </div>
            </div>

            <Dialog open={dialogOpen} onOpenChange={handleDialogOpenChange}>
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>{dialogMode === 'bulk' ? `Tambah ${selectedIds.size} Layanan` : 'Tambah Layanan'}</DialogTitle>
                        <DialogDescription>
                            {dialogMode === 'bulk' ? (
                                <>
                                    Tambahkan {selectedIds.size} layanan terpilih ke kategori lokal. Harga &amp; profit mengikuti
                                    data API provider.
                                </>
                            ) : (
                                <>
                                    Tambah layanan dari provider {selectedProvider?.name || '-'} (ID API:{' '}
                                    {displayValue(serviceKey(selectedService))}).
                                </>
                            )}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="space-y-4">
                        <div className="grid gap-2">
                            <Label htmlFor="single-local-category" isRequired>
                                Kategori Lokal
                            </Label>
                            <CategoryCombobox
                                id="single-local-category"
                                options={categories}
                                value={serviceCategoryId}
                                onChange={setServiceCategoryId}
                                placeholder="Pilih kategori lokal..."
                                disabled={importing}
                            />
                        </div>

                        {selectedProvider && <ProviderProfitInfo provider={selectedProvider} />}

                        {dialogMode === 'bulk' ? (
                            <div className="grid gap-2">
                                <Label>Layanan Terpilih</Label>
                                <div className="rounded-md border p-2 text-sm">
                                    <span className="font-medium">{selectedIds.size} layanan</span>{' '}
                                    <span className="text-muted-foreground">akan ditambahkan ke kategori lokal di atas.</span>
                                </div>
                            </div>
                        ) : (
                            <div className="grid gap-2">
                                <Label>Layanan Terpilih</Label>
                                <div className="rounded-md border p-2 text-sm">
                                    <div className="font-medium" title={displayValue(selectedService?.name)}>
                                        {displayValue(selectedService?.name)}
                                    </div>
                                    <div className="mt-1 flex flex-wrap items-center justify-between gap-2 text-xs">
                                        <span className="text-muted-foreground font-mono">
                                            ID: {displayValue(serviceKey(selectedService))}
                                        </span>
                                        <span className="font-semibold">{formatPrice(servicePrice(selectedService))}</span>
                                    </div>
                                </div>
                            </div>
                        )}
                    </div>

                    <DialogFooter className="mt-4">
                        <Button type="button" variant="outline" onClick={() => handleDialogOpenChange(false)} disabled={importing}>
                            Batal
                        </Button>
                        <Button type="button" onClick={handleImport} disabled={importing}>
                            {importing ? (
                                <>
                                    <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                                    Mengimport...
                                </>
                            ) : dialogMode === 'bulk' ? (
                                `Tambah ${selectedIds.size} Layanan`
                            ) : (
                                'Simpan'
                            )}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AdminLayout>
    );
}
