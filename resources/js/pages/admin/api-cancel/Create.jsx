import { Link, usePage } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import ApiCancelForm from './Form.jsx';

export default function ApiCancelCreate({ apis = [] }) {
    const page = usePage();
    const pathname = (page.url ?? '').split('?')[0];
    const basePath = pathname.replace(/\/create$/, '');

    return (
        <AdminLayout title="Tambah API Cancel" breadcrumbs={[{ label: 'API Cancel', href: basePath }, { label: 'Tambah' }]}>
            <div className="mx-auto w-full max-w-5xl space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">Tambah API Cancel</h1>
                        <p className="mt-1 text-sm text-muted-foreground">Mapping endpoint upstream untuk satu Nama API.</p>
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
                        <CardTitle>Tambah API Cancel</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <ApiCancelForm apis={apis} basePath={basePath} />
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
