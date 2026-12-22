import { Link, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, Check } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Switch } from '../../../components/ui/switch.jsx';
import { Textarea } from '../../../components/ui/textarea.jsx';

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export default function InfoEdit({ info, options = {} }) {
    const page = usePage();
    const pathname = (page.url ?? '').split('?')[0];
    const basePath = pathname.replace(/\/\d+\/edit$/, '');
    const categories = options.categories ?? ['info', 'service', 'maintenance', 'update'];

    const { data, setData, patch, processing, errors } = useForm({
        category: info?.category ?? '',
        content: info?.content ?? '',
        is_popup: info?.is_popup ? 1 : 0,
    });

    const submit = (event) => {
        event.preventDefault();
        patch(`${basePath}/${info.id}`);
    };

    return (
        <AdminLayout
            title={`Edit Informasi #${info?.id ?? ''}`}
            breadcrumbs={[{ label: 'Informasi', href: basePath }, { label: `#${info?.id ?? ''}` }, { label: 'Edit' }]}
        >
            <div className="mx-auto w-full max-w-4xl space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">
                        Edit Informasi #{info?.id ?? ''}
                    </h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Memperbarui informasi popup menandai semua pengguna belum membaca popup.
                    </p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Data Informasi</CardTitle>
                        <CardDescription>Perbarui kategori, konten, atau status popup.</CardDescription>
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
                                    value={data.category}
                                    onChange={(event) => setData('category', event.target.value)}
                                    required
                                    aria-invalid={errors.category ? true : undefined}
                                >
                                    <option value="">Pilih...</option>
                                    {categories.map((category) => (
                                        <option key={category} value={category}>
                                            {category.toUpperCase()}
                                        </option>
                                    ))}
                                </select>
                                {errors.category && <p className="text-sm text-destructive">{errors.category}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="content" isRequired>
                                    Konten
                                </Label>
                                <Textarea
                                    id="content"
                                    rows={12}
                                    value={data.content}
                                    onChange={(event) => setData('content', event.target.value)}
                                    required
                                    aria-invalid={errors.content ? true : undefined}
                                />
                                {errors.content && <p className="text-sm text-destructive">{errors.content}</p>}
                            </div>

                            <div className="grid gap-2">
                                <div className="flex items-center gap-2">
                                    <Switch
                                        id="is_popup"
                                        checked={data.is_popup === 1}
                                        onCheckedChange={(checked) => setData('is_popup', checked ? 1 : 0)}
                                    />
                                    <Label htmlFor="is_popup">Pop Up</Label>
                                </div>
                                {errors.is_popup && <p className="text-sm text-destructive">{errors.is_popup}</p>}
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
