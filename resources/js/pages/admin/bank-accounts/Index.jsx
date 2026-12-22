import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Pencil, Plus, Search, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';

const SECRET_COLUMNS = ['pin', 'otp', 'token', 'access_token'];
const SECRET_COLUMN_LABELS = {
    pin: 'PIN',
    otp: 'OTP',
    token: 'Token',
    access_token: 'Access Token',
};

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

    const accountColumns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => <span className="font-medium">{row.original.id}</span>,
            width: '70px',
        },
        {
            id: 'type',
            accessorKey: 'type',
            headerName: 'Tipe',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tipe" />,
            cell: ({ row }) => displayValue(row.original.type),
        },
        {
            id: 'name',
            accessorKey: 'name',
            headerName: 'Nama',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Nama" />,
            cell: ({ row }) => displayValue(row.original.name),
        },
        {
            id: 'payment_gateway',
            accessorKey: 'payment_gateway',
            headerName: 'Gateway',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Gateway" />,
            cell: ({ row }) => displayValue(row.original.payment_gateway),
        },
        {
            id: 'username',
            accessorKey: 'username',
            headerName: 'Username',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Username" />,
            cell: ({ row }) => displayValue(row.original.username),
        },
        ...SECRET_COLUMNS.map((secretKey) => ({
            id: secretKey,
            accessorFn: (row) => maskedCell(row[`${secretKey}_filled`]),
            headerName: SECRET_COLUMN_LABELS[secretKey],
            header: ({ column }) => <DataTableColumnHeader column={column} title={SECRET_COLUMN_LABELS[secretKey]} />,
            cell: ({ row }) => (
                <span className="font-mono text-muted-foreground">{maskedCell(row.original[`${secretKey}_filled`])}</span>
            ),
        })),
    ];

    const columns = [
        ...accountColumns,
        {
            id: 'actions',
            headerName: 'Aksi',
            enableSorting: false,
            enableHiding: false,
            header: () => <div className="text-center">Aksi</div>,
            cell: ({ row }) => {
                const account = row.original;

                return (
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
                );
            },
            width: '110px',
        },
    ];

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
                        <DataTable
                            columns={columns}
                            tableData={accounts}
                            isLoading={loading}
                            card={false}
                            storageKey="table_admin_bank_accounts_index"
                            emptyText="Belum ada akun bank."
                            showSearch={false}
                            showFilterToggle={false}
                            showRowsPerPage={false}
                        />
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
                            <DataTable
                                columns={accountColumns}
                                data={borneoGateway.accounts ?? []}
                                card={false}
                                storageKey="table_admin_bank_accounts_borneo_gateway"
                                emptyText="Belum ada akun bank."
                                showSearch={false}
                                showFilterToggle={false}
                                showRowsPerPage={false}
                                showColumnVisibility={false}
                                showToolbar={false}
                            />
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
                            <DataTable
                                columns={accountColumns}
                                data={cekMutasi.accounts ?? []}
                                card={false}
                                storageKey="table_admin_bank_accounts_cek_mutasi"
                                emptyText="Belum ada akun bank."
                                showSearch={false}
                                showFilterToggle={false}
                                showRowsPerPage={false}
                                showColumnVisibility={false}
                                showToolbar={false}
                            />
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
