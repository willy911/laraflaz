import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { Info, Megaphone, Wallet } from 'lucide-react';

import { Alert, AlertDescription, AlertTitle } from '../../../components/ui/alert.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '../../../components/ui/dialog.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import UserLayout from '../../../Layouts/UserLayout.jsx';
import { cn, formatInteger, formatRupiah } from '../../../lib/utils.js';

function methodImageSrc(image) {
    if (!image) {
        return null;
    }

    const value = String(image);
    if (value.startsWith('http://') || value.startsWith('https://') || value.startsWith('/')) {
        return value;
    }

    return `/${value}`;
}

const CATEGORY_ORDER = ['qris', 'va', 'bank', 'emoney', 'pulsa', 'mart', 'usd'];

const CATEGORY_LABELS = {
    qris: 'QR Code',
    va: 'Virtual Account',
    bank: 'Bank',
    emoney: 'E-Wallet',
    pulsa: 'Pulsa',
    mart: 'Convenience Store',
    usd: 'USD',
};

const INFO_CONTENT_CLASS =
    'text-sm leading-relaxed text-muted-foreground [&_p]:mb-2 [&_ul]:mb-2 [&_ul]:list-disc [&_ul]:pl-5 [&_ol]:mb-2 [&_ol]:list-decimal [&_ol]:pl-5 [&_li]:mb-1 [&_strong]:font-semibold [&_b]:font-semibold [&_a]:text-primary [&_a]:underline';

function categoryLabel(key, raw) {
    if (!raw) {
        return 'Lainnya';
    }

    if (CATEGORY_LABELS[key]) {
        return CATEGORY_LABELS[key];
    }

    return raw.charAt(0).toUpperCase() + raw.slice(1);
}

function groupMethodsByCategory(methods) {
    const groups = new Map();

    methods.forEach((method) => {
        const raw = String(method.category ?? '').trim();
        const key = raw.toLowerCase();

        if (!groups.has(key)) {
            groups.set(key, { key, label: categoryLabel(key, raw), methods: [] });
        }

        groups.get(key).methods.push(method);
    });

    const ordered = [];

    CATEGORY_ORDER.forEach((key) => {
        if (groups.has(key)) {
            ordered.push(groups.get(key));
            groups.delete(key);
        }
    });

    groups.forEach((group, key) => {
        if (key !== '') {
            ordered.push(group);
        }
    });

    if (groups.has('')) {
        ordered.push(groups.get(''));
    }

    return ordered;
}

function isPulsaMethod(method) {
    return String(method?.category ?? '').toLowerCase().includes('pulsa');
}

function formatBonusPercent(rateKey) {
    const rate = Number(rateKey);

    if (!Number.isFinite(rate)) {
        return '0';
    }

    return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format((rate - 1) * 100);
}

function computeSaldo(method, amountInput) {
    if (!method) {
        return 0;
    }

    const amount = Number(amountInput);

    if (amountInput === '' || amountInput === null || amountInput === undefined || !Number.isFinite(amount) || amount <= 0) {
        return 0;
    }

    let rate = Number(method.rate || 1);
    const params = Array.isArray(method.params) ? method.params : [];

    for (const param of params) {
        const pertama = Number(param.pertama);
        const kedua = Number(param.kedua);
        const rateKey = Number(param.rate_key);

        if (!Number.isFinite(pertama) || !Number.isFinite(kedua) || !Number.isFinite(rateKey)) {
            continue;
        }

        if (amount >= pertama && amount <= kedua) {
            rate = rateKey;
            break;
        }
    }

    return Math.round(rate * amount);
}

function MethodCardBody({ method }) {
    const image = methodImageSrc(method.image);
    const offline = method.status === 0;

    return (
        <>
            <div className="flex items-start gap-3">
                {image ? (
                    <img
                        src={image}
                        width={56}
                        height={56}
                        alt={method.name}
                        className="h-14 w-14 shrink-0 object-contain"
                    />
                ) : (
                    <div className="flex h-14 w-14 shrink-0 items-center justify-center rounded-md bg-muted text-muted-foreground">
                        <Wallet className="size-6" aria-hidden="true" />
                    </div>
                )}
                <div className="min-w-0 flex-1">
                    <p className="font-semibold break-words">{method.name}</p>
                    <p className="text-xs text-muted-foreground">
                        Minimal Deposit: {formatRupiah(method.min_deposit)}
                    </p>
                    <p className="text-xs text-muted-foreground">Jadwal Online: 24 Jam</p>
                </div>
            </div>
            <span
                className={cn(
                    'mt-3 block w-full rounded-md py-1.5 text-center text-sm font-medium',
                    offline ? 'bg-muted text-muted-foreground' : 'bg-emerald-500 text-white',
                )}
            >
                {offline ? 'Offline' : 'Online [24 Jam]'}
            </span>
        </>
    );
}

export default function DepositNew({ methods = [], pendingDeposit = null }) {
    const page = usePage();
    const { websiteConfig } = page.props;

    const depositInfoRaw = websiteConfig?.deposit_info;
    const depositInfo = typeof depositInfoRaw === 'string' ? depositInfoRaw : '';
    const hasDepositInfo = depositInfo.trim() !== '';
    const depositInfoType = websiteConfig?.deposit_info_type ?? '';
    const showInfoSidebar = hasDepositInfo && depositInfoType !== 'modal';
    const showInfoModal = hasDepositInfo && depositInfoType === 'modal';

    const { data, setData, post, processing, errors, clearErrors } = useForm({
        method_id: '',
        amount: '',
        phone_number: '',
    });

    const selectedMethod = methods.find((method) => String(method.id) === String(data.method_id));
    const groups = groupMethodsByCategory(methods);
    const bonusParams = (selectedMethod?.params ?? []).filter((param) => param.type === 'custom');
    const description = typeof selectedMethod?.description === 'string' ? selectedMethod.description.trim() : '';
    const showPhone = isPulsaMethod(selectedMethod);
    const saldo = selectedMethod ? computeSaldo(selectedMethod, data.amount) : 0;

    const pickMethod = (method) => {
        setData('method_id', String(method.id));
        clearErrors('method_id');
    };

    const submit = (event) => {
        event.preventDefault();
        post('/deposit');
    };

    return (
        <UserLayout>
            <Head title="Deposit" />

            <div className="space-y-6">
                {pendingDeposit && (
                    <Alert className="border-amber-200 bg-amber-50 text-amber-900">
                        <Megaphone className="size-4" aria-hidden="true" />
                        <AlertTitle>Deposit Pending</AlertTitle>
                        <AlertDescription className="text-amber-900/90">
                            <p className="mb-1">
                                Anda memiliki deposit Pending #{pendingDeposit.id}, selesaikan atau batalkan terlebih
                                dahulu.
                                {pendingDeposit.amount ? ` Jumlah: ${formatRupiah(pendingDeposit.amount)}.` : ''}
                            </p>
                            <p className="mb-0">
                                <Link
                                    href={`/deposit/${pendingDeposit.id}/invoice`}
                                    className="font-medium underline underline-offset-4"
                                >
                                    Lihat invoice deposit Pending
                                </Link>
                            </p>
                        </AlertDescription>
                    </Alert>
                )}

                <div className="grid gap-6 lg:grid-cols-3">
                    <div className={cn('min-w-0 space-y-6', showInfoSidebar ? 'lg:col-span-2' : 'lg:col-span-3')}>
                        <Card>
                            <CardHeader className={cn(showInfoModal && 'flex-row items-center justify-between space-y-0')}>
                                <CardTitle className="flex items-center gap-2 text-base font-semibold">
                                    <Wallet className="size-4" aria-hidden="true" />
                                    Deposit
                                </CardTitle>
                                {showInfoModal && (
                                    <Dialog>
                                        <DialogTrigger asChild>
                                            <Button type="button" size="sm" variant="outline">
                                                <Info className="size-4" aria-hidden="true" />
                                                Cara Deposit
                                            </Button>
                                        </DialogTrigger>
                                        <DialogContent className="sm:max-w-2xl">
                                            <DialogHeader>
                                                <DialogTitle className="flex items-center gap-2 font-semibold">
                                                    <Info className="size-4" aria-hidden="true" />
                                                    Cara Deposit
                                                </DialogTitle>
                                            </DialogHeader>
                                            <div
                                                className={cn(
                                                    INFO_CONTENT_CLASS,
                                                    'max-h-[60vh] overflow-y-auto pr-1',
                                                )}
                                                dangerouslySetInnerHTML={{ __html: depositInfo }}
                                            />
                                            <div className="mt-4 flex justify-end">
                                                <DialogClose asChild>
                                                    <Button type="button" variant="secondary">
                                                        Tutup
                                                    </Button>
                                                </DialogClose>
                                            </div>
                                        </DialogContent>
                                    </Dialog>
                                )}
                            </CardHeader>
                            <CardContent>
                                <form
                                    method="post"
                                    id="main-form"
                                    onSubmit={submit}
                                    className="grid min-w-0 grid-cols-1 gap-4"
                                >
                                    {!selectedMethod ? (
                                        <div className="space-y-4">
                                            <div id="method" className="space-y-4">
                                                {methods.length === 0 ? (
                                                    <div className="rounded-lg border border-dashed p-6 text-center text-sm text-muted-foreground">
                                                        Metode pembayaran tidak tersedia.
                                                    </div>
                                                ) : (
                                                    groups.map((group) => (
                                                        <div key={group.key || 'lainnya'} className="space-y-2">
                                                            <p className="text-sm font-medium">{group.label}</p>
                                                            <div className="space-y-3">
                                                                {group.methods.map((method) => (
                                                                    <button
                                                                        key={method.id}
                                                                        type="button"
                                                                        onClick={() => pickMethod(method)}
                                                                        className="w-full rounded-xl border bg-card p-4 text-left transition-colors hover:border-primary/60"
                                                                    >
                                                                        <MethodCardBody method={method} />
                                                                    </button>
                                                                ))}
                                                            </div>
                                                        </div>
                                                    ))
                                                )}
                                            </div>
                                            {errors.method_id && (
                                                <p className="text-sm text-destructive">{errors.method_id}</p>
                                            )}
                                        </div>
                                    ) : (
                                        <div className="space-y-4">
                                            <div id="method" className="space-y-4">
                                                <div className="rounded-xl border border-primary/40 bg-card p-4">
                                                    <MethodCardBody method={selectedMethod} />
                                                </div>

                                                {description !== '' && description !== '-' && (
                                                    <div className="rounded-lg border bg-muted/40 p-3 text-sm whitespace-pre-line">
                                                        {selectedMethod.description}
                                                    </div>
                                                )}

                                                {bonusParams.length > 0 && (
                                                    <div className="overflow-x-auto">
                                                        <table className="w-full border-collapse text-sm">
                                                            <tbody>
                                                                <tr>
                                                                    <th
                                                                        colSpan={2}
                                                                        className="border bg-muted/50 p-2 text-center font-semibold"
                                                                    >
                                                                        Bonus Deposit
                                                                    </th>
                                                                </tr>
                                                                <tr>
                                                                    <th className="border bg-muted/50 p-2 text-left font-semibold">
                                                                        Jumlah Deposit (Minimal)
                                                                    </th>
                                                                    <th className="w-1/3 border bg-muted/50 p-2 text-left font-semibold">
                                                                        Bonus
                                                                    </th>
                                                                </tr>
                                                                {bonusParams.map((param, index) => (
                                                                    <tr key={index}>
                                                                        <td className="border p-2">
                                                                            {formatRupiah(param.pertama)}
                                                                        </td>
                                                                        <td className="border p-2">
                                                                            {formatBonusPercent(param.rate_key)}%
                                                                        </td>
                                                                    </tr>
                                                                ))}
                                                            </tbody>
                                                        </table>
                                                    </div>
                                                )}
                                            </div>

                                            {showPhone && (
                                                <div className="space-y-2" id="input_phone">
                                                    <Label htmlFor="phone_number" isRequired>
                                                        Nomor Telepon Pengirim
                                                    </Label>
                                                    <Input
                                                        type="text"
                                                        id="phone_number"
                                                        name="phone_number"
                                                        value={data.phone_number}
                                                        onChange={(event) => setData('phone_number', event.target.value)}
                                                        autoComplete="tel"
                                                    />
                                                    <p className="text-xs text-muted-foreground">
                                                        Contoh: 62812621XXX
                                                    </p>
                                                    {errors.phone_number && (
                                                        <p className="text-sm text-destructive">{errors.phone_number}</p>
                                                    )}
                                                </div>
                                            )}

                                            <div className="grid gap-4 sm:grid-cols-2">
                                                <div className="space-y-2">
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <Label htmlFor="amount">Jumlah Deposit</Label>
                                                        <span
                                                            id="min_deposit"
                                                            className="text-xs text-muted-foreground"
                                                        >
                                                            Minimal: Rp {formatInteger(selectedMethod.min_deposit)}
                                                        </span>
                                                    </div>
                                                    <div className="flex [&>div]:flex-1">
                                                        <span className="inline-flex items-center rounded-l-md border border-r-0 bg-muted px-3 text-sm text-muted-foreground">
                                                            Rp
                                                        </span>
                                                        <Input
                                                            type="number"
                                                            className="rounded-l-none"
                                                            id="amount"
                                                            name="amount"
                                                            min="1"
                                                            maxLength={13}
                                                            value={data.amount}
                                                            onChange={(event) => setData('amount', event.target.value)}
                                                            placeholder={`Minimal ${formatRupiah(selectedMethod.min_deposit)}`}
                                                        />
                                                    </div>
                                                    {errors.amount && (
                                                        <p className="text-sm text-destructive">{errors.amount}</p>
                                                    )}
                                                </div>
                                                <div className="space-y-2">
                                                    <Label>Saldo Didapat</Label>
                                                    <div className="flex">
                                                        <span className="inline-flex items-center rounded-l-md border border-r-0 bg-muted px-3 text-sm text-muted-foreground">
                                                            Rp
                                                        </span>
                                                        <div
                                                            id="get_balance"
                                                            className="flex h-9 w-full items-center rounded-r-md border bg-muted/40 px-3 text-sm"
                                                        >
                                                            {formatInteger(saldo)}
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                                <Button
                                                    type="button"
                                                    variant="secondary"
                                                    onClick={() => {
                                                        setData('method_id', '');
                                                        setData('phone_number', '');
                                                    }}
                                                >
                                                    Ganti Metode Pembayaran
                                                </Button>
                                                <Button type="submit" disabled={processing}>
                                                    {processing ? 'Mohon Tunggu...' : 'Lanjutkan'}
                                                </Button>
                                            </div>
                                        </div>
                                    )}
                                </form>
                            </CardContent>
                        </Card>
                    </div>

                    {showInfoSidebar && (
                        <div className="min-w-0 space-y-6">
                            <Card>
                                <CardHeader>
                                    <CardTitle className="flex items-center gap-2 text-base font-semibold">
                                        <Info className="size-4" aria-hidden="true" />
                                        Informasi
                                    </CardTitle>
                                </CardHeader>
                                <CardContent>
                                    <div
                                        className={INFO_CONTENT_CLASS}
                                        dangerouslySetInnerHTML={{ __html: depositInfo }}
                                    />
                                </CardContent>
                            </Card>
                        </div>
                    )}
                </div>
            </div>
        </UserLayout>
    );
}
