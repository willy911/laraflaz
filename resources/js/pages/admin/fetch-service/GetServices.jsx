import { Head, Link } from '@inertiajs/react';
import axios from 'axios';
import { ArrowLeft, Loader2, RefreshCw } from 'lucide-react';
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
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';

const NEW_CATEGORY_LABEL = '— Buat Kategori Baru —';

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
    if (value === null || value === undefined || value === '') return '-';
    const amount = Number(value);
    if (Number.isNaN(amount)) return String(value);

    return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(amount);
}

function formatPrice(value) {
    if (value === null || value === undefined || value === '') return '-';
    const amount = Number(value);
    if (Number.isNaN(amount)) return String(value);

    return `Rp ${formatNumber(amount)}`;
}

function displayValue(value) {
    if (value === null || value === undefined || value === '') return '-';
    if (typeof value === 'object') return JSON.stringify(value);
    return String(value);
}

function categoryName(category) {
    if (category && typeof category === 'object') {
        return String(category.name ?? category.label ?? JSON.stringify(category));
    }
    return String(category ?? '');
}

function isTrueFlag(value) {
    return value === true || value === 1 || value === '1' || value === 'true';
}

function providerProfitLabel(provider) {
    if (!provider) return '-';
    const defaults = providerDefaults(provider);
    return defaults.profit_type === 'persen' ? `${formatNumber(defaults.profit)}%` : formatPrice(defaults.profit);
}

function providerCurrencyLabel(provider) {
    const defaults = providerDefaults(provider);
    return defaults.currency === 'dollar_us' ? 'USD (Dollar US)' : 'IDR (Rupiah)';
}

function providerKursLabel(provider) {
    const defaults = providerDefaults(provider);
    return defaults.currency === 'dollar_us' ? formatNumber(defaults.kurs) : '1';
}

export default function FetchServiceGetServices({ providers = [], categories = [] }) {
    const [step, setStep] = useState(1);

    const [providerId, setProviderId] = useState('');
    const [selectedProvider, setSelectedProvider] = useState(null);

    const [fetching, setFetching] = useState(false);
    const [services, setServices] = useState([]);
    const [providerCategories, setProviderCategories] = useState([]);
    const [mappings, setMappings] = useState({});

    const [importing, setImporting] = useState(false);
    const [result, setResult] = useState(null);

    const getMapping = (name) =>
        mappings[name] || {
            import: true,
            service_category_id: '',
            new_category_name: name,
        };

    const selectedCategoryNames = useMemo(
        () =>
            providerCategories
                .map((category) => String(category?.name ?? ''))
                .filter((name) => {
                    if (!name) return false;
                    const mapping = mappings[name];
                    return mapping ? !!mapping.import : true;
                }),
        [providerCategories, mappings],
    );

    const selectedServices = useMemo(
        () => services.filter((service) => selectedCategoryNames.includes(categoryName(service.category))),
        [services, selectedCategoryNames],
    );

    const selectedServiceCount = selectedServices.length;

    const groupedServices = useMemo(() => {
        const localCategoryName = (id) => {
            const found = (categories || []).find(
                (category) => String(category?.id ?? category?.value ?? '') === String(id),
            );
            return found ? String(found.name ?? found.label ?? id) : 'Kategori tidak ditemukan';
        };

        const groups = new Map();

        selectedServices.forEach((service) => {
            const apiCategory = categoryName(service.category);
            const mapping = mappings[apiCategory] || {
                import: true,
                service_category_id: '',
                new_category_name: apiCategory,
            };

            let groupName;
            if (mapping.service_category_id) {
                groupName = localCategoryName(mapping.service_category_id);
            } else {
                const newName = String(mapping.new_category_name ?? '').trim() || apiCategory;
                groupName = `${newName} (Baru)`;
            }

            if (!groups.has(groupName)) {
                groups.set(groupName, []);
            }
            groups.get(groupName).push({ service, apiCategory });
        });

        return Array.from(groups.entries()).map(([name, items]) => ({ name, items }));
    }, [selectedServices, mappings, categories]);

    const allImportChecked =
        providerCategories.length > 0 &&
        providerCategories.every((category) => {
            const name = String(category?.name ?? '');
            if (!name) return false;
            const mapping = mappings[name];
            return mapping ? !!mapping.import : true;
        });

    const categoryRowSelection = useMemo(
        () =>
            Object.fromEntries(
                providerCategories
                    .map((category, index) => {
                        const name = String(category?.name ?? '');
                        const key = name || `cat-${index}`;
                        const mapping = mappings[name];
                        const checked = mapping ? !!mapping.import : true;

                        return [key, checked];
                    })
                    .filter(([, checked]) => checked),
            ),
        [providerCategories, mappings],
    );

    const flatServiceRows = useMemo(() => {
        const rows = [];

        groupedServices.forEach((group, groupIndex) => {
            rows.push({
                __rowType: 'group',
                __rowId: `group-${groupIndex}-${group.name}`,
                groupName: group.name,
            });

            group.items.forEach(({ service, apiCategory }, index) => {
                rows.push({
                    __rowType: 'service',
                    __rowId: `srv-${groupIndex}-${apiCategory}-${service.service_id ?? index}-${index}`,
                    service,
                    apiCategory,
                });
            });
        });

        return rows;
    }, [groupedServices]);

    const handleProviderChange = (nextId, provider) => {
        setProviderId(nextId);
        setSelectedProvider(provider ?? null);
        setServices([]);
        setProviderCategories([]);
        setMappings({});
        setResult(null);
        setStep(1);
    };

    const handleFetch = async () => {
        if (!providerId) {
            toast.error('Gagal!', { description: 'Pilih provider terlebih dahulu.' });
            return;
        }

        setFetching(true);
        setServices([]);
        setProviderCategories([]);
        setMappings({});
        setResult(null);

        try {
            const response = await postJson('/admin/fetch-service/get-services/fetch', { api_id: providerId });
            const data = response.data ?? {};

            if (data.status === 'success') {
                const fetchedServices = Array.isArray(data.services) ? data.services : [];
                const rawCategories = Array.isArray(data.provider_categories) ? data.provider_categories : [];

                const fetchedCategories = rawCategories
                    .map((category) => {
                        const isObject = category && typeof category === 'object';
                        const name = isObject
                            ? String(category.name ?? category.label ?? '')
                            : String(category ?? '');
                        if (!name) return null;

                        return {
                            ...(isObject ? category : {}),
                            name,
                        };
                    })
                    .filter(Boolean);

                setServices(fetchedServices);
                setProviderCategories(fetchedCategories);

                const initialMappings = {};
                fetchedCategories.forEach((category) => {
                    initialMappings[category.name] = {
                        import: true,
                        service_category_id: '',
                        new_category_name: category.name,
                    };
                });
                setMappings(initialMappings);

                toast.success('Berhasil!', {
                    description:
                        data.message ??
                        `${fetchedServices.length} layanan dari ${fetchedCategories.length} kategori berhasil diambil.`,
                });

                setStep(2);
            } else {
                toast.error('Gagal!', {
                    description: typeof data.message === 'string' ? data.message : 'Gagal mengambil layanan.',
                });
            }
        } catch (error) {
            toast.error('Gagal!', { description: extractError(error, 'Gagal mengambil layanan dari provider.') });
        } finally {
            setFetching(false);
        }
    };

    const updateMapping = (name, patch) => {
        setMappings((previous) => {
            const current = previous[name] || {
                import: true,
                service_category_id: '',
                new_category_name: name,
            };
            return {
                ...previous,
                [name]: { ...current, ...patch },
            };
        });
    };

    const toggleAllImport = () => {
        const nextValue = !allImportChecked;
        setMappings((previous) => {
            const next = { ...previous };
            providerCategories.forEach((category) => {
                const name = String(category?.name ?? '');
                if (!name) return;
                const current = previous[name] || {
                    import: true,
                    service_category_id: '',
                    new_category_name: name,
                };
                next[name] = { ...current, import: nextValue };
            });
            return next;
        });
    };

    const handleCategorySelectionChange = (selection) => {
        setMappings((previous) => {
            const next = { ...previous };

            providerCategories.forEach((category) => {
                const name = String(category?.name ?? '');
                if (!name) return;

                const current = previous[name] || {
                    import: true,
                    service_category_id: '',
                    new_category_name: name,
                };

                next[name] = { ...current, import: Boolean(selection?.[name]) };
            });

            return next;
        });
    };

    const processToStep3 = () => {
        if (selectedCategoryNames.length < 1) {
            toast.error('Gagal!', { description: 'Pilih minimal 1 kategori.' });
            return;
        }

        for (const name of selectedCategoryNames) {
            const mapping = getMapping(name);
            if (!mapping.service_category_id && !String(mapping.new_category_name ?? '').trim()) {
                toast.error('Gagal!', {
                    description: `Tentukan kategori lokal atau nama kategori baru untuk "${name}".`,
                });
                return;
            }
        }

        setStep(3);
    };

    const handleImport = async () => {
        if (!providerId) {
            toast.error('Gagal!', { description: 'Pilih provider terlebih dahulu.' });
            return;
        }
        if (providerCategories.length === 0) {
            toast.error('Gagal!', { description: 'Ambil layanan terlebih dahulu.' });
            return;
        }

        const rowsToImport = providerCategories.filter((category) => {
            const name = String(category?.name ?? '');
            return name && getMapping(name).import;
        });

        if (rowsToImport.length === 0) {
            toast.error('Gagal!', { description: 'Pilih minimal satu kategori untuk diimport.' });
            return;
        }

        for (const category of rowsToImport) {
            const name = String(category?.name ?? '');
            const mapping = getMapping(name);
            if (!mapping.service_category_id && !String(mapping.new_category_name ?? '').trim()) {
                toast.error('Gagal!', {
                    description: `Tentukan kategori lokal atau nama kategori baru untuk "${name}".`,
                });
                return;
            }
        }

        setImporting(true);
        setResult(null);

        try {
            const payloadMappings = rowsToImport.map((category) => {
                const name = String(category?.name ?? '');
                const mapping = getMapping(name);
                const row = { api_category: name, import: true };

                if (mapping.service_category_id) {
                    const numericId = Number(mapping.service_category_id);
                    row.service_category_id = Number.isNaN(numericId) ? mapping.service_category_id : numericId;
                } else {
                    row.new_category_name = String(mapping.new_category_name ?? '').trim() || name;
                }

                return row;
            });

            const response = await postJson('/admin/fetch-service/get-services/import', {
                api_id: providerId,
                mappings: payloadMappings,
            });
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
                setStep(1);
            } else {
                toast.error('Gagal!', {
                    description: typeof data.message === 'string' ? data.message : 'Gagal mengimport layanan.',
                });
            }
        } catch (error) {
            toast.error('Gagal!', { description: extractError(error, 'Gagal mengimport layanan.') });
        } finally {
            setImporting(false);
        }
    };

    const categoryColumns = [
        {
            id: 'select',
            header: () => (
                <Checkbox
                    checked={allImportChecked}
                    onCheckedChange={() => toggleAllImport()}
                    disabled={importing || providerCategories.length === 0}
                    aria-label="Pilih semua kategori"
                />
            ),
            cell: ({ row }) => {
                const name = String(row.original?.name ?? '');

                return (
                    <Checkbox
                        checked={row.getIsSelected()}
                        onCheckedChange={(checked) => row.toggleSelected(Boolean(checked))}
                        disabled={importing}
                        aria-label={`Import kategori ${name}`}
                    />
                );
            },
            enableSorting: false,
            enableHiding: false,
            width: '40px',
        },
        {
            id: 'name',
            accessorFn: (row) => String(row?.name ?? ''),
            headerName: 'Kategori API',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Kategori API" />,
            cell: ({ row }) => {
                const category = row.original;
                const name = String(category?.name ?? '');
                const count = category?.count;

                return (
                    <div>
                        <div className="text-sm font-medium text-foreground">{displayValue(name)}</div>
                        {count !== undefined && count !== null && (
                            <div className="text-xs text-muted-foreground">{displayValue(count)} layanan</div>
                        )}
                    </div>
                );
            },
        },
        {
            id: 'target',
            headerName: 'Kategori Tujuan (Lokal)',
            enableSorting: false,
            enableHiding: false,
            header: () => <div className="text-[13px]">Kategori Tujuan (Lokal)</div>,
            cell: ({ row }) => {
                const name = String(row.original?.name ?? '');
                const mapping = getMapping(name);

                return (
                    <div className="grid min-w-72 gap-2">
                        <CategoryCombobox
                            options={categories}
                            value={mapping.service_category_id}
                            onChange={(nextValue) =>
                                updateMapping(name, {
                                    service_category_id: nextValue,
                                })
                            }
                            allowAllLabel={NEW_CATEGORY_LABEL}
                            placeholder="Pilih kategori lokal..."
                            emptyText="Kategori lokal tidak ditemukan."
                            disabled={importing || !mapping.import}
                        />
                        {!mapping.service_category_id && (
                            <Input
                                value={mapping.new_category_name}
                                onChange={(event) =>
                                    updateMapping(name, {
                                        new_category_name: event.target.value,
                                    })
                                }
                                placeholder="Nama kategori baru..."
                                aria-label={`Nama kategori baru untuk ${name}`}
                                disabled={importing || !mapping.import}
                            />
                        )}
                    </div>
                );
            },
        },
    ];

    const groupRowCellClass = '-m-2 border-y border-green-200 bg-green-50 px-2 py-2 text-xs';

    const serviceColumns = [
        {
            id: 'service',
            headerName: 'Layanan',
            enableSorting: false,
            header: () => <div className="text-[13px]">Layanan</div>,
            cell: ({ row }) => {
                const entry = row.original;

                if (entry.__rowType === 'group') {
                    return (
                        <div className={`${groupRowCellClass} font-bold uppercase text-green-800`}>
                            Kategori Lokal: {entry.groupName}
                        </div>
                    );
                }

                const service = entry.service;

                return (
                    <div className="whitespace-normal py-1">
                        <div className="text-sm font-bold">{displayValue(service.name)}</div>
                        <div
                            className="line-clamp-3 text-xs text-muted-foreground"
                            title={displayValue(service.description)}
                        >
                            {displayValue(service.description)}
                        </div>
                        <div className="mt-1 font-mono text-[10px] text-muted-foreground">
                            ID: {displayValue(service.service_id)}
                        </div>
                    </div>
                );
            },
        },
        {
            id: 'api_category',
            headerName: 'Kategori API',
            enableSorting: false,
            header: () => <div className="text-[13px]">Kategori API</div>,
            width: '140px',
            cell: ({ row }) => {
                if (row.original.__rowType === 'group') {
                    return <div className={groupRowCellClass}>&nbsp;</div>;
                }

                return (
                    <div className="whitespace-normal py-1 text-xs">
                        {displayValue(row.original.apiCategory)}
                    </div>
                );
            },
        },
        {
            id: 'min_max',
            headerName: 'Min / Max',
            enableSorting: false,
            header: () => <div className="text-[13px]">Min / Max</div>,
            width: '100px',
            cell: ({ row }) => {
                if (row.original.__rowType === 'group') {
                    return <div className={groupRowCellClass}>&nbsp;</div>;
                }

                const service = row.original.service;

                return (
                    <div className="py-1 text-xs">
                        {displayValue(service.min)} / {displayValue(service.max)}
                    </div>
                );
            },
        },
        {
            id: 'price',
            headerName: 'Harga',
            enableSorting: false,
            header: () => <div className="text-[13px]">Harga</div>,
            width: '200px',
            cell: ({ row }) => {
                if (row.original.__rowType === 'group') {
                    return <div className={groupRowCellClass}>&nbsp;</div>;
                }

                const service = row.original.service;

                return (
                    <div className="whitespace-normal py-1">
                        <div className="text-sm font-semibold">{formatPrice(service.price)}</div>
                        <div className="mt-1 text-xs text-muted-foreground">
                            Base: {formatPrice(service.base_price)} • Profit: {formatPrice(service.profit_amount)}
                        </div>
                    </div>
                );
            },
        },
        {
            id: 'options',
            headerName: 'Opsi',
            enableSorting: false,
            header: () => <div className="text-[13px]">Opsi</div>,
            width: '120px',
            cell: ({ row }) => {
                if (row.original.__rowType === 'group') {
                    return <div className={groupRowCellClass}>&nbsp;</div>;
                }

                const service = row.original.service;

                return (
                    <div className="flex flex-col items-start gap-1 py-1">
                        <Badge variant={isTrueFlag(service.is_refill) ? 'green' : 'outline'}>Refill</Badge>
                        <Badge variant={isTrueFlag(service.is_cancel) ? 'green' : 'outline'}>Cancel</Badge>
                    </div>
                );
            },
        },
    ];

    return (
        <AdminLayout
            title="Fetch Layanan Get Services"
            breadcrumbs={[{ label: 'Fetch Get Services', href: '/admin/fetch-service/get-services' }]}
        >
            <Head title="Fetch Layanan Get Services" />

            <div className="mx-auto grid w-full grid-cols-12 items-start gap-4">
                <div className="col-span-12 flex flex-wrap items-center gap-4">
                    <Button asChild variant="outline" size="sm">
                        <Link href="/admin/service">
                            <ArrowLeft className="size-4" aria-hidden="true" />
                            Kembali
                        </Link>
                    </Button>
                    <div className="flex flex-wrap gap-2">
                        <Badge variant={step >= 1 ? 'default' : 'outline'}>1: Ambil</Badge>
                        <Badge variant={step >= 2 ? 'default' : 'outline'}>2: Kategori</Badge>
                        <Badge variant={step >= 3 ? 'default' : 'outline'}>3: Layanan &amp; Import</Badge>
                    </div>
                </div>

                {/* Step 1: Ambil layanan */}
                {step === 1 && (
                    <div className="col-span-12 lg:col-span-6">
                        <Card>
                            <CardHeader>
                                <CardTitle className="text-base">Langkah 1: Ambil Layanan dari API Provider</CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-4">
                                <div className="grid gap-2">
                                    <Label htmlFor="getservices-provider" isRequired>
                                        Provider
                                    </Label>
                                    <ProviderCombobox
                                        id="getservices-provider"
                                        providers={providers}
                                        value={providerId}
                                        onChange={handleProviderChange}
                                        disabled={fetching || importing}
                                    />
                                </div>

                                {selectedProvider && (
                                    <div className="space-y-2 rounded-md border bg-muted/30 p-3 text-sm">
                                        <div className="flex items-start justify-between gap-3">
                                            <span className="text-muted-foreground">Nama Provider</span>
                                            <span className="text-right font-medium text-foreground">
                                                {displayValue(selectedProvider.name)}
                                            </span>
                                        </div>
                                        <div className="flex items-center justify-between gap-3">
                                            <span className="text-muted-foreground">Profit Provider</span>
                                            <span className="font-medium text-foreground">
                                                {providerProfitLabel(selectedProvider)}
                                            </span>
                                        </div>
                                        <div className="flex items-center justify-between gap-3">
                                            <span className="text-muted-foreground">Mata Uang</span>
                                            <span className="font-medium text-foreground">
                                                {providerCurrencyLabel(selectedProvider)}
                                            </span>
                                        </div>
                                        <div className="flex items-center justify-between gap-3">
                                            <span className="text-muted-foreground">Kurs</span>
                                            <span className="font-medium text-foreground">
                                                {providerKursLabel(selectedProvider)}
                                            </span>
                                        </div>
                                        <p className="text-xs text-muted-foreground">
                                            Profit, mata uang, dan kurs mengikuti pengaturan provider dan dipakai otomatis
                                            saat import.
                                        </p>
                                    </div>
                                )}

                                <Button
                                    type="button"
                                    className="w-full"
                                    disabled={!providerId || fetching || importing}
                                    onClick={handleFetch}
                                >
                                    {fetching ? (
                                        <>
                                            <Loader2 className="size-4 animate-spin" aria-hidden="true" />
                                            Mengambil...
                                        </>
                                    ) : (
                                        <>
                                            <RefreshCw className="size-4" aria-hidden="true" />
                                            Ambil Layanan
                                        </>
                                    )}
                                </Button>

                                {result && (
                                    <Alert className="mt-4 border-emerald-500/50 bg-emerald-500/10 text-emerald-700">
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
                )}

                {/* Step 2: Pilih & mapping kategori */}
                {step === 2 && (
                    <div className="col-span-12 lg:col-span-8">
                        <Card>
                            <CardHeader>
                                <CardTitle className="text-base">Langkah 2: Pilih &amp; Mapping Kategori API</CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-4">
                                <Alert className="border-primary/20 bg-primary/10 text-primary">
                                    <AlertDescription className="text-primary/90">
                                        Pilih kategori yang ingin diambil, dan tentukan akan dimasukkan ke kategori lokal mana
                                        (pilih Buat Kategori Baru untuk otomatis). Ditemukan {providerCategories.length}{' '}
                                        kategori API.
                                    </AlertDescription>
                                </Alert>

                                <DataTable
                                    columns={categoryColumns}
                                    data={providerCategories}
                                    card={false}
                                    storageKey="table_fetch_service_get_services_categories"
                                    emptyText="Tidak ada kategori layanan dari provider."
                                    showFilterToggle={false}
                                    rowSelection={categoryRowSelection}
                                    onRowSelectionChange={handleCategorySelectionChange}
                                    getRowId={(row, index) => String(row?.name ?? '') || `cat-${index}`}
                                />

                                <div className="flex justify-end gap-2">
                                    <Button variant="outline" onClick={() => setStep(1)}>
                                        Kembali
                                    </Button>
                                    <Button onClick={processToStep3}>Lanjut ke Layanan</Button>
                                </div>
                            </CardContent>
                        </Card>
                    </div>
                )}

                {/* Step 3: Pratinjau layanan & import */}
                {step === 3 && (
                    <div className="col-span-12">
                        <Card>
                            <CardHeader className="flex flex-row items-center justify-between space-y-0 border-b pb-2">
                                <CardTitle className="text-base">Langkah 3: Proses Layanan</CardTitle>
                                <span className="mr-4 text-sm font-medium text-muted-foreground">
                                    Terpilih: {selectedServiceCount} layanan
                                </span>
                            </CardHeader>
                            <CardContent className="p-0">
                                <div className="max-h-[75vh] overflow-auto p-3">
                                    <DataTable
                                        columns={serviceColumns}
                                        data={flatServiceRows}
                                        card={false}
                                        storageKey="table_fetch_service_get_services_preview"
                                        emptyText="Belum ada layanan dari kategori yang dipilih."
                                        showToolbar={false}
                                        showFilterCard={false}
                                        getRowId={(row, index) => row?.__rowId ?? String(index)}
                                        defaultPageSize={1000}
                                        pageSizeOptions={[25, 50, 100, 250, 500, 1000]}
                                    />
                                </div>
                                <div className="flex justify-end gap-2 border-t bg-muted/20 p-4">
                                    <Button variant="outline" onClick={() => setStep(2)}>
                                        Kembali
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="default"
                                        className="min-w-[150px]"
                                        onClick={handleImport}
                                        disabled={importing || selectedServiceCount === 0}
                                    >
                                        {importing ? (
                                            <>
                                                <Loader2 className="size-4 animate-spin" aria-hidden="true" />
                                                Menyimpan...
                                            </>
                                        ) : (
                                            'Simpan Layanan'
                                        )}
                                    </Button>
                                </div>
                            </CardContent>
                        </Card>
                    </div>
                )}
            </div>
        </AdminLayout>
    );
}
