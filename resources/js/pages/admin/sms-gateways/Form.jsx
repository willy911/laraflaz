import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Textarea } from '../../../components/ui/textarea.jsx';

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

export default function SmsGatewayForm({ smsGateway = null, secretColumns = [] }) {
    const page = usePage();
    const errors = page.props?.errors ?? {};
    const isEdit = smsGateway !== null;
    const title = isEdit ? `Edit SMS Gateway #${smsGateway.id}` : 'Tambah SMS Gateway';
    const errorMessage = flashMessage(Object.values(errors)[0]);

    // Secret selalu mulai kosong dan tidak pernah dimuat dari props:
    // kosong pada update berarti pertahankan nilai lama di server.
    const initialData = {
        target: smsGateway?.target ?? '',
        msg: smsGateway?.msg ?? '',
    };
    secretColumns.forEach((column) => {
        initialData[column] = '';
    });

    const { data, setData, post, put, processing } = useForm(initialData);

    function submit(event) {
        event.preventDefault();
        if (isEdit) {
            put(`/admin/sms-gateways/${smsGateway.id}`, { preserveScroll: true });
        } else {
            post('/admin/sms-gateways', { preserveScroll: true });
        }
    }

    return (
        <AdminLayout>
            <Head title={title} />

            <div className="mx-auto w-full max-w-3xl space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">{title}</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Nilai secret tidak pernah ditampilkan. Biarkan kosong untuk mempertahankan nilai tersimpan, atau isi
                        dengan nilai baru untuk menggantinya.
                    </p>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Data SMS Gateway</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={submit} className="grid gap-4">
                            <div className="grid gap-2">
                                <Label htmlFor="sms-gateway-target">Target</Label>
                                <Input
                                    id="sms-gateway-target"
                                    type="text"
                                    value={data.target}
                                    onChange={(event) => setData('target', event.target.value)}
                                    aria-invalid={errors.target ? true : undefined}
                                />
                                <FieldError errors={errors} name="target" />
                            </div>

                            {secretColumns.map((column) => (
                                <div key={column} className="grid gap-2">
                                    <Label htmlFor={`sms-gateway-${column}`} className="gap-2">
                                        {column}
                                        {isEdit && smsGateway[`${column}_filled`] ? <Badge variant="green">terisi</Badge> : null}
                                    </Label>
                                    <Input
                                        id={`sms-gateway-${column}`}
                                        type="password"
                                        autoComplete="new-password"
                                        value={data[column] ?? ''}
                                        onChange={(event) => setData(column, event.target.value)}
                                        placeholder={
                                            isEdit && smsGateway[`${column}_filled`] ? '••••••••' : `Isi ${column}`
                                        }
                                        aria-invalid={errors[column] ? true : undefined}
                                    />
                                    <FieldError errors={errors} name={column} />
                                </div>
                            ))}

                            <div className="grid gap-2">
                                <Label htmlFor="sms-gateway-msg">Pesan</Label>
                                <Textarea
                                    id="sms-gateway-msg"
                                    value={data.msg}
                                    onChange={(event) => setData('msg', event.target.value)}
                                    rows="4"
                                    aria-invalid={errors.msg ? true : undefined}
                                />
                                <FieldError errors={errors} name="msg" />
                            </div>

                            <div className="flex flex-wrap items-center gap-2 pt-2">
                                <Button type="submit" disabled={processing}>
                                    {processing ? 'Menyimpan…' : 'Submit'}
                                </Button>
                                <Button variant="outline" asChild>
                                    <Link href="/admin/sms-gateways">
                                        <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                                        Batal
                                    </Link>
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
