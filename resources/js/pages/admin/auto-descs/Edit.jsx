import { Link, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, Check } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Textarea } from '../../../components/ui/textarea.jsx';

export default function AutoDescEdit({ autoDesc }) {
    const page = usePage();
    const pathname = (page.url ?? '').split('?')[0];
    const basePath = pathname.replace(/\/\d+\/edit$/, '');

    const { data, setData, patch, processing, errors } = useForm({
        name: autoDesc?.name ?? '',
        description: autoDesc?.description ?? '',
    });

    const submit = (event) => {
        event.preventDefault();
        patch(`${basePath}/${autoDesc.id}`);
    };

    return (
        <AdminLayout
            title={`Edit Auto Desc #${autoDesc?.id ?? ''}`}
            breadcrumbs={[{ label: 'Auto Desc', href: basePath }, { label: `#${autoDesc?.id ?? ''}` }, { label: 'Edit' }]}
        >
            <div className="mx-auto w-full max-w-4xl space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">
                        Edit Auto Desc #{autoDesc?.id ?? ''}
                    </h1>
                    <p className="mt-1 text-sm text-muted-foreground">Kata kunci harus unik.</p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Data Auto Desc</CardTitle>
                        <CardDescription>Perbarui kata kunci atau deskripsinya.</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={submit} className="grid gap-4">
                            <div className="grid gap-2">
                                <Label htmlFor="name" isRequired>
                                    Kata Kunci
                                </Label>
                                <Input
                                    id="name"
                                    value={data.name}
                                    onChange={(event) => setData('name', event.target.value)}
                                    autoComplete="off"
                                    required
                                    aria-invalid={errors.name ? true : undefined}
                                />
                                {errors.name && <p className="text-sm text-destructive">{errors.name}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="description" isRequired>
                                    Deskripsi
                                </Label>
                                <Textarea
                                    id="description"
                                    rows={10}
                                    value={data.description}
                                    onChange={(event) => setData('description', event.target.value)}
                                    required
                                    aria-invalid={errors.description ? true : undefined}
                                />
                                {errors.description && <p className="text-sm text-destructive">{errors.description}</p>}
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
