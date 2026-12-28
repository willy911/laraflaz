import { Link, router, usePage } from '@inertiajs/react';
import { ArrowLeft, Pencil, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Separator } from '../../../components/ui/separator.jsx';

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
        cell: ({ row }) =>
            row.original.isSection ? (
                <div className="text-center font-bold whitespace-normal text-foreground uppercase">
                    {row.original.label}
                </div>
            ) : (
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
        cell: ({ row }) =>
            row.original.isSection ? null : (
                <div className="whitespace-pre-wrap">{row.original.value}</div>
            ),
    },
];

export function ServiceDetailContent({ service, orderStats = {}, inDialog = false }) {
    const confirm = useConfirm();
    const basePath = `/admin/service/${service?.id}`;

    const rows = [
        { isSection: true, label: 'API' },
        { label: 'API', value: displayValue(service?.api_name) },
        { label: 'API ID LAYANAN', value: displayValue(service?.api_service_id) },
        { isSection: true, label: 'LAYANAN' },
        { label: 'ID', value: displayValue(service?.id) },
        { label: 'KATEGORI', value: displayValue(service?.service_category_name) },
        { label: 'NAMA', value: displayValue(service?.name) },
        { label: 'DESKRIPSI', value: displayValue(service?.description) },
        { label: 'HARGA/K', value: formatRupiah(service?.price) },
        { label: 'KEUNTUNGAN/K', value: formatRupiah(service?.profit) },
        { label: 'CUSTOM PROFIT', value: formatNumber(service?.custom_profit) },
        { label: 'MINIMAL PESAN', value: formatNumber(service?.min) },
        { label: 'MAKSIMAL PESAN', value: formatNumber(service?.max) },
        { label: 'STATUS', value: Number(service?.status) === 1 ? 'AKTIF' : 'NON AKTIF' },
        { label: 'PESAN VIA API', value: yesNo(service?.api) },
        { label: 'OTOMATIS PERBARUI (API)', value: yesNo(service?.is_auto_update) },
        { label: 'TIPE', value: displayValue(service?.type ? String(service.type).toUpperCase() : service?.type) },
        { label: 'REFILL', value: yesNo(service?.is_refill) },
        { label: 'CANCEL', value: yesNo(service?.is_cancel) },
        { label: 'AVERAGE TIME', value: displayValue(service?.time) },
        { label: 'TOTAL ORDER', value: `${formatNumber(orderStats.total)} (${formatRupiah(orderStats.revenue)})` },
        { label: 'TERAKHIR DIPERBARUI', value: displayValue(service?.updated_at) },
    ];

    const destroy = () => {
        confirm({
            title: 'Hapus Layanan',
            description: `Hapus layanan ${service?.name}? Tindakan ini tidak dapat dibatalkan.`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(basePath);
            },
        });
    };

    const headerBadges = (
        <div className="flex flex-wrap items-center gap-2">
            <Badge variant={Number(service?.status) === 1 ? 'green' : 'red'}>
                {Number(service?.status) === 1 ? 'AKTIF' : 'NON AKTIF'}
            </Badge>
            {service?.type && <Badge variant="outline">{String(service.type).toUpperCase()}</Badge>}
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
        <div className="flex flex-wrap items-center justify-end gap-2">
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
                    <div className="text-base font-semibold text-foreground">{displayValue(service?.name)}</div>
                    {headerBadges}
                </div>

                {detailTable}
            </div>
        );
    }

    return (
        <Card>
            <CardHeader className="flex flex-row items-center justify-between space-y-0">
                <CardTitle>{displayValue(service?.name)}</CardTitle>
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

export default function ServiceShow({ service, orderStats = {} }) {
    const page = usePage();
    const pathname = (page.url ?? '').split('?')[0];
    const basePath = pathname.replace(/\/\d+$/, '');
    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    return (
        <AdminLayout
            title={`Detail Layanan #${service?.id ?? ''}`}
            breadcrumbs={[{ label: 'Layanan', href: basePath }, { label: `#${service?.id ?? ''}` }]}
        >
            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">{displayValue(service?.name)}</h1>
                        <p className="mt-1 text-sm text-muted-foreground">Detail layanan #{service?.id ?? '-'}</p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Button variant="outline" asChild>
                            <Link href={basePath}>
                                <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                                Kembali
                            </Link>
                        </Button>
                        <Button variant="warning" asChild>
                            <Link href={`${basePath}/${service?.id}/edit`}>
                                <Pencil className="h-4 w-4" aria-hidden="true" />
                                Edit
                            </Link>
                        </Button>
                    </div>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <ServiceDetailContent service={service} orderStats={orderStats} />
            </div>
        </AdminLayout>
    );
}
