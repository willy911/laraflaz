import { Link, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, Check } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';

export default function ReplaceKeywordEdit({ replaceKeyword }) {
    const page = usePage();
    const pathname = (page.url ?? '').split('?')[0];
    const basePath = pathname.replace(/\/\d+\/edit$/, '');


    const { data, setData, patch, processing, errors } = useForm({
        name: replaceKeyword?.name ?? '',
        target: replaceKeyword?.target ?? '',
    });

    const submit = (event) => {
        event.preventDefault();
        patch(`${basePath}/${replaceKeyword.id}`);
    };

    return (
        <AdminLayout
            title={`Edit Replace Keyword #${replaceKeyword?.id ?? ''}`}
            breadcrumbs={[
                { label: 'Replace Keyword', href: basePath },
                { label: `#${replaceKeyword?.id ?? ''}` },
                { label: 'Edit' },
            ]}
        >
            <div className="mx-auto w-full max-w-3xl space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">
                        Edit Replace Keyword #{replaceKeyword?.id ?? ''}
                    </h1>
                    <p className="mt-1 text-sm text-muted-foreground">Kata kunci harus unik.</p>
                </div>


                <Card>
                    <CardHeader>
                        <CardTitle>Pasangan Kata</CardTitle>
                        <CardDescription>Perbarui kata kunci atau kata gantinya.</CardDescription>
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
                                <Label htmlFor="target" isRequired>
                                    Kata Ganti
                                </Label>
                                <Input
                                    id="target"
                                    value={data.target}
                                    onChange={(event) => setData('target', event.target.value)}
                                    autoComplete="off"
                                    required
                                    aria-invalid={errors.target ? true : undefined}
                                />
                                {errors.target && <p className="text-sm text-destructive">{errors.target}</p>}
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
