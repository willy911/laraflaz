import { Link, router, usePage } from '@inertiajs/react';
import { ArrowLeft, Pencil, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Separator } from '../../../components/ui/separator.jsx';
import { Switch } from '../../../components/ui/switch.jsx';
import { Table, TableBody, TableCell, TableRow } from '../../../components/ui/table.jsx';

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

export function ServiceDetailContent({ service, orderStats = {}, inDialog = false }) {
    const confirm = useConfirm();
    const basePath = `/admin/service/${service?.id}`;

    const rows = [
        ['__section__', 'API'],
        ['API', displayValue(service?.api_name)],
        ['API ID LAYANAN', displayValue(service?.api_service_id)],
        ['__section__', 'LAYANAN'],
        ['ID', displayValue(service?.id)],
        ['KATEGORI', displayValue(service?.service_category_name)],
        ['NAMA', displayValue(service?.name)],
        ['DESKRIPSI', displayValue(service?.description)],
        ['HARGA/K', formatRupiah(service?.price)],
        ['KEUNTUNGAN/K', formatRupiah(service?.profit)],
        ['CUSTOM PROFIT', formatNumber(service?.custom_profit)],
        ['MINIMAL PESAN', formatNumber(service?.min)],
        ['MAKSIMAL PESAN', formatNumber(service?.max)],
        ['STATUS', Number(service?.status) === 1 ? 'AKTIF' : 'NON AKTIF'],
        ['PESAN VIA API', yesNo(service?.api)],
        ['OTOMATIS PERBARUI (API)', yesNo(service?.is_auto_update)],
        ['TIPE', displayValue(service?.type ? String(service.type).toUpperCase() : service?.type)],
        ['REFILL', yesNo(service?.is_refill)],
        ['CANCEL', yesNo(service?.is_cancel)],
        ['AVERAGE TIME', displayValue(service?.time)],
        ['TOTAL ORDER', `${formatNumber(orderStats.total)} (${formatRupiah(orderStats.revenue)})`],
        ['TERAKHIR DIPERBARUI', displayValue(service?.updated_at)],
    ];

    const toggleStatus = () => {
        const isCurrentlyActive = Number(service?.status) === 1;

        confirm({
            title: isCurrentlyActive ? 'Nonaktifkan Layanan' : 'Aktifkan Layanan',
            description: `Ubah status layanan ${service?.name}?`,
            confirmLabel: isCurrentlyActive ? 'Nonaktifkan' : 'Aktifkan',
            confirmVariant: isCurrentlyActive ? 'destructive' : 'default',
            onConfirm: () => {
                router.post(`${basePath}/status`, {}, { preserveScroll: true });
            },
        });
    };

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

    return (
        <Card className={inDialog ? 'shadow-none' : undefined}>
            <CardHeader className="flex flex-row items-center justify-between space-y-0">
                <CardTitle>{displayValue(service?.name)}</CardTitle>
                <div className="flex flex-wrap items-center gap-2">
                    <Badge variant={Number(service?.status) === 1 ? 'green' : 'red'}>
                        {Number(service?.status) === 1 ? 'AKTIF' : 'NON AKTIF'}
                    </Badge>
                    {service?.type && <Badge variant="outline">{String(service.type).toUpperCase()}</Badge>}
                </div>
            </CardHeader>
            <CardContent>
                <Table>
                    <TableBody>
                        {rows.map(([label, value]) =>
                            label === '__section__' ? (
                                <TableRow key={`section-${value}`}>
                                    <TableCell colSpan="2" className="text-center font-bold text-foreground uppercase">
                                        {value}
                                    </TableCell>
                                </TableRow>
                            ) : (
                                <TableRow key={label}>
                                    <TableCell className="w-1/2 bg-muted/50 font-bold whitespace-normal text-foreground uppercase">
                                        {label}
                                    </TableCell>
                                    <TableCell className="whitespace-pre-wrap">{value}</TableCell>
                                </TableRow>
                            ),
                        )}
                    </TableBody>
                </Table>

                <Separator className="my-5" />

                <div className="flex flex-wrap items-center gap-x-6 gap-y-3">
                    <div className="flex items-center gap-2">
                        <Switch
                            id={inDialog ? 'dialog-service-status' : 'show-service-status'}
                            checked={Number(service?.status) === 1}
                            onCheckedChange={() => toggleStatus()}
                            aria-label="Status"
                        />
                        <span className="text-sm text-foreground">
                            Status:{' '}
                            <span
                                className={`font-medium ${Number(service?.status) === 1 ? 'text-emerald-600' : 'text-red-600'}`}
                            >
                                {Number(service?.status) === 1 ? 'AKTIF' : 'NON AKTIF'}
                            </span>
                        </span>
                    </div>
                    <Button type="button" variant="destructive" onClick={destroy}>
                        <Trash2 className="h-4 w-4" aria-hidden="true" />
                        Hapus
                    </Button>
                </div>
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
                        <Button variant="outline" asChild>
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
