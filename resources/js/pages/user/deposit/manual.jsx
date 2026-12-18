import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { Copy, Info, Megaphone, Wallet } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';

import { Alert, AlertDescription } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Separator } from '../../../components/ui/separator.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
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

export default function DepositManual({ deposit, status_url: statusUrl, confirm_url: confirmUrl }) {
    const { websiteConfig, auth } = usePage().props;

    const [status, setStatus] = useState(deposit?.status ?? null);

    const { data, setData, post, processing, errors } = useForm({
        password: '',
    });

    useEffect(() => {
        if (!deposit || !statusUrl) {
            return undefined;
        }

        let active = true;

        const checkStatus = async () => {
            try {
                const response = await fetch(statusUrl, {
                    method: 'GET',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    credentials: 'same-origin',
                });

                if (!response.ok) {
                    return;
                }

                const payload = await response.json();

                if (active && payload && !payload.error && typeof payload.status === 'string') {
                    setStatus(payload.status);
                }
            } catch {
                // Polling bersifat best-effort; kegagalan jaringan diabaikan.
            }
        };

        checkStatus();
        const timer = window.setInterval(checkStatus, 5000);

        return () => {
            active = false;
            window.clearInterval(timer);
        };
    }, [deposit, statusUrl]);

    if (!deposit) {
        return (
            <UserLayout>
                <Head title="Deposit Manual" />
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

    const method = deposit.method ?? null;
    const isPending = status === 'Pending';
    const canConfirm = Boolean(deposit.can_confirm) && isPending;
    const siteTitle = websiteConfig?.title || 'Flazpedia';
    const statusVariant = STATUS_VARIANTS[status] ?? 'secondary';

    const submit = (event) => {
        event.preventDefault();
        post(confirmUrl);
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

    return (
        <UserLayout>
            <Head title={`Deposit Manual #${deposit.id}`} />

            <div className="space-y-6">
                <Card>
                    <CardHeader className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                        <div className="space-y-1">
                            <CardTitle className="text-2xl font-bold text-primary">{siteTitle}</CardTitle>
                            <CardDescription>
                                Transfer sesuai nominal di bawah ini, lalu konfirmasi pembayaran Anda.
                            </CardDescription>
                        </div>
                        <div className="space-y-1 sm:text-right">
                            <p className="text-xs font-medium tracking-wider text-muted-foreground uppercase">Invoice</p>
                            <p className="text-sm">No : #{deposit.id}</p>
                            <p className="text-sm text-muted-foreground">{displayValue(deposit.created_at)}</p>
                            <p className="text-xl font-semibold text-emerald-600">{formatRupiah(deposit.amount)}</p>
                            <div id="status-deposit" className="pt-1">
                                <Badge variant={statusVariant} className="uppercase">
                                    {String(displayValue(status)).toUpperCase()}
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
                                <p className="mt-2 flex flex-wrap items-center justify-center gap-1 text-xs break-all">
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
                                    Nominal Transfer: {formatRupiah(deposit.amount)}
                                    <Button
                                        type="button"
                                        size="icon"
                                        variant="secondary"
                                        className="size-6"
                                        aria-label="Salin nominal"
                                        onClick={() => copyValue(deposit.amount)}
                                    >
                                        <Copy className="size-3" aria-hidden="true" />
                                    </Button>
                                </p>
                            </div>
                        </div>

                        <div className="rounded-lg border bg-muted/30 p-4">
                            <p className="text-sm font-medium">Instruksi Transfer</p>
                            <p className="mt-1 text-sm whitespace-pre-line text-muted-foreground">
                                {method?.description ? method.description : '-'}
                            </p>
                        </div>

                        <div className="overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>ID</TableHead>
                                        <TableHead>Jumlah</TableHead>
                                        <TableHead>Saldo Didapat</TableHead>
                                        <TableHead className="text-right">Total</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    <TableRow>
                                        <TableCell className="font-medium">{deposit.id}</TableCell>
                                        <TableCell>{formatRupiah(deposit.amount)}</TableCell>
                                        <TableCell>{formatRupiah(deposit.balance)}</TableCell>
                                        <TableCell className="text-right">{formatRupiah(deposit.amount)}</TableCell>
                                    </TableRow>
                                </TableBody>
                            </Table>
                        </div>

                        <Alert className="border-amber-200 bg-amber-50 text-amber-900">
                            <Megaphone className="size-4" aria-hidden="true" />
                            <AlertDescription className="text-amber-900/90">
                                Pastikan nominal transfer <strong>tepat</strong> sebesar{' '}
                                {formatRupiah(deposit.amount)} agar pembayaran dapat terverifikasi otomatis.
                            </AlertDescription>
                        </Alert>

                        <Separator />

                        <p className="text-center text-sm text-muted-foreground">Terima kasih.</p>
                    </CardContent>
                </Card>

                {canConfirm && (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Konfirmasi Sudah Transfer</CardTitle>
                            <CardDescription>
                                Masukkan password akun Anda. Sistem akan mencocokkan mutasi masuk sebesar nominal
                                deposit.
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <form method="post" id="main-form" onSubmit={submit} className="space-y-4">
                                <div className="space-y-2">
                                    <Label htmlFor="confirm-password" isRequired>
                                        Password
                                    </Label>
                                    <Input
                                        type="password"
                                        id="confirm-password"
                                        name="password"
                                        value={data.password}
                                        onChange={(event) => setData('password', event.target.value)}
                                        autoComplete="current-password"
                                    />
                                    {errors.password && (
                                        <p className="text-sm text-destructive">{errors.password}</p>
                                    )}
                                </div>

                                <div className="flex flex-wrap justify-end gap-2">
                                    <Button
                                        type="reset"
                                        variant="destructive"
                                        onClick={() => setData('password', '')}
                                    >
                                        Reset
                                    </Button>
                                    <Button
                                        type="submit"
                                        variant="default"
                                        className="bg-emerald-600 text-white hover:bg-emerald-700"
                                        disabled={processing}
                                    >
                                        {processing ? 'Mohon Tunggu...' : 'Konfirmasi Pembayaran'}
                                    </Button>
                                </div>
                            </form>
                        </CardContent>
                    </Card>
                )}

                {!canConfirm && isPending && (
                    <Alert>
                        <Info className="size-4" aria-hidden="true" />
                        <AlertDescription>
                            Konfirmasi otomatis belum tersedia untuk metode ini. Pembayaran akan diverifikasi oleh
                            admin; status pada halaman ini diperbarui otomatis.
                        </AlertDescription>
                    </Alert>
                )}

                <div className="flex flex-wrap items-center gap-3 text-sm">
                    <Link
                        href={`/deposit/${deposit.id}/invoice`}
                        className="font-medium text-primary underline-offset-4 hover:underline"
                    >
                        Lihat invoice
                    </Link>
                    <span className="text-muted-foreground">·</span>
                    <Link
                        href="/deposit/history"
                        className="font-medium text-primary underline-offset-4 hover:underline"
                    >
                        Riwayat deposit
                    </Link>
                </div>
            </div>
        </UserLayout>
    );
}
