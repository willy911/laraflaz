import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, FileText } from 'lucide-react';

import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import UserLayout from '../../../Layouts/UserLayout.jsx';
import { formatRupiah } from '../../../lib/utils.js';

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

// Warna badge mengikuti Lib::status_deposit CI.
const STATUS_VARIANTS = {
    Pending: 'amber',
    Success: 'green',
    Canceled: 'red',
};

export function DepositDetailContent({ deposit, inDialog = false }) {
    const statusVariant = STATUS_VARIANTS[deposit?.status] ?? 'secondary';
    const methodType = deposit?.method?.type ?? deposit?.deposit_method_type ?? null;
    const methodDescription = deposit?.method?.description ?? deposit?.description ?? null;

    const rows = [
        ['ID Deposit', displayValue(deposit?.id)],
        ['Tanggal/Waktu', displayValue(deposit?.created_at)],
        [
            'Metode Deposit',
            methodType
                ? `${displayValue(deposit?.deposit_method_name)} (${String(methodType).toUpperCase()})`
                : displayValue(deposit?.deposit_method_name),
        ],
        ...(methodDescription ? [['Catatan', methodDescription]] : []),
        ['ID Metode Deposit', displayValue(deposit?.deposit_method_id)],
        ['Jumlah', formatRupiah(deposit?.amount)],
        ['Saldo Didapat', formatRupiah(deposit?.balance)],
        [
            'Status',
            <Badge key="status" variant={statusVariant} className="uppercase">
                {String(displayValue(deposit?.status)).toUpperCase()}
            </Badge>,
        ],
        ['Nomor Telepon Pengirim', displayValue(deposit?.phone_number)],
        ['Tanggal Pembaruan', displayValue(deposit?.updated_at)],
    ];

    return (
        <Card className={inDialog ? 'shadow-none' : undefined}>
            <CardHeader>
                <CardTitle className="flex items-center gap-2 text-base">
                    <FileText className="size-4" aria-hidden="true" />
                    Detail Deposit Dengan Deposit ID #{displayValue(deposit?.id)}
                </CardTitle>
            </CardHeader>
            <CardContent>
                <dl className="grid gap-x-6 gap-y-4 md:grid-cols-2">
                    {rows.map(([label, value]) => (
                        <div key={label} className="space-y-1">
                            <dt className="text-xs font-medium text-muted-foreground">{label}</dt>
                            <dd className="text-sm break-words whitespace-pre-line">{value}</dd>
                        </div>
                    ))}
                </dl>

                {!inDialog && (
                    <div className="mt-6 flex justify-end border-t pt-4">
                        <Button asChild variant="outline">
                            <Link href="/deposit/history">
                                <ArrowLeft className="size-4" aria-hidden="true" />
                                Kembali
                            </Link>
                        </Button>
                    </div>
                )}
            </CardContent>
        </Card>
    );
}

export default function DepositDetail({ deposit }) {
    return (
        <UserLayout>
            <Head title={`Detail Deposit #${displayValue(deposit?.id)}`} />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-semibold tracking-tight">Detail Deposit</h1>
                    <p className="text-sm text-muted-foreground">Deposit ID #{displayValue(deposit?.id)}</p>
                </div>

                <DepositDetailContent deposit={deposit} />
            </div>
        </UserLayout>
    );
}
