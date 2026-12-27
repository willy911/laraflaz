import { useState } from 'react';
import { Link, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, Check } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import CategoryCombobox from '../../../components/fetch-service/CategoryCombobox.jsx';
import Combobox from '../../../components/order/combobox.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Label } from '../../../components/ui/label.jsx';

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
                                <CategoryCombobox
                                    id="category"
                                    options={serviceCategories}
                                    value={categoryId}
                                    onChange={(value) => {
                                        setCategoryId(value);
                                        setData('service_id', '');
                                    }}
                                    placeholder="Pilih kategori..."
                                    searchPlaceholder="Cari kategori..."
                                    emptyText="Kategori tidak ditemukan."
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="service_id" isRequired>
                                    Layanan
                                </Label>
                                <Combobox
                                    id="service_id"
                                    options={visibleServices.map((service) => ({
                                        value: String(service.id),
                                        label: `${service.id} - ${service.name}`,
                                    }))}
                                    value={String(data.service_id ?? '')}
                                    onChange={(value) => setData('service_id', value)}
                                    disabled={!categoryId}
                                    placeholder={categoryId ? 'Pilih layanan...' : 'Pilih kategori dahulu'}
                                    searchPlaceholder="Cari layanan..."
                                    emptyText={categoryId ? 'Layanan tidak ditemukan.' : 'Pilih kategori dahulu.'}
                                    className={errors.service_id ? 'border-destructive' : ''}
                                />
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
