import { Link, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export default function AdminCreate() {
    const page = usePage();
    const pathname = (page.url ?? '').split('?')[0];
    const basePath = pathname.replace(/\/create$/, '');

    const { data, setData, post, processing, errors } = useForm({
        username: '',
        full_name: '',
        password: '',
        level: 'admin',
    });

    const submit = (event) => {
        event.preventDefault();
        post(basePath);
    };

    return (
        <AdminLayout title="Tambah Admin" breadcrumbs={[{ label: 'Admin', href: basePath }, { label: 'Tambah' }]}>
            <div className="mx-auto w-full max-w-3xl space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Tambah Akun Admin</h1>
                    <p className="mt-1 text-sm text-muted-foreground">Buat akun admin baru untuk mengelola panel Flazpedia.</p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Data Admin</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={submit} className="grid gap-4">
                            <div className="grid gap-2">
                                <Label htmlFor="full_name" isRequired>
                                    Nama Lengkap
                                </Label>
                                <Input
                                    id="full_name"
                                    type="text"
                                    value={data.full_name}
                                    onChange={(event) => setData('full_name', event.target.value)}
                                    autoComplete="off"
                                    required
                                />
                                {errors.full_name && <p className="text-sm text-destructive">{errors.full_name}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="username" isRequired>
                                    Username
                                </Label>
                                <Input
                                    id="username"
                                    type="text"
                                    value={data.username}
                                    onChange={(event) => setData('username', event.target.value)}
                                    autoComplete="off"
                                    required
                                />
                                {errors.username && <p className="text-sm text-destructive">{errors.username}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="password" isRequired>
                                    Password
                                </Label>
                                <Input
                                    id="password"
                                    type="password"
                                    value={data.password}
                                    onChange={(event) => setData('password', event.target.value)}
                                    autoComplete="new-password"
                                    required
                                />
                                {errors.password && <p className="text-sm text-destructive">{errors.password}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="level" isRequired>
                                    Hak Akses
                                </Label>
                                <select
                                    id="level"
                                    className={SELECT_CLASS}
                                    value={data.level}
                                    onChange={(event) => setData('level', event.target.value)}
                                    aria-invalid={errors.level ? true : undefined}
                                >
                                    <option value="">Pilih..</option>
                                    <option value="owner">OWNER</option>
                                    <option value="admin">ADMIN</option>
                                </select>
                                {errors.level && <p className="text-sm text-destructive">{errors.level}</p>}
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
