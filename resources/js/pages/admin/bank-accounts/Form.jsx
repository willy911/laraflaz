import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

const SECRET_COLUMNS = ['pin', 'otp', 'token', 'access_token'];
const SECRET_LABELS = {
    pin: 'PIN',
    otp: 'OTP',
    token: 'Token',
    access_token: 'Access Token',
};
const GATEWAY_OPTIONS = ['borneo_gateway', 'cekmutasi', 'gopay', 'ovo'];

function flashMessage(value) {
    if (typeof value === 'string') {
        return value;
    }

    return value?.msg ?? value?.message ?? null;
}

function FieldError({ errors, name }) {
    if (!errors?.[name]) {
        return null;
    }

    return <p className="text-sm text-destructive">{errors[name]}</p>;
}

export default function BankAccountForm({ bankAccount = null }) {
    const page = usePage();
    const errors = page.props?.errors ?? {};
    const isEdit = bankAccount !== null;
    const title = isEdit ? `Edit Akun Bank #${bankAccount.id}` : 'Tambah Akun Bank';
    const errorMessage = flashMessage(Object.values(errors)[0]);

    const gatewayOptions = [...GATEWAY_OPTIONS];
    if (bankAccount?.payment_gateway && !gatewayOptions.includes(bankAccount.payment_gateway)) {
        gatewayOptions.push(bankAccount.payment_gateway);
    }

    // Secret selalu mulai kosong: kosong pada update = pertahankan
    // nilai lama di server, nilai asli tidak pernah dimuat ke form.
    const { data, setData, post, put, processing } = useForm({
        type: bankAccount?.type ?? 'bank',
        name: bankAccount?.name ?? '',
        payment_gateway: bankAccount?.payment_gateway ?? 'borneo_gateway',
        username: bankAccount?.username ?? '',
        pin: '',
        otp: '',
        token: '',
        access_token: '',
    });

    function submit(event) {
        event.preventDefault();
        if (isEdit) {
            put(`/admin/bank-accounts/${bankAccount.id}`, { preserveScroll: true });
        } else {
            post('/admin/bank-accounts', { preserveScroll: true });
        }
    }

    return (
        <AdminLayout>
            <Head title={title} />

            <div className="mx-auto w-full max-w-3xl space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">{title}</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            PIN, OTP, token, dan access token tidak pernah ditampilkan. Biarkan kosong untuk mempertahankan
                            nilai tersimpan, atau isi dengan nilai baru untuk menggantinya.
                        </p>
                    </div>
                    <Button variant="outline" asChild>
                        <Link href="/admin/bank-accounts">
                            <ArrowLeft aria-hidden="true" />
                            Kembali
                        </Link>
                    </Button>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Data Akun Bank</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={submit} className="grid gap-4">
                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="grid gap-2">
                                    <Label htmlFor="bank-account-type">Tipe</Label>
                                    <select
                                        id="bank-account-type"
                                        value={data.type}
                                        onChange={(event) => setData('type', event.target.value)}
                                        className={SELECT_CLASS}
                                        aria-invalid={errors.type ? true : undefined}
                                    >
                                        <option value="bank">Bank</option>
                                        <option value="emoney">E-Money</option>
                                    </select>
                                    <FieldError errors={errors} name="type" />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="bank-account-gateway">Payment Gateway</Label>
                                    <select
                                        id="bank-account-gateway"
                                        value={data.payment_gateway}
                                        onChange={(event) => setData('payment_gateway', event.target.value)}
                                        className={SELECT_CLASS}
                                        aria-invalid={errors.payment_gateway ? true : undefined}
                                    >
                                        {gatewayOptions.map((gateway) => (
                                            <option key={gateway} value={gateway}>
                                                {gateway}
                                            </option>
                                        ))}
                                    </select>
                                    <FieldError errors={errors} name="payment_gateway" />
                                </div>
                            </div>

                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="grid gap-2">
                                    <Label htmlFor="bank-account-name">Nama</Label>
                                    <Input
                                        id="bank-account-name"
                                        type="text"
                                        value={data.name}
                                        onChange={(event) => setData('name', event.target.value)}
                                        aria-invalid={errors.name ? true : undefined}
                                    />
                                    <FieldError errors={errors} name="name" />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="bank-account-username">Username</Label>
                                    <Input
                                        id="bank-account-username"
                                        type="text"
                                        value={data.username}
                                        onChange={(event) => setData('username', event.target.value)}
                                        aria-invalid={errors.username ? true : undefined}
                                    />
                                    <FieldError errors={errors} name="username" />
                                </div>
                            </div>

                            <div className="grid gap-4 sm:grid-cols-2">
                                {SECRET_COLUMNS.map((column) => (
                                    <div key={column} className="grid gap-2">
                                        <Label htmlFor={`bank-account-${column}`} className="gap-2">
                                            {SECRET_LABELS[column]}
                                            {isEdit && bankAccount[`${column}_filled`] ? (
                                                <Badge variant="green">terisi</Badge>
                                            ) : null}
                                        </Label>
                                        <Input
                                            id={`bank-account-${column}`}
                                            type="password"
                                            autoComplete="new-password"
                                            value={data[column]}
                                            onChange={(event) => setData(column, event.target.value)}
                                            placeholder={
                                                isEdit && bankAccount[`${column}_filled`]
                                                    ? '••••••••'
                                                    : `Isi ${SECRET_LABELS[column].toLowerCase()}`
                                            }
                                            aria-invalid={errors[column] ? true : undefined}
                                        />
                                        <FieldError errors={errors} name={column} />
                                    </div>
                                ))}
                            </div>

                            <div className="flex flex-wrap items-center gap-2 pt-2">
                                <Button type="submit" disabled={processing}>
                                    {processing ? 'Menyimpan…' : 'Submit'}
                                </Button>
                                <Button variant="outline" asChild>
                                    <Link href="/admin/bank-accounts">Batal</Link>
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
