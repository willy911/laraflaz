import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import ServiceForm from './ServiceForm.jsx';

export default function ServiceEdit({ service, categories = [], providers = [] }) {
    return (
        <AdminLayout
            title={`Edit Layanan #${service?.id ?? ''}`}
            breadcrumbs={[{ label: 'Layanan', href: '/admin/service' }, { label: `#${service?.id ?? ''}` }, { label: 'Edit' }]}
        >
            <div className="mx-auto w-full max-w-3xl space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Edit Layanan #{service?.id}</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Harga dasar + profit menjadi harga jual tersimpan (semantik CI).
                    </p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Data Layanan</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <ServiceForm service={service} categories={categories} providers={providers} />
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
