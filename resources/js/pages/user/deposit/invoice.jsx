import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { Copy, Wallet } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';

import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '../../../components/ui/dialog.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Separator } from '../../../components/ui/separator.jsx';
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

export default function DepositInvoice({ deposit, redirect_url: redirectUrlProp, qrcode_url: qrcodeUrlProp }) {
    const { websiteConfig, auth } = usePage().props;

    const [showQr, setShowQr] = useState(false);
    const [cancelOpen, setCancelOpen] = useState(false);

    const { data, setData, post, processing, errors, clearErrors } = useForm({
        password: '',
    });

    if (!deposit) {
        return (
            <UserLayout>
                <Head title="Invoice Deposit" />
                <Card>
                    <CardContent className="py-10 text-center text-sm">
                        Deposit tidak ditemukan.{' '}
                        <Link href="/deposit/history" className="font-medium text-primary underline-offset-4 hover:underline">
                            Kembali ke riwayat deposit
                        </Link>
                    </CardContent>
                </Card>
            </UserLayout>
        );
    }

    const redirectUrl = deposit.redirect_url ?? redirectUrlProp ?? null;
    const qrcodeUrl = deposit.qrcode_url ?? qrcodeUrlProp ?? null;
    const method = deposit.method ?? null;
    const isPending = deposit.status === 'Pending';
    const siteTitle = websiteConfig?.title || 'Flazpedia';
    const statusVariant = STATUS_VARIANTS[deposit.status] ?? 'secondary';

    const handleCancelOpenChange = (open) => {
        setCancelOpen(open);

        if (!open) {
            setData('password', '');
            clearErrors();
        }
    };

    const submitCancel = (event) => {
        event.preventDefault();
        post(`/deposit/${deposit.id}/cancel`, {
            preserveScroll: true,
            onError: () => setCancelOpen(true),
            onSuccess: () => setCancelOpen(false),
        });
    };

    const copyValue = async (value) => {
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

    const columns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => <span className="font-medium">{row.original.id}</span>,
        },
        {
            id: 'amount',
            accessorKey: 'amount',
            headerName: 'Jumlah',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Jumlah" />,
            cell: ({ row }) => formatRupiah(row.original.amount),
        },
        {
            id: 'balance',
            accessorKey: 'balance',
            headerName: 'Saldo Didapat',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Saldo Didapat" />,
            cell: ({ row }) => formatRupiah(row.original.balance),
        },
        {
            id: 'total',
            accessorFn: (row) => row.amount,
            headerName: 'Total',
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title="Total" className="w-full justify-end" />
            ),
            cell: ({ row }) => <span className="block text-right">{formatRupiah(row.original.amount)}</span>,
        },
    ];

    return (
        <UserLayout>
            <Head title={`Invoice Deposit #${deposit.id}`} />

            <div className="space-y-6">
                <Card>
                    <CardHeader className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                        <div className="space-y-1">
                            <CardTitle className="text-2xl font-bold text-primary">{siteTitle}</CardTitle>
                            <CardDescription>Invoice deposit</CardDescription>
                        </div>
                        <div className="space-y-1 sm:text-right">
                            <p className="text-xs font-medium tracking-wider text-muted-foreground uppercase">Invoice</p>
                            <p className="text-sm">No : #{deposit.id}</p>
                            <p className="text-sm text-muted-foreground">{displayValue(deposit.created_at)}</p>
                            <p className="text-xl font-semibold text-emerald-600">{formatRupiah(deposit.amount)}</p>
                            <div id="status-deposit" className="pt-1">
                                <Badge variant={statusVariant} className="uppercase">
                                    {String(displayValue(deposit.status)).toUpperCase()}
                                </Badge>
                            </div>
                        </div>
                    </CardHeader>
                    <CardContent className="space-y-6">
                        <Separator />

                        <div className="grid gap-4 sm:grid-cols-3">
                            <div className="space-y-1">
                                <p className="text-sm font-medium">Dari</p>
                                <p className="text-sm text-muted-foreground">Admin {siteTitle}</p>
                                <p className="text-sm">{siteTitle}</p>
                            </div>
                            <div className="space-y-1">
                                <p className="text-sm font-medium">Kepada</p>
                                <p className="text-sm text-muted-foreground">{displayValue(auth?.user?.full_name)}</p>
                                <p className="text-sm">{displayValue(auth?.user?.email)}</p>
                            </div>
                            <div className="rounded-lg border bg-muted/30 p-4 text-center">
                                <p className="text-sm font-medium">Metode Pembayaran</p>
                                <Wallet className="mx-auto my-2 size-8 text-primary" aria-hidden="true" />
                                <p className="text-sm font-semibold">{displayValue(method?.name)}</p>

                                {qrcodeUrl && (
                                    <>
                                        <p className="mt-3 text-xs text-muted-foreground">SCAN QRIS INI :</p>
                                        <button
                                            type="button"
                                            className="mt-1 mx-auto block cursor-pointer"
                                            onClick={() => setShowQr(true)}
                                            aria-label={`Perbesar QR pembayaran deposit ${deposit.id}`}
                                        >
                                            <img
                                                src={qrcodeUrl}
                                                className="mx-auto w-full max-w-[304px] rounded-md border"
                                                alt={`QR pembayaran deposit ${deposit.id}`}
                                                width="304"
                                                height="236"
                                            />
                                        </button>
                                    </>
                                )}

                                {redirectUrl && (
                                    <Button asChild className="mt-3">
                                        <a href={redirectUrl} target="_blank" rel="noopener noreferrer">
                                            <Wallet className="size-4" aria-hidden="true" />
                                            Bayar Sekarang
                                        </a>
                                    </Button>
                                )}

                                <p className="mt-3 flex flex-wrap items-center justify-center gap-1 text-xs break-all">
                                    Reference: {displayValue(deposit.reference)}
                                    <Button
                                        type="button"
                                        size="icon"
                                        variant="secondary"
                                        className="size-6"
                                        aria-label="Salin reference"
                                        onClick={() => copyValue(deposit.reference)}
                                    >
                                        <Copy className="size-3" aria-hidden="true" />
                                    </Button>
                                </p>
                                <p className="flex flex-wrap items-center justify-center gap-1 text-xs">
                                    Jumlah: {formatRupiah(deposit.amount)}
                                    <Button
                                        type="button"
                                        size="icon"
                                        variant="secondary"
                                        className="size-6"
                                        aria-label="Salin jumlah"
                                        onClick={() => copyValue(deposit.amount)}
                                    >
                                        <Copy className="size-3" aria-hidden="true" />
                                    </Button>
                                </p>
                            </div>
                        </div>

                        <DataTable
                            columns={columns}
                            data={[deposit]}
                            card={false}
                            showSearch={false}
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            showColumnVisibility={false}
                            showToolbar={false}
                            storageKey="table_user_deposit_invoice"
                            getRowId={(row) => String(row.id)}
                        />

                        <div className="flex flex-col gap-4 border-t pt-4 sm:flex-row sm:items-start sm:justify-between">
                            <div className="space-y-1">
                                <Badge variant="secondary">{siteTitle}</Badge>
                                <p className="pt-2 text-sm font-medium">Catatan:</p>
                                <p className="text-sm whitespace-pre-line text-muted-foreground">
                                    {method?.description ? `${method.description}.` : '-'}
                                </p>
                            </div>
                            <div className="w-full space-y-1 text-sm sm:max-w-xs">
                                <div className="flex items-center justify-between gap-4">
                                    <span className="text-muted-foreground">Sub Total :</span>
                                    <span>{formatRupiah(deposit.amount)}</span>
                                </div>
                                <div className="flex items-center justify-between gap-4 text-base font-semibold">
                                    <span>Jumlah yang harus dibayar :</span>
                                    <span>{formatRupiah(deposit.amount)}</span>
                                </div>
                            </div>
                        </div>

                        <Separator />

                        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <p className="text-center text-sm text-muted-foreground sm:text-left">
                                Terima kasih.
                            </p>
                            {isPending && (
                                <Button
                                    type="button"
                                    variant="destructive"
                                    className="w-full sm:w-auto"
                                    onClick={() => setCancelOpen(true)}
                                >
                                    Batalkan Deposit
                                </Button>
                            )}
                        </div>
                    </CardContent>
                </Card>
            </div>

            {isPending && (
                <Dialog open={cancelOpen} onOpenChange={handleCancelOpenChange}>
                    <DialogContent className="sm:max-w-md">
                        <DialogHeader>
                            <DialogTitle>Batalkan Deposit #{deposit.id}</DialogTitle>
                            <DialogDescription>
                                Masukkan password akun Anda untuk membatalkan permintaan deposit Pending ini.
                            </DialogDescription>
                        </DialogHeader>
                        <form onSubmit={submitCancel} className="space-y-4">
                            <div className="space-y-2">
                                <Label htmlFor="cancel-password" isRequired>
                                    Password
                                </Label>
                                <Input
                                    type="password"
                                    id="cancel-password"
                                    name="password"
                                    value={data.password}
                                    onChange={(event) => setData('password', event.target.value)}
                                    autoComplete="current-password"
                                    autoFocus
                                />
                                {errors.password && (
                                    <p className="text-sm text-destructive">{errors.password}</p>
                                )}
                                {errors.deposit && (
                                    <p className="text-sm text-destructive">{errors.deposit}</p>
                                )}
                            </div>

                            <div className="flex flex-wrap justify-end gap-2">
                                <Button
                                    type="button"
                                    variant="secondary"
                                    onClick={() => handleCancelOpenChange(false)}
                                    disabled={processing}
                                >
                                    Tutup
                                </Button>
                                <Button type="submit" variant="destructive" disabled={processing}>
                                    {processing ? 'Mohon Tunggu...' : 'Batalkan Deposit'}
                                </Button>
                            </div>
                        </form>
                    </DialogContent>
                </Dialog>
            )}

            {qrcodeUrl && (
                <Dialog open={showQr} onOpenChange={setShowQr}>
                    <DialogContent className="sm:max-w-md">
                        <DialogHeader>
                            <DialogTitle>QRIS Pembayaran</DialogTitle>
                            <DialogDescription>
                                Scan QRIS berikut untuk menyelesaikan pembayaran deposit #{deposit.id}.
                            </DialogDescription>
                        </DialogHeader>
                        <div className="flex justify-center">
                            <img src={qrcodeUrl} alt="QRIS" className="max-h-[70vh] w-auto rounded-lg border" />
                        </div>
                    </DialogContent>
                </Dialog>
            )}
        </UserLayout>
    );
}
