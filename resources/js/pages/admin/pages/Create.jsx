import { Link, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, Check } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import RichTextEditor from '../../../components/ui/rich-text-editor.jsx';

export default function PageCreate() {
    const page = usePage();
    const pathname = (page.url ?? '').split('?')[0];
    const basePath = pathname.replace(/\/create$/, '');


    const { data, setData, post, processing, errors } = useForm({
        title: '',
        content: '',
    });

    const submit = (event) => {
        event.preventDefault();
        post(basePath);
    };

    return (
        <AdminLayout title="Tambah Halaman" breadcrumbs={[{ label: 'Halaman', href: basePath }, { label: 'Tambah' }]}>
            <div className="mx-auto w-full max-w-4xl space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Tambah Halaman</h1>
                    <p className="mt-1 text-sm text-muted-foreground">Slug publik dibuat otomatis dari judul.</p>
                </div>


                <Card>
                    <CardHeader>
                        <CardTitle>Konten Halaman</CardTitle>
                        <CardDescription>Tulis judul dan isi halaman statis.</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={submit} className="grid gap-4">
                            <div className="grid gap-2">
                                <Label htmlFor="title" isRequired>
                                    Judul
                                </Label>
                                <Input
                                    id="title"
                                    value={data.title}
                                    onChange={(event) => setData('title', event.target.value)}
                                    autoComplete="off"
                                    required
                                    aria-invalid={errors.title ? true : undefined}
                                />
                                {errors.title && <p className="text-sm text-destructive">{errors.title}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="content" isRequired>
                                    Konten
                                </Label>
                                <RichTextEditor
                                    id="content"
                                    rows={12}
                                    value={data.content}
                                    onChange={(html) => setData('content', html)}
                                    aria-invalid={errors.content ? true : undefined}
                                />
                                {errors.content && <p className="text-sm text-destructive">{errors.content}</p>}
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
