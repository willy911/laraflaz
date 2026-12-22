import { Link, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, Check } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';

function imageSrc(image) {
    if (!image) {
        return null;
    }

    if (image.startsWith('http://') || image.startsWith('https://') || image.startsWith('/')) {
        return image;
    }

    return image.startsWith('assets/') ? `/${image}` : `/storage/${image}`;
}

export default function BannerEdit({ banner }) {
    const page = usePage();
    const pathname = (page.url ?? '').split('?')[0];
    const basePath = pathname.replace(/\/\d+\/edit$/, '');

    const { data, setData, post, processing, errors } = useForm({
        url: banner?.url ?? '',
        image: null,
        _method: 'put',
    });

    const submit = (event) => {
        event.preventDefault();
        post(`${basePath}/${banner.id}`, { forceFormData: true });
    };

    return (
        <AdminLayout
            title={`Edit Banner #${banner?.id ?? ''}`}
            breadcrumbs={[{ label: 'Banner', href: basePath }, { label: `#${banner?.id ?? ''}` }, { label: 'Edit' }]}
        >
            <div className="mx-auto w-full max-w-3xl space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">
                        Edit Banner #{banner?.id ?? ''}
                    </h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Kosongkan gambar untuk mempertahankan gambar saat ini.
                    </p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Data Banner</CardTitle>
                        <CardDescription>Perbarui URL tujuan atau ganti gambar banner.</CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-5">
                        {imageSrc(banner?.image) && (
                            <div className="grid gap-2">
                                <p className="text-sm text-muted-foreground">
                                    Gambar saat ini:{' '}
                                    <span className="font-medium text-foreground">{banner.image}</span>
                                </p>
                                <img
                                    src={imageSrc(banner.image)}
                                    alt={`Banner ${banner.id}`}
                                    className="h-40 w-auto max-w-[400px] rounded-md border object-cover"
                                />
                            </div>
                        )}

                        <form onSubmit={submit} className="grid gap-4">
                            <div className="grid gap-2">
                                <Label htmlFor="image">Gambar Baru</Label>
                                <Input
                                    id="image"
                                    name="image"
                                    type="file"
                                    accept="image/jpeg,image/png,image/gif,image/svg+xml,image/webp"
                                    onChange={(event) => setData('image', event.target.files?.[0] ?? null)}
                                    aria-invalid={errors.image ? true : undefined}
                                />
                                {errors.image && <p className="text-sm text-destructive">{errors.image}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="url" isRequired>
                                    URL
                                </Label>
                                <Input
                                    id="url"
                                    value={data.url}
                                    onChange={(event) => setData('url', event.target.value)}
                                    autoComplete="off"
                                    placeholder="https://…"
                                    required
                                    aria-invalid={errors.url ? true : undefined}
                                />
                                {errors.url && <p className="text-sm text-destructive">{errors.url}</p>}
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
