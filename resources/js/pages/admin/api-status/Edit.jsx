import { Link, usePage } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import ApiStatusForm from './Form.jsx';

export default function ApiStatusEdit({ item, apis = [], params = [] }) {
    const page = usePage();
    const basePath = (page.url ?? '/admin/api-status').split('/').slice(0, -2).join('/') || '/admin/api-status';

    return (
        <AdminLayout title="Edit API Status" breadcrumbs={[{ label: 'API Status', href: basePath }, { label: 'Edit' }]}>
            <div className="mx-auto w-full max-w-5xl space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">Edit API Status #{item?.id}</h1>
                        <p className="mt-1 text-sm text-muted-foreground">Ubah mapping endpoint upstream untuk Nama API terpilih.</p>
                    </div>
                    <Button variant="outline" asChild>
                        <Link href={basePath}>
                            <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                            Kembali
                        </Link>
                    </Button>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Edit API Status #{item?.id}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <ApiStatusForm apis={apis} item={item} params={params} basePath={basePath} />
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
