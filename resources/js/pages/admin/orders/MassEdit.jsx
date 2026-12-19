import { Head, Link, useForm } from '@inertiajs/react';
import { AlertCircle, ArrowLeft, CheckCircle2, FilePenLine, Info, Loader2, RotateCcw, Save, XCircle } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Alert, AlertDescription, AlertTitle } from '../../../components/ui/alert.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';

// Select native bergaya shadcn: nilai status tetap terkirim lewat form
// Inertia yang dikelola useForm.
const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

function toCountValue(order, field) {
    const value = order?.[field];

    return value === null || value === undefined || value === '' ? 0 : value;
}

// Payload map ber-key ID order; hanya baris editable yang dikirim ke server.
function buildInitialData(orders) {
    const editableOrders = (Array.isArray(orders) ? orders : []).filter((order) => order?.editable === true);
    const initial = {
        order: {},
        status: {},
        start_count: {},
        remains: {},
    };

    editableOrders.forEach((order) => {
        initial.order[order.id] = order.id;
        initial.status[order.id] = order.status ?? '';
        initial.start_count[order.id] = toCountValue(order, 'start_count');
        initial.remains[order.id] = toCountValue(order, 'remains');
    });

    return initial;
}

function errorText(errors, key) {
    const value = errors?.[key];

    return typeof value === 'string' && value !== '' ? value : null;
}

export default function OrderMassEdit({ orders = [], statuses = [] }) {
    const orderList = Array.isArray(orders) ? orders : [];
    const statusOptions = Array.isArray(statuses) ? statuses : [];
    const editableCount = orderList.filter((order) => order?.editable === true).length;
    const hasEditable = editableCount > 0;

    const { data, setData, post, processing, errors, reset, clearErrors } = useForm(buildInitialData(orderList));

    const generalError = errorText(errors, 'order');

    const updateField = (field, id, value) => {
        setData((previous) => ({
            ...previous,
            [field]: {
                ...(previous[field] ?? {}),
                [id]: value,
            },
        }));
    };

    const submit = (event) => {
        event.preventDefault();
        post('/admin/order/bulk-update', { preserveScroll: true });
    };

    const handleReset = () => {
        reset();
        clearErrors();
    };

    return (
        <AdminLayout
            title="Edit Massal"
            breadcrumbs={[{ label: 'Pesanan', href: '/admin/order' }, { label: 'Edit Massal' }]}
        >
            <Head title="Edit Massal Order" />

            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">Edit Massal</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {hasEditable
                                ? `${editableCount} dari ${orderList.length} pesanan dapat diubah.`
                                : 'Tidak ada pesanan yang dapat diubah.'}
                        </p>
                    </div>
                    <Button variant="outline" size="sm" asChild>
                        <Link href="/admin/order">
                            <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                            Kembali
                        </Link>
                    </Button>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2">
                            <Info className="h-4 w-4" aria-hidden="true" />
                            Informasi
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <ul className="list-disc space-y-1.5 pl-5 text-sm text-muted-foreground">
                            <li>Hati-hati dalam melakukan perubahan data, data yang sudah diubah tidak dapat dikembalikan.</li>
                            <li>
                                Pesanan yang dapat diubah hanya pesanan yang berstatus Pending atau Processing (status non-final).
                            </li>
                            <li>
                                Kode:
                                <ul className="mt-1.5 list-none space-y-1 pl-0">
                                    <li className="flex items-center gap-2">
                                        <CheckCircle2 className="h-4 w-4 text-green-600 dark:text-green-500" aria-hidden="true" />
                                        Bisa diubah.
                                    </li>
                                    <li className="flex items-center gap-2">
                                        <XCircle className="h-4 w-4 text-destructive" aria-hidden="true" />
                                        Tidak bisa diubah.
                                    </li>
                                </ul>
                            </li>
                        </ul>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2">
                            <FilePenLine className="h-4 w-4" aria-hidden="true" />
                            Ubah Massal Data Pemesanan
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        {!hasEditable && (
                            <Alert>
                                <AlertCircle className="h-4 w-4" aria-hidden="true" />
                                <AlertTitle>Tidak ada pesanan yang dapat diubah</AlertTitle>
                                <AlertDescription>
                                    Pesanan berstatus Success, Error, atau Partial bersifat final dan tidak dapat diubah. Pilih
                                    pesanan berstatus Pending atau Processing untuk mengubah data.
                                </AlertDescription>
                            </Alert>
                        )}

                        {generalError && (
                            <Alert variant="destructive">
                                <AlertCircle className="h-4 w-4" aria-hidden="true" />
                                <AlertTitle>Gagal menyimpan perubahan</AlertTitle>
                                <AlertDescription>{generalError}</AlertDescription>
                            </Alert>
                        )}

                        <form onSubmit={submit} className="space-y-4">
                            <Table className="min-w-[760px]">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>ID Pesanan</TableHead>
                                        <TableHead>Status</TableHead>
                                        <TableHead>Jumlah Awal</TableHead>
                                        <TableHead>Jumlah Akhir</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {orderList.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan={4} className="h-24 text-center text-muted-foreground">
                                                Tidak ada pesanan yang dipilih.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        orderList.map((order) => {
                                            const id = order.id;
                                            const editable = order?.editable === true;
                                            const statusError = errorText(errors, `status.${id}`);
                                            const startCountError = errorText(errors, `start_count.${id}`);
                                            const remainsError = errorText(errors, `remains.${id}`);

                                            return (
                                                <TableRow key={id} className={editable ? 'align-top' : 'align-top opacity-60'}>
                                                    <TableCell className="min-w-[200px]">
                                                        <div className="flex items-center gap-2">
                                                            {editable ? (
                                                                <CheckCircle2
                                                                    className="h-4 w-4 shrink-0 text-green-600 dark:text-green-500"
                                                                    aria-hidden="true"
                                                                />
                                                            ) : (
                                                                <XCircle className="h-4 w-4 shrink-0 text-destructive" aria-hidden="true" />
                                                            )}
                                                            <span className="sr-only">{editable ? 'Bisa diubah' : 'Tidak bisa diubah'}</span>
                                                            <div className="min-w-0 flex-1">
                                                                <Input
                                                                    type="text"
                                                                    value={id}
                                                                    readOnly
                                                                    disabled={!editable}
                                                                    aria-label={`ID pesanan ${id}`}
                                                                />
                                                            </div>
                                                        </div>
                                                    </TableCell>
                                                    <TableCell className="min-w-[200px] whitespace-normal">
                                                        <select
                                                            className={SELECT_CLASS}
                                                            value={editable ? (data.status?.[id] ?? '') : (order.status ?? '')}
                                                            onChange={(event) => updateField('status', id, event.target.value)}
                                                            disabled={!editable}
                                                            aria-label={`Status pesanan ${id}`}
                                                            aria-invalid={statusError ? true : undefined}
                                                        >
                                                            <option value="">Pilih...</option>
                                                            {statusOptions.map((status) => (
                                                                <option key={status} value={status}>
                                                                    {status}
                                                                </option>
                                                            ))}
                                                        </select>
                                                        {statusError && <p className="mt-1 text-xs text-destructive">{statusError}</p>}
                                                    </TableCell>
                                                    <TableCell className="min-w-[160px] whitespace-normal">
                                                        <Input
                                                            type="number"
                                                            min="0"
                                                            step="1"
                                                            value={
                                                                editable
                                                                    ? (data.start_count?.[id] ?? '')
                                                                    : toCountValue(order, 'start_count')
                                                            }
                                                            onChange={(event) => updateField('start_count', id, event.target.value)}
                                                            disabled={!editable}
                                                            aria-label={`Jumlah awal pesanan ${id}`}
                                                        />
                                                        {startCountError && (
                                                            <p className="mt-1 text-xs text-destructive">{startCountError}</p>
                                                        )}
                                                    </TableCell>
                                                    <TableCell className="min-w-[160px] whitespace-normal">
                                                        <Input
                                                            type="number"
                                                            min="0"
                                                            step="1"
                                                            value={editable ? (data.remains?.[id] ?? '') : toCountValue(order, 'remains')}
                                                            onChange={(event) => updateField('remains', id, event.target.value)}
                                                            disabled={!editable}
                                                            aria-label={`Jumlah akhir pesanan ${id}`}
                                                        />
                                                        {remainsError && <p className="mt-1 text-xs text-destructive">{remainsError}</p>}
                                                    </TableCell>
                                                </TableRow>
                                            );
                                        })
                                    )}
                                </TableBody>
                            </Table>

                            <div className="flex flex-wrap items-center gap-2">
                                <Button type="button" variant="outline" onClick={handleReset} disabled={processing}>
                                    <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                    Reset
                                </Button>
                                <Button type="submit" variant="success" disabled={processing || !hasEditable}>
                                    {processing ? (
                                        <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                                    ) : (
                                        <Save className="h-4 w-4" aria-hidden="true" />
                                    )}
                                    {processing ? 'Menyimpan...' : 'Submit'}
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
