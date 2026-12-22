import { Link, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';

export default function ServiceCategoryEdit({ category }) {
    const page = usePage();
    const pathname = (page.url ?? '').split('?')[0];
    const basePath = pathname.replace(/\/\d+\/edit$/, '');


    const { data, setData, patch, processing, errors } = useForm({
        name: category?.name ?? '',
    });

    const submit = (event) => {
        event.preventDefault();
        patch(`${basePath}/${category.id}`);
    };

    return (
        <AdminLayout
            title={`Edit Kategori #${category?.id ?? ''}`}
            breadcrumbs={[{ label: 'Kategori Layanan', href: basePath }, { label: `#${category?.id ?? ''}` }, { label: 'Edit' }]}
        >
            <div className="mx-auto w-full max-w-3xl space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Edit Kategori Layanan #{category?.id}</h1>
                    <p className="mt-1 text-sm text-muted-foreground">Slug saat ini: {category?.slug ?? '-'}</p>
                </div>


                <Card>
                    <CardHeader>
                        <CardTitle>Data Kategori</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={submit} className="grid gap-4">
                            <div className="grid gap-2">
                                <Label htmlFor="name" isRequired>
                                    Nama
                                </Label>
                                <Input
                                    id="name"
                                    type="text"
                                    value={data.name}
                                    onChange={(event) => setData('name', event.target.value)}
                                    autoComplete="off"
                                    required
                                />
                                {errors.name && <p className="text-sm text-destructive">{errors.name}</p>}
                            </div>

                            <div className="flex flex-wrap items-center gap-2 pt-2">
                                <Button variant="outline" asChild>
                                    <Link href={basePath}>
                                        <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                                        Batal
                                    </Link>
                                </Button>
                                <Button type="submit" disabled={processing}>
                                    {processing ? 'Menyimpan…' : 'Submit'}
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
