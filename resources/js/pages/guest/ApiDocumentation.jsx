import { Head, usePage } from '@inertiajs/react';
import {
    BookOpen,
    CheckCircle2,
    Copy,
    Info,
    List,
    RefreshCw,
    RotateCcw,
    ShoppingCart,
    Tags,
    User,
    Wallet,
    XCircle,
} from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { DataTable } from '../../components/datatable/data-table.jsx';
import BreadcrumbJsonLd from '../../components/seo/BreadcrumbJsonLd.jsx';
import { Alert, AlertDescription } from '../../components/ui/alert.jsx';
import { Button } from '../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card.jsx';
import { Input } from '../../components/ui/input.jsx';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '../../components/ui/tabs.jsx';
import { cn } from '../../lib/utils.js';
import GuestLayout from '../../Layouts/GuestLayout.jsx';
import UserLayout from '../../Layouts/UserLayout.jsx';

const SECRET_PARAM = ['secret_key', 'SECRET KEY Anda.'];
const API_KEY_PARAM = ['api_key', 'API KEY Anda.'];

const ENDPOINTS_V1 = [
    {
        title: 'Profil',
        path: '/api/profile',
        params: [SECRET_PARAM, API_KEY_PARAM],
        success: `{
    "status": true,
    "data": {
        "username": "username_anda",
        "full_name": "Nama Anda",
        "balance": 100900
    }
}`,
        failure: `{
    "status": false,
    "data": "Api key salah"
}`,
    },
    {
        title: 'Layanan',
        path: '/api/services',
        params: [SECRET_PARAM, API_KEY_PARAM],
        success: `{
    "status": true,
    "data": [
        {
            "id": "1",
            "category": "Instagram Followers",
            "name": "Instagram Followers S1",
            "type": "Default",
            "price": "10000",
            "min": "100",
            "max": "10000",
            "description": "Super Fast, Input Username",
            "refill": "true",
            "status": "true"
        }
    ]
}`,
        failure: `{
    "status": false,
    "data": "Api key salah"
}`,
    },
    {
        title: 'Pemesanan',
        path: '/api/order',
        params: [
            SECRET_PARAM,
            API_KEY_PARAM,
            ['service', 'ID Layanan, lihat Daftar Layanan.'],
            ['target', 'Target pesanan sesuai kebutuhan (username/url/id).'],
            ['quantity', 'Jumlah pesan.'],
            ['comments', 'Komentar, kosongkan jika tidak diperlukan.'],
            ['username', 'Link/username, kosongkan jika tidak diperlukan.'],
        ],
        success: `{
    "status": true,
    "data": {
        "id": 1107,
        "price": 10900
    }
}`,
        failure: `{
    "status": false,
    "data": "Api key salah"
}`,
    },
    {
        title: 'Status Pesanan',
        path: '/api/status',
        params: [SECRET_PARAM, API_KEY_PARAM, ['id', 'ID Pesanan.']],
        notes: 'Status yang mungkin: Pending, Processing, In Progress, Partial, Error, Success.',
        success: `{
    "status": true,
    "data": {
        "status": "Success",
        "start_count": 10900,
        "remains": 0
    }
}`,
        failure: `{
    "status": false,
    "data": "Api key salah"
}`,
    },
    {
        title: 'Refill',
        path: '/api/refill',
        params: [SECRET_PARAM, API_KEY_PARAM, ['id', 'ID Pesanan.']],
        success: `{
    "status": true,
    "data": {
        "refill_id": "10900",
        "order_id": "21451"
    }
}`,
        failure: `{
    "status": false,
    "data": "Api key salah"
}`,
    },
    {
        title: 'Status Refill',
        path: '/api/status_refill',
        params: [SECRET_PARAM, API_KEY_PARAM, ['id', 'ID Refill.']],
        notes: 'Status yang mungkin: Pending, Processing, Error, Completed.',
        success: `{
    "status": true,
    "data": {
        "status": "Completed"
    }
}`,
        failure: `{
    "status": false,
    "data": "API Key salah"
}`,
    },
    {
        title: 'Cancel',
        path: '/api/cancel',
        params: [SECRET_PARAM, API_KEY_PARAM, ['id', 'ID Pesanan.']],
        success: `{
    "status": true,
    "data": {
        "cancel_id": "10900",
        "order_id": "21451"
    }
}`,
        failure: `{
    "status": false,
    "data": "API Key salah"
}`,
    },
    {
        title: 'Deposit',
        path: '/api/deposit',
        params: [
            SECRET_PARAM,
            API_KEY_PARAM,
            ['method', 'ID metode deposit dari /api/deposit_methods (wajib).'],
            ['amount', 'Jumlah deposit (wajib).'],
            ['phone_number', 'Nomor telepon (opsional).'],
        ],
        notes: 'Hanya boleh 1 deposit berstatus Pending per user. Jumlah deposit minimal sesuai min_deposit metode yang dipilih. Metode bertipe direct tidak dapat digunakan lewat API.',
        success: `{
    "status": true,
    "data": {
        "id": 123,
        "deposit_method_id": "1",
        "method": "QRIS",
        "amount": 10123,
        "balance": 10123,
        "status": "Pending",
        "reference": null,
        "invoice_url": "URL invoice",
        "destination": "Satu QR untuk semua pembayaran",
        "created_at": "2026-01-01 10:00:00"
    }
}`,
        failure: `{
    "status": false,
    "data": "Secret key atau API Key salah"
}`,
    },
    {
        title: 'Metode Deposit',
        path: '/api/deposit_methods',
        params: [SECRET_PARAM, API_KEY_PARAM],
        notes: 'Metode deposit bertipe direct tidak ditampilkan dan tidak bisa digunakan lewat API.',
        success: `{
    "status": true,
    "data": [
        {
            "id": 1,
            "name": "QRIS",
            "category": "qris",
            "description": "Satu QR untuk semua pembayaran",
            "min_deposit": 10000
        }
    ]
}`,
        failure: `{
    "status": false,
    "data": "Secret key atau API Key salah"
}`,
    },
    {
        title: 'Status Deposit',
        path: '/api/deposit_status',
        params: [SECRET_PARAM, API_KEY_PARAM, ['id', 'ID deposit dari /api/deposit.']],
        notes: 'Status yang mungkin: Pending, Success, Canceled.',
        success: `{
    "status": true,
    "data": {
        "id": "123",
        "method": "QRIS",
        "amount": "10123",
        "balance": "10123",
        "status": "Pending",
        "reference": "FP-20260101100000",
        "created_at": "2026-01-01 10:00:00",
        "updated_at": "2026-01-01 10:00:00"
    }
}`,
        failure: `{
    "status": false,
    "data": "Deposit tidak ditemukan"
}`,
    },
];

const KEY_V2 = ['key', 'API KEY Anda.'];

const ENDPOINTS_V2 = [
    {
        title: 'Balance',
        action: 'balance',
        params: [KEY_V2, ['action', 'balance']],
        success: `{
    "balance": 100842,
    "currency": "IDR"
}`,
    },
    {
        title: 'Layanan',
        action: 'services',
        params: [KEY_V2, ['action', 'services']],
        success: `[
    {
        "service": "1",
        "category": "Instagram Followers",
        "type": "Default",
        "name": "Instagram Followers S1",
        "rate": "10000",
        "min": "100",
        "max": "10000",
        "description": "Super Fast, Input Username",
        "refill": true,
        "cancel": false,
        "status": "1",
        "currency": "IDR"
    }
]`,
    },
    {
        title: 'Pemesanan',
        action: 'add',
        params: [
            KEY_V2,
            ['action', 'add'],
            ['service', 'ID Layanan, lihat Daftar Layanan.'],
            ['link', 'Target pesanan sesuai kebutuhan (username/url/id).'],
            ['quantity', 'Jumlah pesan.'],
            ['comments (opsional)', 'Daftar komentar untuk layanan komentar.'],
            ['usernames (opsional)', 'Daftar username untuk layanan mentions.'],
            ['hashtags (opsional)', 'Daftar hashtag untuk Mentions with Hashtags.'],
            ['username (opsional)', 'Username target (Comment Likes / Subscriptions).'],
        ],
        success: `{
    "order": 23501
}`,
    },
    {
        title: 'Status Pesanan',
        action: 'status',
        params: [
            KEY_V2,
            ['action', 'status'],
            ['order', 'ID Pesanan (tunggal).'],
            ['orders', 'Multi ID pesanan dipisahkan koma, maksimal 100 ID.'],
        ],
        notes: 'Status yang mungkin: Pending, Processing, In Progress, Partial, Error, Completed.',
        success: `{
    "charge": "10900",
    "start_count": "10900",
    "status": "Completed",
    "remains": "0",
    "currency": "IDR"
}`,
    },
    {
        title: 'Refill',
        action: 'refill',
        params: [
            KEY_V2,
            ['action', 'refill'],
            ['order', 'ID Pesanan (tunggal).'],
            ['orders', 'Multi ID pesanan dipisahkan koma, maksimal 100 ID.'],
        ],
        success: `{
    "refill": 10900
}`,
    },
    {
        title: 'Status Refill',
        action: 'refill_status',
        params: [
            KEY_V2,
            ['action', 'refill_status'],
            ['refill', 'ID Refill (tunggal).'],
            ['refills', 'Multi ID refill dipisahkan koma, maksimal 100 ID.'],
        ],
        notes: 'Status yang mungkin: Pending, Processing, Error (Rejected), Completed.',
        success: `{
    "status": "Completed"
}`,
    },
    {
        title: 'Cancel',
        action: 'cancel',
        params: [
            KEY_V2,
            ['action', 'cancel'],
            ['order', 'ID Pesanan (tunggal).'],
            ['orders', 'Multi ID pesanan dipisahkan koma, maksimal 100 ID.'],
        ],
        success: `{
    "cancel": 10900
}`,
        failure: `{
    "error": "Incorrect order ID"
}`,
    },
    {
        title: 'Deposit',
        action: 'deposit',
        params: [
            KEY_V2,
            ['action', 'deposit'],
            ['method', 'ID Metode Deposit (wajib), lihat action deposit_methods.'],
            ['amount', 'Jumlah deposit (wajib). Minimal = min_deposit metode.'],
            ['phone_number (opsional)', 'Nomor telepon (opsional).'],
        ],
        notes: 'Maksimal 1 deposit berstatus Pending per user. Metode bertipe direct tidak dapat digunakan lewat API.',
        success: `{
    "status": true,
    "data": {
        "id": 123,
        "deposit_method_id": "1",
        "method": "QRIS",
        "amount": 10123,
        "balance": 10123,
        "status": "Pending",
        "reference": null,
        "invoice_url": "URL invoice",
        "destination": "Satu QR untuk semua pembayaran",
        "created_at": "2026-01-01 10:00:00"
    }
}`,
        failure: `{
    "status": false,
    "data": "Secret key atau API Key salah"
}`,
    },
    {
        title: 'Metode Deposit',
        action: 'deposit_methods',
        params: [KEY_V2, ['action', 'deposit_methods']],
        notes: 'Metode deposit bertipe direct tidak ditampilkan dan tidak bisa digunakan lewat API.',
        success: `{
    "status": true,
    "data": [
        {
            "id": 1,
            "name": "QRIS",
            "category": "qris",
            "description": "Satu QR untuk semua pembayaran",
            "min_deposit": 10000
        }
    ]
}`,
        failure: `{
    "status": false,
    "data": "Secret key atau API Key salah"
}`,
    },
    {
        title: 'Status Deposit',
        action: 'deposit_status',
        params: [KEY_V2, ['action', 'deposit_status'], ['deposit', 'ID Deposit (wajib).']],
        notes: 'Status yang mungkin: Pending, Success, Canceled.',
        success: `{
    "status": true,
    "data": {
        "id": "123",
        "method": "QRIS",
        "amount": "10123",
        "balance": "10123",
        "status": "Pending",
        "reference": "FP-20260101100000",
        "created_at": "2026-01-01 10:00:00",
        "updated_at": "2026-01-01 10:00:00"
    }
}`,
        failure: `{
    "status": false,
    "data": "Deposit tidak ditemukan"
}`,
    },
];

async function copyText(value) {
    const text = String(value ?? '');

    if (text === '') {
        return false;
    }

    try {
        if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(text);

            return true;
        }
    } catch {
        // Clipboard API bisa ditolak browser; jatuh ke textarea legacy.
    }

    const helper = document.createElement('textarea');
    helper.value = text;
    helper.setAttribute('readonly', 'readonly');
    document.body.appendChild(helper);

    try {
        helper.select();

        return document.execCommand('copy');
    } catch {
        return false;
    } finally {
        document.body.removeChild(helper);
    }
}

// Ikon tab mengikuti `api/documentation.php` CI (v1); v2 memakai urutan
// endpoint yang sama dengan action sebagai kunci (ikon lucide).
const TAB_ICONS = {
    '/api/profile': User,
    '/api/services': Tags,
    '/api/order': ShoppingCart,
    '/api/status': CheckCircle2,
    '/api/refill': RotateCcw,
    '/api/status_refill': CheckCircle2,
    '/api/cancel': XCircle,
    '/api/deposit': Wallet,
    '/api/deposit_methods': List,
    '/api/deposit_status': CheckCircle2,
    balance: Wallet,
    services: Tags,
    add: ShoppingCart,
    status: CheckCircle2,
    refill: RotateCcw,
    refill_status: CheckCircle2,
    cancel: XCircle,
    deposit: Wallet,
    deposit_methods: List,
    deposit_status: CheckCircle2,
};

const PARAMETER_COLUMNS = [
    {
        id: 'name',
        accessorKey: 'name',
        headerName: 'Parameter',
        enableSorting: false,
        enableHiding: false,
        header: () => (
            <span className="text-xs font-medium uppercase tracking-wide text-muted-foreground">
                Parameter
            </span>
        ),
        cell: ({ row }) => (
            <span className="whitespace-nowrap font-mono text-xs">{row.original.name}</span>
        ),
    },
    {
        id: 'description',
        accessorKey: 'description',
        headerName: 'Deskripsi',
        enableSorting: false,
        enableHiding: false,
        header: () => (
            <span className="text-xs font-medium uppercase tracking-wide text-muted-foreground">
                Deskripsi
            </span>
        ),
        cell: ({ row }) => <div className="whitespace-normal">{row.original.description}</div>,
    },
];

/**
 * Isi satu tab endpoint — porting tab-pane CI (`api/documentation.php`
 * & `documentationv2.php`): "URL Permintaan", tabel Parameter, catatan, lalu
 * "Contoh Respon" (Sukses/Gagal). Data endpoint tidak berubah.
 */
function EndpointSection({ endpoint, basePath }) {
    const path = endpoint.path ?? basePath;
    const parameterRows = endpoint.params.map(([name, description]) => ({ name, description }));

    return (
        <div className="space-y-4 pt-2">
            <div className="space-y-2">
                <h2 className="text-sm font-semibold">URL Permintaan</h2>
                <div className="break-all rounded-md border bg-muted/50 px-3 py-2 font-mono text-xs">{path}</div>
            </div>

            <div className="space-y-2">
                <h2 className="text-sm font-semibold">Parameter</h2>
                <DataTable
                    title={null}
                    columns={PARAMETER_COLUMNS}
                    data={parameterRows}
                    card={false}
                    storageKey={null}
                    emptyText="-"
                    defaultPageSize={100}
                    showSearch={false}
                    showFilterToggle={false}
                    showRowsPerPage={false}
                    showColumnVisibility={false}
                    showFilterCard={false}
                    showToolbar={false}
                    getRowId={(row, index) => row?.name ?? String(index)}
                />
            </div>

            {endpoint.notes && (
                <Alert className="border-amber-500/40 bg-amber-500/10 [&>svg]:text-amber-600">
                    <Info aria-hidden="true" />
                    <AlertDescription>{endpoint.notes}</AlertDescription>
                </Alert>
            )}

            <div className="space-y-2">
                <h2 className="text-sm font-semibold">Contoh Respon</h2>
                <div className="space-y-3 rounded-md border bg-muted/30 p-3">
                    <div className="space-y-1">
                        <p className="text-sm font-medium">Sukses</p>
                        <pre className="overflow-x-auto rounded-md border bg-muted/60 p-3 text-xs">
                            {endpoint.success}
                        </pre>
                    </div>
                    {endpoint.failure && (
                        <div className="space-y-1">
                            <p className="text-sm font-medium">Gagal</p>
                            <pre className="overflow-x-auto rounded-md border bg-muted/60 p-3 text-xs">
                                {endpoint.failure}
                            </pre>
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}

export default function ApiDocumentation({ version, secretKey, apiKey, apiUrl, apiUrlV1, apiUrlV2, regenerateUrl }) {
    const { auth } = usePage().props;
    const isUser = Boolean(auth?.user);
    const Layout = isUser ? UserLayout : GuestLayout;
    const [apiVersion, setApiVersion] = useState(version === 'v2' ? 'v2' : 'v1');
    const isV2 = apiVersion === 'v2';
    const [currentApiKey, setCurrentApiKey] = useState(apiKey ?? '');
    const [message, setMessage] = useState('');
    const [busy, setBusy] = useState(false);
    const [activeTab, setActiveTab] = useState(0);

    const origin = typeof window !== 'undefined' ? window.location.origin : '';
    const resolvedV1Url = apiUrlV1 ?? (version === 'v1' ? apiUrl : null) ?? `${origin}/api`;
    const resolvedV2Url = apiUrlV2 ?? (version === 'v2' ? apiUrl : null) ?? `${origin}/api/v2`;

    const handleVersionChange = (nextVersion) => {
        setApiVersion(nextVersion === 'v2' ? 'v2' : 'v1');
        setActiveTab(0);
    };

    const handleCopy = async (value) => {
        const text = String(value ?? '');

        if (text === '') {
            toast.error('Gagal!', { description: 'Tidak ada data untuk disalin.' });

            return;
        }

        const copied = await copyText(text);

        if (copied) {
            toast.success('Berhasil!', { description: 'Data berhasil disalin.' });
        } else {
            toast.error('Gagal!', { description: 'Gagal menyalin ke clipboard.' });
        }
    };

    const handleRegenerate = async () => {
        setBusy(true);
        setMessage('');
        try {
            const csrfToken =
                typeof document !== 'undefined'
                    ? document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
                    : null;
            const xsrfCookie =
                typeof document !== 'undefined'
                    ? document.cookie
                          .split('; ')
                          .find((cookie) => cookie.startsWith('XSRF-TOKEN='))
                          ?.slice('XSRF-TOKEN='.length)
                    : null;
            const headers = {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            };

            if (csrfToken) {
                headers['X-CSRF-TOKEN'] = csrfToken;
            } else if (xsrfCookie) {
                headers['X-XSRF-TOKEN'] = decodeURIComponent(xsrfCookie);
            }

            const response = await fetch(regenerateUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers,
            });
            const data = await response.json();
            if (response.ok && typeof data?.result === 'string' && data.result !== '') {
                setCurrentApiKey(data.result);
                setMessage(data.msg || 'API Key berhasil dibuat ulang.');
            } else {
                setMessage(data?.data || data?.message || 'Gagal membuat ulang API Key.');
            }
        } catch {
            setMessage('Gagal membuat ulang API Key.');
        } finally {
            setBusy(false);
        }
    };

    const renderVersionContent = (useV2) => {
        const endpoints = useV2 ? ENDPOINTS_V2 : ENDPOINTS_V1;
        const resolvedApiUrl = useV2 ? resolvedV2Url : resolvedV1Url;

        const infoRows = [
            { key: 'method', label: 'Metode HTTP', value: 'POST' },
            {
                key: 'api-url',
                label: 'API URL',
                value: <span className="break-all font-mono text-xs">{resolvedApiUrl}</span>,
            },
            ...(!useV2
                ? [
                      {
                          key: 'secret-key',
                          label: 'Secret Key',
                          value: secretKey ? (
                              <div className="flex flex-col gap-2 sm:flex-row">
                                  <Input value={secretKey} readOnly className="font-mono text-xs" />
                                  <Button
                                      variant="secondary"
                                      onClick={() => handleCopy(secretKey)}
                                      aria-label="Salin secret key"
                                  >
                                      <Copy />
                                      Salin
                                  </Button>
                              </div>
                          ) : (
                              <span className="text-muted-foreground">
                                  Masuk untuk melihat secret key Anda.
                              </span>
                          ),
                      },
                  ]
                : []),
            {
                key: 'api-key',
                label: 'API Key',
                value: currentApiKey ? (
                    <div className="flex flex-col gap-2 sm:flex-row">
                        <Input
                            id={`api-key-${currentApiKey}`}
                            value={currentApiKey}
                            readOnly
                            className="font-mono text-xs"
                        />
                        <div className="flex gap-2">
                            <Button
                                variant="secondary"
                                onClick={() => handleCopy(currentApiKey)}
                                aria-label="Salin API key"
                            >
                                <Copy />
                                Salin
                            </Button>
                            <Button onClick={handleRegenerate} disabled={busy}>
                                <RefreshCw />
                                {busy ? 'Memproses…' : 'Buat Ulang'}
                            </Button>
                        </div>
                    </div>
                ) : (
                    <span className="text-muted-foreground">
                        Masuk untuk melihat API key Anda.
                    </span>
                ),
            },
            { key: 'format', label: 'Format Respon', value: 'JSON' },
        ];

        const infoColumns = [
            {
                id: 'label',
                accessorKey: 'label',
                headerName: '',
                enableSorting: false,
                enableHiding: false,
                header: () => null,
                width: '192px',
                cell: ({ row }) => (
                    <div className="-m-2 bg-muted/50 p-2 text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                        {row.original.label}
                    </div>
                ),
            },
            {
                id: 'value',
                accessorKey: 'value',
                headerName: '',
                enableSorting: false,
                enableHiding: false,
                header: () => null,
                cell: ({ row }) => <div className="whitespace-normal">{row.original.value}</div>,
            },
        ];

        return (
            <>
                <Card className="shadow-sm">
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-base">
                            <BookOpen className="size-4 text-primary" aria-hidden="true" />
                            Informasi API
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <DataTable
                            title={null}
                            columns={infoColumns}
                            data={infoRows}
                            card={false}
                            storageKey={null}
                            emptyText="-"
                            defaultPageSize={100}
                            showSearch={false}
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            showColumnVisibility={false}
                            showFilterCard={false}
                            showToolbar={false}
                            getRowId={(row, index) => row?.key ?? String(index)}
                        />

                        {message && (
                            <Alert role="status">
                                <Info aria-hidden="true" />
                                <AlertDescription>{message}</AlertDescription>
                            </Alert>
                        )}
                    </CardContent>
                </Card>

                <Card className="shadow-sm">
                    <CardHeader>
                        <CardTitle className="text-base">Endpoint</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <Tabs value={String(activeTab)} onValueChange={(value) => setActiveTab(Number(value))}>
                            <TabsList className="h-auto w-full flex-wrap justify-start">
                                {endpoints.map((endpoint, index) => {
                                    const Icon =
                                        TAB_ICONS[endpoint.path ?? endpoint.action] ?? BookOpen;

                                    return (
                                        <TabsTrigger
                                            key={endpoint.title}
                                            value={String(index)}
                                            className="flex-none gap-1.5"
                                        >
                                            <Icon aria-hidden="true" />
                                            <span>{endpoint.title}</span>
                                        </TabsTrigger>
                                    );
                                })}
                            </TabsList>

                            {endpoints.map((endpoint, index) => (
                                <TabsContent key={endpoint.title} value={String(index)}>
                                    <EndpointSection endpoint={endpoint} basePath={resolvedApiUrl} />
                                </TabsContent>
                            ))}
                        </Tabs>
                    </CardContent>
                </Card>
            </>
        );
    };

    return (
        <Layout>
            <Head title={isV2 ? 'Dokumentasi API V2' : 'Dokumentasi API'}>
                <BreadcrumbJsonLd
                    items={[
                        { name: 'Beranda', path: '/' },
                        { name: 'Dokumentasi API', path: '/api/documentation' },
                    ]}
                />
            </Head>

            <div className={cn('space-y-6', !isUser && 'mx-auto w-full max-w-7xl px-4 py-8')}>
                <div className="space-y-1">
                    <h1 className="text-2xl font-semibold tracking-tight md:text-3xl">Dokumentasi API</h1>
                    <p className="text-sm text-muted-foreground">
                        Referensi endpoint, parameter, dan contoh respons API Flazpedia.
                    </p>
                </div>

                <Tabs value={apiVersion} onValueChange={handleVersionChange} className="gap-4">
                    <TabsList className="grid h-auto w-full grid-cols-2 gap-2 p-1">
                        <TabsTrigger value="v1">API Standar</TabsTrigger>
                        <TabsTrigger value="v2">API V2</TabsTrigger>
                    </TabsList>

                    <TabsContent value="v1" className="space-y-6">
                        {renderVersionContent(false)}
                    </TabsContent>
                    <TabsContent value="v2" className="space-y-6">
                        {renderVersionContent(true)}
                    </TabsContent>
                </Tabs>
            </div>
        </Layout>
    );
}
