import { Link, router, usePage } from '@inertiajs/react';
import { ArrowLeft, KeyRound, Pencil, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Separator } from '../../../components/ui/separator.jsx';
import { Switch } from '../../../components/ui/switch.jsx';

function flashMessage(value) {
    if (typeof value === 'string') {
        return value;
    }

    return value?.msg ?? value?.message ?? null;
}

function formatNumber(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    const amount = Number(value);

    return Number.isNaN(amount) ? '-' : new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(amount);
}

function formatRupiah(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    const amount = Number(value);

    return Number.isNaN(amount) ? '-' : `Rp ${new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(amount)}`;
}

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

function yesNo(value) {
    return Number(value) === 1 ? 'Ya' : 'Tidak';
}

const detailColumns = [
    {
        id: 'label',
        accessorKey: 'label',
        header: '',
        enableSorting: false,
        enableHiding: false,
        width: '50%',
        cell: ({ row }) => (
            <div className="bg-muted/50 font-bold whitespace-normal text-foreground uppercase">
                {row.original.label}
            </div>
        ),
    },
    {
        id: 'value',
        accessorKey: 'value',
        header: '',
        enableSorting: false,
        enableHiding: false,
        cell: ({ row }) => <div className="whitespace-pre-wrap">{row.original.value}</div>,
    },
];

export function UserDetailContent({ user, totalOrder = {}, apiKeySet = false, inDialog = false }) {
    const confirm = useConfirm();
    const basePath = `/admin/user/${user?.id}`;

    const rows = [
        { label: 'ID', value: displayValue(user?.id) },
        { label: 'USERNAME', value: displayValue(user?.username) },
        { label: 'EMAIL', value: displayValue(user?.email) },
        { label: 'NAMA LENGKAP', value: displayValue(user?.full_name) },
        { label: 'SALDO', value: formatRupiah(user?.balance) },
        { label: 'TOTAL PEMESANAN', value: `${formatRupiah(totalOrder.rupiah)} (${formatNumber(totalOrder.total)})` },
        { label: 'LEVEL', value: displayValue(user?.level) },
        { label: 'STATUS', value: Number(user?.status) === 1 ? 'Aktif' : 'Nonaktif' },
        { label: 'API KEY', value: apiKeySet ? 'Sudah dibuat (tidak ditampilkan)' : 'Belum dibuat' },
        { label: 'VERIFIKASI', value: yesNo(user?.is_verif) },
        { label: 'WHATSAPP', value: displayValue(user?.whatsapp_number) },
        { label: 'TANGGAL DIBUAT', value: displayValue(user?.created_at) },
        { label: 'TANGGAL DIPERBARUI', value: displayValue(user?.updated_at) },
    ];

    const toggleStatus = () => {
        const isCurrentlyActive = Number(user?.status) === 1;

        confirm({
            title: isCurrentlyActive ? 'Nonaktifkan Pengguna' : 'Aktifkan Pengguna',
            description: `Ubah status user ${user?.username}?`,
            confirmLabel: isCurrentlyActive ? 'Nonaktifkan' : 'Aktifkan',
            confirmVariant: isCurrentlyActive ? 'destructive' : 'default',
            onConfirm: () => {
                router.post(`${basePath}/status`, {}, { preserveScroll: true });
            },
        });
    };

    const toggleVerif = () => {
        const isCurrentlyVerified = Number(user?.is_verif) === 1;

        confirm({
            title: isCurrentlyVerified ? 'Nonaktifkan Verifikasi' : 'Aktifkan Verifikasi',
            description: `Ubah status verifikasi user ${user?.username}?`,
            confirmLabel: isCurrentlyVerified ? 'Nonaktifkan' : 'Aktifkan',
            confirmVariant: isCurrentlyVerified ? 'destructive' : 'default',
            onConfirm: () => {
                router.post(`${basePath}/verif`, {}, { preserveScroll: true });
            },
        });
    };

    const generateApiKey = () => {
        confirm({
            title: 'Buat Ulang API Key',
            description: `Buat ulang API key user ${user?.username}? Key lama langsung tidak berlaku.`,
            confirmLabel: 'Buat Ulang',
            confirmVariant: 'default',
            onConfirm: () => {
                router.post(`${basePath}/generate-api-key`, {}, { preserveScroll: true });
            },
        });
    };

    const destroy = () => {
        confirm({
            title: 'Hapus Pengguna',
            description: `Hapus user ${user?.username}? Order, deposit, dan tiket milik user ini juga ikut terhapus.`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(basePath);
            },
        });
    };

    const headerBadges = (
        <div className="flex flex-wrap items-center gap-2">
            <Badge variant={Number(user?.status) === 1 ? 'green' : 'red'}>
                {Number(user?.status) === 1 ? 'Aktif' : 'Nonaktif'}
            </Badge>
            <Badge variant={Number(user?.is_verif) === 1 ? 'blue' : 'secondary'}>
                {Number(user?.is_verif) === 1 ? 'Terverifikasi' : 'Belum verifikasi'}
            </Badge>
        </div>
    );

    const detailTable = (
        <DataTable
            columns={detailColumns}
            data={rows}
            getRowId={(row, index) => String(row.id ?? index)}
            card={false}
            showSearch={false}
            showFilterToggle={false}
            showRowsPerPage={false}
            showColumnVisibility={false}
            showToolbar={false}
            showPagination={false}
            defaultPageSize={100}
            storageKey={null}
            showRowSelection={false}
        />
    );

    const actions = (
        <div className="flex flex-wrap items-center gap-x-6 gap-y-3">
            <div className="flex items-center gap-2">
                <Switch
                    id="show-user-status"
                    checked={Number(user?.status) === 1}
                    onCheckedChange={() => toggleStatus()}
                    aria-label="Status"
                />
                <span className="text-sm text-foreground">
                    Status:{' '}
                    <span className={`font-medium ${Number(user?.status) === 1 ? 'text-emerald-600' : 'text-red-600'}`}>
                        {Number(user?.status) === 1 ? 'Aktif' : 'Nonaktif'}
                    </span>
                </span>
            </div>
            <div className="flex items-center gap-2">
                <Switch
                    id="show-user-verif"
                    checked={Number(user?.is_verif) === 1}
                    onCheckedChange={() => toggleVerif()}
                    aria-label="Verifikasi"
                />
                <span className="text-sm text-foreground">
                    Verifikasi:{' '}
                    <span className={`font-medium ${Number(user?.is_verif) === 1 ? 'text-emerald-600' : 'text-red-600'}`}>
                        {yesNo(user?.is_verif)}
                    </span>
                </span>
            </div>
            <Button type="button" variant="outline" onClick={generateApiKey}>
                <KeyRound className="h-4 w-4" aria-hidden="true" />
                Buat Ulang API Key
            </Button>
            <Button type="button" variant="destructive" onClick={destroy}>
                <Trash2 className="h-4 w-4" aria-hidden="true" />
                Hapus
            </Button>
        </div>
    );

    if (inDialog) {
        return (
            <div className="space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="text-base font-semibold text-foreground">{displayValue(user?.username)}</div>
                    {headerBadges}
                </div>

                {detailTable}
            </div>
        );
    }

    return (
        <Card>
            <CardHeader className="flex flex-row items-center justify-between space-y-0">
                <CardTitle>{displayValue(user?.username)}</CardTitle>
                {headerBadges}
            </CardHeader>
            <CardContent>
                {detailTable}

                <Separator className="my-5" />

                {actions}
            </CardContent>
        </Card>
    );
}

export default function UserShow({ user, totalOrder = {}, apiKeySet = false }) {
    const page = usePage();
    const pathname = (page.url ?? '').split('?')[0];
    const basePath = pathname.replace(/\/\d+$/, '');
    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    return (
        <AdminLayout
            title={`Detail Pengguna #${user?.id ?? ''}`}
            breadcrumbs={[{ label: 'Pengguna', href: basePath }, { label: `#${user?.id ?? ''}` }]}
        >
            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">{displayValue(user?.username)}</h1>
                        <p className="mt-1 text-sm text-muted-foreground">Detail pengguna #{user?.id ?? '-'}</p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Button variant="outline" asChild>
                            <Link href={basePath}>
                                <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                                Kembali
                            </Link>
                        </Button>
                        <Button variant="outline" asChild>
                            <Link href={`${basePath}/${user?.id}/edit`}>
                                <Pencil className="h-4 w-4" aria-hidden="true" />
                                Edit
                            </Link>
                        </Button>
                    </div>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <UserDetailContent user={user} totalOrder={totalOrder} apiKeySet={apiKeySet} />
            </div>
        </AdminLayout>
    );
}
