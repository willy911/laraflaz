import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import DepositMethodForm from './DepositMethodForm.jsx';

// Logo CI: <img src="base_url(image)" width="80">; di Laravel path disk public -> /storage/<path>.
function logoSrc(image) {
    if (!image) {
        return null;
    }

    return /^https?:\/\//.test(image) || image.startsWith('/') ? image : `/storage/${image}`;
}

export default function DepositMethodEdit({ method, params = [] }) {
    const { data, setData, post, processing, errors } = useForm({
        name: method?.name ?? '',
        type: method?.type ?? 'manual',
        category: method?.category ?? 'bank',
        rate: method?.rate ?? '',
        description: method?.description ?? '',
        min_deposit: method?.min_deposit ?? '',
        payment_gateway: method?.payment_gateway ?? '',
        payment_gateway_code: method?.payment_gateway_code ?? '',
        status: String(method?.status ?? 1),
        image: null,
        pertama: params.length > 0 ? params.map((row) => row.pertama ?? '') : [''],
        kedua: params.length > 0 ? params.map((row) => row.kedua ?? '') : [''],
        rate_key: params.length > 0 ? params.map((row) => row.rate_key ?? '') : [''],
        _method: 'put',
    });

    if (!method) {
        return (
            <AdminLayout>
                <Head title="Edit Metode Deposit" />
                <p className="text-sm text-muted-foreground">Metode deposit tidak ditemukan.</p>
            </AdminLayout>
        );
    }

    const submit = (event) => {
        event.preventDefault();
        post(`/admin/deposit-method/${method.id}`, { forceFormData: true });
    };

    return (
        <AdminLayout>
            <Head title={`Edit Metode Deposit #${method.id}`} />

            <div className="space-y-6">
                <Button variant="outline" size="sm" asChild>
                    <Link href="/admin/deposit-method">
                        <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                        Kembali ke daftar metode
                    </Link>
                </Button>

                <Card>
                    <CardHeader>
                        <CardTitle>Edit Metode Deposit #{method.id}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        {logoSrc(method.image) && (
                            <div className="mb-4">
                                <p className="mb-1 text-sm font-medium">Preview Image</p>
                                <img src={logoSrc(method.image)} alt={method.name ?? ''} width="80" className="max-h-20 object-contain" />
                                <p className="mt-1 text-xs break-all text-muted-foreground">{method.image}</p>
                            </div>
                        )}
                        <DepositMethodForm
                            data={data}
                            setData={setData}
                            errors={errors}
                            processing={processing}
                            submitLabel="Perbarui Metode"
                            onSubmit={submit}
                        />
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
