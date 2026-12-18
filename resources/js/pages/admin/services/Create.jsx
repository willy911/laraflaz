import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import ServiceForm from './ServiceForm.jsx';

export default function ServiceCreate({ categories = [], providers = [] }) {
    return (
        <AdminLayout title="Tambah Layanan" breadcrumbs={[{ label: 'Layanan', href: '/admin/service' }, { label: 'Tambah' }]}>
            <div className="mx-auto w-full max-w-3xl space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Tambah Layanan</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Harga jual tersimpan = harga dasar + profit (semantik CI).
                    </p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Data Layanan</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <ServiceForm categories={categories} providers={providers} />
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
