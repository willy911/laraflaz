import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Pencil, Plus, Search, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import TableLoadingOverlay from '../../../components/table-loading-overlay.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';

const SECRET_COLUMNS = ['pin', 'otp', 'token', 'access_token'];

function flashMessage(value) {
    if (typeof value === 'string') {
        return value;
    }

    return value?.msg ?? value?.message ?? null;
}

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

function maskedCell(filled) {
    return filled ? '••••••••' : '-';
}

function paginationLabel(label) {
    return String(label ?? '')
        .replace(/&laquo;/g, '«')
        .replace(/&raquo;/g, '»');
}

function Pagination({ links }) {
    if (!links?.length) {
        return null;
    }

    return (
        <nav className="flex flex-wrap items-center gap-1.5" aria-label="Paginasi akun bank">
            {links.map((link, index) =>
                link.url ? (
                    <Button key={`${index}-${link.label}`} asChild variant={link.active ? 'default' : 'outline'} size="sm">
                        <Link href={link.url} aria-current={link.active ? 'page' : undefined} preserveState preserveScroll>
                            {paginationLabel(link.label)}
                        </Link>
                    </Button>
                ) : (
                    <Button key={`${index}-${link.label}`} type="button" variant="outline" size="sm" disabled>
                        {paginationLabel(link.label)}
                    </Button>
                ),
            )}
        </nav>
    );
}

function AccountRow({ account }) {
    return (
        <TableRow>
            <TableCell className="font-medium">{account.id}</TableCell>
            <TableCell>{displayValue(account.type)}</TableCell>
            <TableCell>{displayValue(account.name)}</TableCell>
            <TableCell>{displayValue(account.payment_gateway)}</TableCell>
            <TableCell>{displayValue(account.username)}</TableCell>
            {SECRET_COLUMNS.map((column) => (
                <TableCell key={column} className="font-mono text-muted-foreground">
                    {maskedCell(account[`${column}_filled`])}
                </TableCell>
            ))}
        </TableRow>
    );
}

export default function BankAccountsIndex({
    accounts,
    borneoGateway = {},
    cekMutasi = {},
    providerAccounts = {},
    filters = {},
}) {
    const page = usePage();
    const confirm = useConfirm();
    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    const borneoForm = useForm({ borneo_gateway_token: '' });
    const cekForm = useForm({ cekmutasi_token: '' });

    const rows = accounts?.data ?? [];
    const borneoProviders = borneoGateway.providers ?? [];
    const cekProviders = cekMutasi.providers ?? [];

    function destroy(account) {
        confirm({
            title: 'Hapus Akun Bank',
            description: `Hapus akun bank #${account.id} (${account.name})?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`/admin/bank-accounts/${account.id}`, { preserveScroll: true });
            },
        });
    }

    function submitBorneo(event) {
        event.preventDefault();
        borneoForm.post('/admin/bank-accounts/borneo-gateway', { preserveScroll: true });
    }

    function submitCekMutasi(event) {
        event.preventDefault();
        cekForm.post('/admin/bank-accounts/cek-mutasi', { preserveScroll: true });
    }

    function providerAction(path) {
        router.post(path, {}, { preserveScroll: true });
    }

    return (
        <AdminLayout>
            <Head title="Akun Bank" />

            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">Akun Bank</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            PIN, OTP, dan token hanya ditandai terisi atau tidak — nilainya tidak pernah ditampilkan. Aksi
                            gateway langsung memakai token runtime dari database.
                        </p>
                    </div>
                    <Button asChild>
                        <Link href="/admin/bank-accounts/create">
                            <Plus aria-hidden="true" />
                            Tambah Akun Bank
                        </Link>
                    </Button>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Cari Akun Bank</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form
                            ref={formRef}
                            onSubmit={onSubmit}
                            onChange={onChange}
                            className="flex flex-wrap items-end gap-3"
                        >
                            <div className="grid min-w-56 flex-1 gap-2">
                                <Label htmlFor="bank-account-search">Cari nama, gateway, atau username</Label>
                                <Input
                                    id="bank-account-search"
                                    name="search"
                                    type="search"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Cari nama, gateway, atau username…"
                                    aria-label="Cari akun bank"
                                />
                            </div>
                            <Button type="submit">
                                <Search aria-hidden="true" />
                                Cari
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Daftar Akun Bank</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <TableLoadingOverlay loading={loading}>
                            <Table className="min-w-[980px]">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>ID</TableHead>
                                        <TableHead>Tipe</TableHead>
                                        <TableHead>Nama</TableHead>
                                        <TableHead>Gateway</TableHead>
                                        <TableHead>Username</TableHead>
                                        <TableHead>PIN</TableHead>
                                        <TableHead>OTP</TableHead>
                                        <TableHead>Token</TableHead>
                                        <TableHead>Access Token</TableHead>
                                        <TableHead className="text-center">Aksi</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {rows.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan="10" className="h-24 text-center text-muted-foreground">
                                                Belum ada akun bank.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        rows.map((account) => (
                                            <TableRow key={account.id}>
                                                <TableCell className="font-medium">{account.id}</TableCell>
                                                <TableCell>{displayValue(account.type)}</TableCell>
                                                <TableCell>{displayValue(account.name)}</TableCell>
                                                <TableCell>{displayValue(account.payment_gateway)}</TableCell>
                                                <TableCell>{displayValue(account.username)}</TableCell>
                                                {SECRET_COLUMNS.map((column) => (
                                                    <TableCell key={column} className="font-mono text-muted-foreground">
                                                        {maskedCell(account[`${column}_filled`])}
                                                    </TableCell>
                                                ))}
                                                <TableCell>
                                                    <div className="flex items-center justify-center gap-1.5">
                                                        <Button variant="outline" size="icon" asChild>
                                                            <Link
                                                                href={`/admin/bank-accounts/${account.id}/edit`}
                                                                title="Edit"
                                                                aria-label="Edit"
                                                            >
                                                                <Pencil className="h-4 w-4" aria-hidden="true" />
                                                            </Link>
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            variant="destructive"
                                                            size="icon"
                                                            onClick={() => destroy(account)}
                                                            title="Hapus"
                                                            aria-label="Hapus"
                                                        >
                                                            <Trash2 className="h-4 w-4" aria-hidden="true" />
                                                        </Button>
                                                    </div>
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>

                            <div className="flex flex-wrap items-center justify-between gap-3 pt-4">
                                <Pagination links={accounts?.links} />
                                {accounts?.total !== undefined && (
                                    <span className="text-sm text-muted-foreground">Total data: {accounts.total}</span>
                                )}
                            </div>
                        </TableLoadingOverlay>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Borneo Gateway</CardTitle>
                        <CardDescription>
                            Token gateway: {borneoGateway.token_filled ? 'terisi' : 'belum terisi'}. Kosongkan field untuk
                            mempertahankan nilai tersimpan.
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <form onSubmit={submitBorneo} className="grid gap-4">
                            <div className="grid gap-2">
                                <Label htmlFor="borneo-gateway-token">Token Borneo Gateway</Label>
                                <Input
                                    id="borneo-gateway-token"
                                    type="password"
                                    autoComplete="new-password"
                                    value={borneoForm.data.borneo_gateway_token}
                                    onChange={(event) => borneoForm.setData('borneo_gateway_token', event.target.value)}
                                    placeholder={borneoGateway.token_filled ? '••••••••' : 'Isi token baru'}
                                />
                            </div>

                            {borneoProviders.map((name) => (
                                <div key={name} className="grid gap-2">
                                    <Label htmlFor={`borneo-gateway-${name}`}>Access token {name}</Label>
                                    <Input
                                        id={`borneo-gateway-${name}`}
                                        name={`borneo_gateway_${name}`}
                                        type="password"
                                        autoComplete="new-password"
                                        placeholder="Kosong = pertahankan"
                                        onChange={(event) => borneoForm.setData(`borneo_gateway_${name}`, event.target.value)}
                                    />
                                </div>
                            ))}

                            <div>
                                <Button type="submit" disabled={borneoForm.processing}>
                                    {borneoForm.processing ? 'Menyimpan…' : 'Submit'}
                                </Button>
                            </div>
                        </form>

                        {(borneoGateway.accounts ?? []).length > 0 && (
                            <Table className="min-w-[760px]">
                                <TableBody>
                                    {borneoGateway.accounts.map((account) => (
                                        <AccountRow key={account.id} account={account} />
                                    ))}
                                </TableBody>
                            </Table>
                        )}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Cek Mutasi</CardTitle>
                        <CardDescription>
                            Token cek mutasi: {cekMutasi.token_filled ? 'terisi' : 'belum terisi'}. Field username adalah nomor
                            akun per bank; kosongkan untuk mempertahankan nilai tersimpan.
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <form onSubmit={submitCekMutasi} className="grid gap-4">
                            <div className="grid gap-2">
                                <Label htmlFor="cekmutasi-token">API Signature Cek Mutasi</Label>
                                <Input
                                    id="cekmutasi-token"
                                    type="password"
                                    autoComplete="new-password"
                                    value={cekForm.data.cekmutasi_token}
                                    onChange={(event) => cekForm.setData('cekmutasi_token', event.target.value)}
                                    placeholder={cekMutasi.token_filled ? '••••••••' : 'Isi signature baru'}
                                />
                            </div>

                            {cekProviders.map((name) => (
                                <div key={name} className="grid gap-2">
                                    <Label htmlFor={`cekmutasi-${name}`}>Username / nomor akun {name}</Label>
                                    <Input
                                        id={`cekmutasi-${name}`}
                                        name={`cekmutasi_${name}`}
                                        type="text"
                                        autoComplete="off"
                                        placeholder="Kosong = pertahankan"
                                        onChange={(event) => cekForm.setData(`cekmutasi_${name}`, event.target.value)}
                                    />
                                </div>
                            ))}

                            <div>
                                <Button type="submit" disabled={cekForm.processing}>
                                    {cekForm.processing ? 'Menyimpan…' : 'Submit'}
                                </Button>
                            </div>
                        </form>

                        {(cekMutasi.accounts ?? []).length > 0 && (
                            <Table className="min-w-[760px]">
                                <TableBody>
                                    {cekMutasi.accounts.map((account) => (
                                        <AccountRow key={account.id} account={account} />
                                    ))}
                                </TableBody>
                            </Table>
                        )}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Periksa Mutasi Provider</CardTitle>
                        <CardDescription>
                            Aksi ini memakai token runtime dari database dan langsung memanggil provider gateway.
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <div className="flex flex-wrap items-center gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => providerAction('/admin/bank-accounts/gopay')}
                            >
                                Periksa Gopay{providerAccounts.gopay ? '' : ' (akun belum ada)'}
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => providerAction('/admin/bank-accounts/ovo')}
                            >
                                Periksa OVO{providerAccounts.ovo ? '' : ' (akun belum ada)'}
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => providerAction('/admin/bank-accounts/bca')}
                            >
                                BCA{providerAccounts.bca ? '' : ' (akun belum ada)'}
                            </Button>
                        </div>

                        <div className="grid gap-3 sm:grid-cols-3">
                            {['gopay', 'ovo', 'bca'].map((name) => (
                                <div key={name} className="rounded-lg border bg-muted/40 p-3">
                                    <div className="flex items-center justify-between gap-2">
                                        <dt className="text-sm font-medium uppercase">{name}</dt>
                                        {providerAccounts[name] ? (
                                            <Badge variant="green">tersedia</Badge>
                                        ) : (
                                            <Badge variant="secondary">belum ada</Badge>
                                        )}
                                    </div>
                                    <dd className="mt-1 text-sm text-muted-foreground">
                                        {providerAccounts[name]
                                            ? `Access token: ${maskedCell(providerAccounts[name].access_token_filled)}`
                                            : 'Akun belum ada'}
                                    </dd>
                                </div>
                            ))}
                        </div>
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
