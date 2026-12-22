import { Link, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Switch } from '../../../components/ui/switch.jsx';

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export default function UserEdit({ user }) {
    const page = usePage();
    const pathname = (page.url ?? '').split('?')[0];
    const basePath = pathname.replace(/\/\d+\/edit$/, '');


    const { data, setData, patch, processing, errors } = useForm({
        username: user?.username ?? '',
        email: user?.email ?? '',
        full_name: user?.full_name ?? '',
        password: '',
        balance: user?.balance ?? '',
        level: user?.level ?? 'Member',
        whatsapp_number: user?.whatsapp_number ?? '',
        pin: '',
        status: String(user?.status ?? 1),
        is_verif: String(user?.is_verif ?? 0),
    });

    const submit = (event) => {
        event.preventDefault();
        patch(`${basePath}/${user.id}`);
    };

    return (
        <AdminLayout
            title={`Edit Pengguna #${user?.id ?? ''}`}
            breadcrumbs={[{ label: 'Pengguna', href: basePath }, { label: `#${user?.id ?? ''}` }, { label: 'Edit' }]}
        >
            <div className="mx-auto w-full max-w-3xl space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Edit Pengguna #{user?.id}</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Perbarui data akun. Biarkan password atau pin kosong bila tidak ingin mengubahnya.
                    </p>
                </div>


                <Card>
                    <CardHeader>
                        <CardTitle>Data Pengguna</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={submit} className="grid gap-4">
                            <div className="grid gap-2">
                                <Label htmlFor="email" isRequired>
                                    Email
                                </Label>
                                <Input
                                    id="email"
                                    type="email"
                                    value={data.email}
                                    onChange={(event) => setData('email', event.target.value)}
                                    autoComplete="off"
                                    required
                                />
                                {errors.email && <p className="text-sm text-destructive">{errors.email}</p>}
                            </div>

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
                                <Label htmlFor="whatsapp_number" isRequired>
                                    Whatsapp
                                </Label>
                                <Input
                                    id="whatsapp_number"
                                    type="text"
                                    value={data.whatsapp_number}
                                    onChange={(event) => setData('whatsapp_number', event.target.value)}
                                    autoComplete="off"
                                />
                                {errors.whatsapp_number && <p className="text-sm text-destructive">{errors.whatsapp_number}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="password">Password</Label>
                                <Input
                                    id="password"
                                    type="password"
                                    value={data.password}
                                    onChange={(event) => setData('password', event.target.value)}
                                    autoComplete="new-password"
                                    placeholder="Kosongkan bila tidak berubah"
                                />
                                <p className="text-xs text-muted-foreground">Kosongkan jika tidak diubah.</p>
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
                                    <option value="Member">Member</option>
                                    <option value="Agen">Agen</option>
                                    <option value="Reseller">Reseller</option>
                                    <option value="Owner">Owner</option>
                                </select>
                                {errors.level && <p className="text-sm text-destructive">{errors.level}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="balance">Saldo</Label>
                                <Input
                                    id="balance"
                                    type="number"
                                    min="0"
                                    step="any"
                                    value={data.balance}
                                    onChange={(event) => setData('balance', event.target.value)}
                                />
                                {errors.balance && <p className="text-sm text-destructive">{errors.balance}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="pin">Pin</Label>
                                <Input
                                    id="pin"
                                    type="text"
                                    inputMode="numeric"
                                    value={data.pin}
                                    onChange={(event) => setData('pin', event.target.value)}
                                    autoComplete="off"
                                    placeholder="Kosongkan bila tidak berubah"
                                />
                                {errors.pin && <p className="text-sm text-destructive">{errors.pin}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="status">Status</Label>
                                <div className="flex items-center gap-2">
                                    <Switch
                                        id="status"
                                        checked={String(data.status) === '1'}
                                        onCheckedChange={(checked) => setData('status', checked ? '1' : '0')}
                                        aria-label="Status pengguna"
                                    />
                                    <span
                                        className={`text-xs font-medium ${
                                            String(data.status) === '1' ? 'text-emerald-600' : 'text-red-600'
                                        }`}
                                    >
                                        {String(data.status) === '1' ? 'Aktif' : 'Nonaktif'}
                                    </span>
                                </div>
                                {errors.status && <p className="text-sm text-destructive">{errors.status}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="is_verif">Verifikasi</Label>
                                <div className="flex items-center gap-2">
                                    <Switch
                                        id="is_verif"
                                        checked={String(data.is_verif) === '1'}
                                        onCheckedChange={(checked) => setData('is_verif', checked ? '1' : '0')}
                                        aria-label="Verifikasi pengguna"
                                    />
                                    <span
                                        className={`text-xs font-medium ${
                                            String(data.is_verif) === '1' ? 'text-emerald-600' : 'text-red-600'
                                        }`}
                                    >
                                        {String(data.is_verif) === '1' ? 'Terverifikasi' : 'Belum Terverifikasi'}
                                    </span>
                                </div>
                                {errors.is_verif && <p className="text-sm text-destructive">{errors.is_verif}</p>}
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
