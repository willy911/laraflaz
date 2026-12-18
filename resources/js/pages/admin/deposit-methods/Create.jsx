import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import DepositMethodForm from './DepositMethodForm.jsx';

export default function DepositMethodCreate() {
    const { data, setData, post, processing, errors } = useForm({
        name: '',
        type: 'manual',
        category: 'bank',
        rate: '',
        description: '',
        min_deposit: '',
        payment_gateway: '',
        payment_gateway_code: '',
        status: '1',
        image: null,
        pertama: [''],
        kedua: [''],
        rate_key: [''],
    });

    const submit = (event) => {
        event.preventDefault();
        post('/admin/deposit-method', { forceFormData: true });
    };

    return (
        <AdminLayout>
            <Head title="Tambah Metode Deposit" />

            <div className="space-y-6">
                <Button variant="outline" size="sm" asChild>
                    <Link href="/admin/deposit-method">
                        <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                        Kembali ke daftar metode
                    </Link>
                </Button>

                <Card>
                    <CardHeader>
                        <CardTitle>Tambah Metode Deposit</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <DepositMethodForm
                            data={data}
                            setData={setData}
                            errors={errors}
                            processing={processing}
                            submitLabel="Simpan Metode"
                            onSubmit={submit}
                        />
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
