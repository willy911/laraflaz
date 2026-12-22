import { useState } from 'react';
import { Link, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, Check } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Label } from '../../../components/ui/label.jsx';

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export default function ServiceRecommendedEdit({ recommendation, serviceCategories = [], services = [] }) {
    const page = usePage();
    const pathname = (page.url ?? '').split('?')[0];
    const basePath = pathname.replace(/\/\d+\/edit$/, '');


    const currentService = services.find((service) => String(service.id) === String(recommendation?.service_id ?? ''));
    const [categoryId, setCategoryId] = useState(currentService ? String(currentService.service_category_id) : '');
    const visibleServices = categoryId
        ? services.filter((service) => String(service.service_category_id) === String(categoryId))
        : [];

    const { data, setData, patch, processing, errors } = useForm({
        service_id: recommendation?.service_id ?? '',
    });

    const submit = (event) => {
        event.preventDefault();
        patch(`${basePath}/${recommendation.id}`);
    };

    return (
        <AdminLayout
            title={`Edit Layanan Rekomendasi #${recommendation?.id ?? ''}`}
            breadcrumbs={[
                { label: 'Layanan Rekomendasi', href: basePath },
                { label: `#${recommendation?.id ?? ''}` },
                { label: 'Edit' },
            ]}
        >
            <div className="mx-auto w-full max-w-3xl space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">
                        Edit Layanan Rekomendasi #{recommendation?.id ?? ''}
                    </h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Layanan saat ini:{' '}
                        <span className="font-medium text-foreground">
                            {recommendation?.service_name ?? `#${recommendation?.service_id ?? '-'}`}
                        </span>
                    </p>
                </div>


                <Card>
                    <CardHeader>
                        <CardTitle>Pilih Layanan</CardTitle>
                        <CardDescription>Ganti layanan rekomendasi bila diperlukan.</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={submit} className="grid gap-4">
                            <div className="grid gap-2">
                                <Label htmlFor="category" isRequired>
                                    Kategori
                                </Label>
                                <select
                                    id="category"
                                    className={SELECT_CLASS}
                                    value={categoryId}
                                    onChange={(event) => {
                                        setCategoryId(event.target.value);
                                        setData('service_id', '');
                                    }}
                                >
                                    <option value="">Pilih...</option>
                                    {serviceCategories.map((category) => (
                                        <option key={category.id} value={category.id}>
                                            {category.name}
                                        </option>
                                    ))}
                                </select>
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="service_id" isRequired>
                                    Layanan
                                </Label>
                                <select
                                    id="service_id"
                                    className={SELECT_CLASS}
                                    value={String(data.service_id ?? '')}
                                    onChange={(event) => setData('service_id', event.target.value)}
                                    disabled={!categoryId}
                                    required
                                    aria-invalid={errors.service_id ? true : undefined}
                                >
                                    <option value="">{categoryId ? 'Pilih...' : 'Pilih kategori dahulu'}</option>
                                    {visibleServices.map((service) => (
                                        <option key={service.id} value={service.id}>
                                            {service.id} - {service.name}
                                        </option>
                                    ))}
                                </select>
                                {errors.service_id && <p className="text-sm text-destructive">{errors.service_id}</p>}
                            </div>

                            <div className="flex flex-wrap items-center gap-2 pt-2">
                                <Button type="submit" disabled={processing}>
                                    <Check aria-hidden="true" />
                                    {processing ? 'Menyimpan…' : 'Submit'}
                                </Button>
                                <Button variant="outline" asChild>
                                    <Link href={basePath}>
                                        <ArrowLeft aria-hidden="true" />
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
