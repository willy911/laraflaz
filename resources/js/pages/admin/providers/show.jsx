import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowLeft, Pencil, RefreshCw, Trash2 } from 'lucide-react';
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

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

function maskedCell(filled) {
    return filled ? '••••••••' : '-';
}

function formatAmount(value) {
    const amount = Number(value ?? 0);

    return Number.isNaN(amount) ? '-' : new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(amount);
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

export function ProviderDetailContent({ provider, profileConfig = null, inDialog = false }) {
    const confirm = useConfirm();

    function toggleStatus() {
        router.post(`/admin/api-providers/${provider.id}/status`, {}, { preserveScroll: true });
    }

    function refreshProfile() {
        router.post(`/admin/api-providers/${provider.id}/profile`, {}, { preserveScroll: true });
    }

    function destroy() {
        confirm({
            title: 'Hapus Provider',
            description: `Hapus provider #${provider.id} (${provider.name})?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`/admin/api-providers/${provider.id}`);
            },
        });
    }

    const rows = [
        { label: 'NAMA', value: displayValue(provider.name) },
        { label: 'API ID', value: displayValue(provider.api_id) },
        { label: 'API KEY', value: maskedCell(provider.api_key_filled) },
        { label: 'SECRET KEY', value: maskedCell(provider.secret_key_filled) },
        { label: 'MATA UANG', value: displayValue(provider.currency) },
        { label: 'KURS', value: displayValue(provider.kurs) },
        { label: 'TIPE KEUNTUNGAN', value: displayValue(provider.profit_type) },
        { label: 'KEUNTUNGAN', value: displayValue(provider.profit) },
        { label: 'SALDO', value: formatAmount(provider.balance) },
        { label: 'STATUS', value: provider.status === 1 ? 'Aktif' : 'Nonaktif' },
        { label: 'MANUAL', value: provider.is_manual ? 'Ya' : 'Tidak' },
        { label: 'AUTO UPDATE', value: provider.is_auto_update ? 'Ya' : 'Tidak' },
        { label: 'END POINT PROFIL', value: displayValue(profileConfig?.end_point) },
        { label: 'METHOD PROFIL', value: displayValue(profileConfig?.method) },
        { label: 'BALANCE KEY', value: displayValue(profileConfig?.balance_key) },
    ];

    const headerBadges = (
        <div className="flex flex-wrap items-center gap-2">
            <Badge variant={provider.status === 1 ? 'green' : 'secondary'}>
                {provider.status === 1 ? 'Aktif' : 'Nonaktif'}
            </Badge>
            <Badge variant={provider.is_manual ? 'amber' : 'outline'}>
                {provider.is_manual ? 'Manual' : 'Otomatis'}
            </Badge>
            <Badge variant={provider.is_auto_update ? 'blue' : 'outline'}>
                {provider.is_auto_update ? 'Auto update' : 'Update manual'}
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
        <div className="flex flex-wrap items-center gap-2">
            <div className="flex items-center gap-2">
                <Switch
                    checked={Number(provider.status) === 1}
                    onCheckedChange={toggleStatus}
                    aria-label="Status provider"
                />
                <span
                    className={`text-xs font-medium ${
                        Number(provider.status) === 1 ? 'text-emerald-600' : 'text-red-600'
                    }`}
                >
                    {Number(provider.status) === 1 ? 'Aktif' : 'Nonaktif'}
                </span>
            </div>
            <Button type="button" variant="outline" onClick={refreshProfile}>
                <RefreshCw className="h-4 w-4" aria-hidden="true" />
                Ambil Profil
            </Button>
            {!inDialog && (
                <Button type="button" variant="destructive" onClick={destroy}>
                    <Trash2 className="h-4 w-4" aria-hidden="true" />
                    Hapus
                </Button>
            )}
        </div>
    );

    if (inDialog) {
        return (
            <div className="space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="text-base font-semibold text-foreground">{displayValue(provider.name)}</div>
                    {headerBadges}
                </div>

                {detailTable}

                <Separator className="my-5" />

                {actions}
            </div>
        );
    }

    return (
        <div className="space-y-6">
            <Card>
                <CardHeader className="flex flex-row items-center justify-between space-y-0">
                    <CardTitle>Detail Provider #{provider.id}</CardTitle>
                    {headerBadges}
                </CardHeader>
                <CardContent>
                    {detailTable}

                    <Separator className="my-5" />

                    {actions}
                </CardContent>
            </Card>
        </div>
    );
}

export default function ProviderShow({ provider, profileConfig = null }) {
    const page = usePage();
    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    return (
        <AdminLayout
            title={`Detail Provider #${provider.id}`}
            breadcrumbs={[{ label: 'Provider API', href: '/admin/api-providers' }, { label: `#${provider.id}` }]}
        >
            <Head title={`Detail Provider #${provider.id}`} />

            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">
                            {displayValue(provider.name)}
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Detail provider #{provider.id} · Kunci API dan secret hanya ditandai terisi/tidak — nilainya tidak
                            ditampilkan.
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Button variant="outline" asChild>
                            <Link href="/admin/api-providers">
                                <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                                Kembali
                            </Link>
                        </Button>
                        <Button variant="outline" asChild>
                            <Link href={`/admin/api-providers/${provider.id}/edit`}>
                                <Pencil className="h-4 w-4" aria-hidden="true" />
                                Edit
                            </Link>
                        </Button>
                    </div>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <ProviderDetailContent provider={provider} profileConfig={profileConfig} />
            </div>
        </AdminLayout>
    );
}
