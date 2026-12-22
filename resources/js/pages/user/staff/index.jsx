import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeftRight, UserPlus, Users, Wallet } from 'lucide-react';

import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import UserLayout from '../../../Layouts/UserLayout.jsx';
import { formatRupiah } from '../../../lib/utils.js';

/**
 * Staff & pengguna — port tampilan CI `public/staff/add_user` (kartu Harga
 * Pendaftaran dan Tambah Pengguna) digabung `public/staff/balance_transfer`
 * (kartu Transfer Saldo) sesuai halaman existing, ditambah tabel pengguna
 * yang didaftarkan.
 *
 * Handler/props dipertahankan persis: props { staff, balance, list_level,
 * price_bonus }, POST /staff/users, POST /staff/balance-transfer,
 * tautan /staff/referral.
 *
 * Gaya Tailwind + shadcn mengikuti pola wuzzuser: Card/CardHeader/CardTitle,
 * Label + Input, DataTable, badge saldo, Button. Tidak ada kelas Bootstrap.
 */
const MONTHS_ID = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

/** Meniru Lib::format_datetime CI: "dd Bulan yyyy, HH:mm". */
function formatDate(value) {
    if (!value) {
        return '-';
    }

    const match = String(value).match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/);

    if (!match) {
        return value;
    }

    return `${match[3]} ${MONTHS_ID[Number(match[2]) - 1]} ${match[1]}${match[4] ? `, ${match[4]}:${match[5]}` : ''}`;
}

const SELECT_CLASS =
    'border-input focus-visible:border-ring focus-visible:ring-ring/50 dark:bg-input/30 flex h-9 w-full rounded-md border bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:ring-[3px] disabled:cursor-not-allowed disabled:opacity-50';

export default function StaffIndex({ staff, balance, list_level = [], price_bonus = {} }) {
    const isArrayData = Array.isArray(staff);

    const addForm = useForm({
        email: '',
        full_name: '',
        username: '',
        password: '',
        level: list_level[0] ?? 'Member',
    });

    const transferForm = useForm({
        username: '',
        amount: '',
    });

    const submitAdd = (event) => {
        event.preventDefault();
        addForm.post('/staff/users', {
            preserveScroll: true,
            onSuccess: () => addForm.reset('email', 'full_name', 'username', 'password'),
        });
    };

    const submitTransfer = (event) => {
        event.preventDefault();
        transferForm.post('/staff/balance-transfer', {
            preserveScroll: true,
            onSuccess: () => transferForm.reset(),
        });
    };

    const priceRows = Object.entries(price_bonus ?? {}).map(([level, value]) => ({
        id: level,
        level,
        price: value?.price,
        bonus: value?.bonus,
    }));

    const priceColumns = [
        {
            id: 'level',
            accessorKey: 'level',
            headerName: 'Hak Akses',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Hak Akses" />,
            cell: ({ row }) => <span className="font-medium">{row.original.level}</span>,
        },
        {
            id: 'price',
            accessorKey: 'price',
            headerName: 'Harga Pendaftaran',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Harga Pendaftaran" />,
            cell: ({ row }) => <span className="whitespace-nowrap">{formatRupiah(row.original.price)}</span>,
        },
        {
            id: 'bonus',
            accessorKey: 'bonus',
            headerName: 'Bonus Saldo Pengguna Baru',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Bonus Saldo Pengguna Baru" />,
            cell: ({ row }) => <span className="whitespace-nowrap">{formatRupiah(row.original.bonus)}</span>,
        },
    ];

    const staffColumns = [
        {
            id: 'username',
            accessorKey: 'username',
            headerName: 'Username',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Username" className="uppercase" />,
            cell: ({ row }) => <span className="font-bold">{row.original.username}</span>,
        },
        {
            id: 'full_name',
            accessorKey: 'full_name',
            headerName: 'Nama',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Nama" className="uppercase" />,
            cell: ({ row }) => <span className="whitespace-normal">{row.original.full_name}</span>,
        },
        {
            id: 'level',
            accessorKey: 'level',
            headerName: 'Hak Akses',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Hak Akses" className="uppercase" />,
            cell: ({ row }) => row.original.level,
        },
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'Terdaftar',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Terdaftar" className="uppercase" />,
            cell: ({ row }) => <span className="whitespace-nowrap">{formatDate(row.original.created_at)}</span>,
        },
    ];

    return (
        <UserLayout>
            <Head title="Staff & Pengguna" />

            <div className="space-y-6">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">Staff &amp; Pengguna</h1>
                        <p className="text-sm text-muted-foreground">
                            Daftarkan pengguna baru, transfer saldo, dan pantau pengguna yang Anda daftarkan.
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="bg-muted/60 inline-flex items-center gap-2 rounded-md border px-3 py-1.5 text-sm">
                            <Wallet className="text-muted-foreground size-4" aria-hidden="true" />
                            Saldo Anda: <span className="font-semibold">{formatRupiah(balance)}</span>
                        </span>
                        <Button asChild size="sm">
                            <Link href="/staff/referral">
                                <Users className="size-4" aria-hidden="true" />
                                Halaman Referral
                            </Link>
                        </Button>
                    </div>
                </div>

                <div className="grid grid-cols-1 items-start gap-4 lg:grid-cols-3">
                    <Card>
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2 text-base">
                                <Wallet className="size-4 text-primary" aria-hidden="true" />
                                Harga Pendaftaran
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            <DataTable
                                columns={priceColumns}
                                data={priceRows}
                                card={false}
                                emptyText="Belum ada data harga."
                                showSearch={false}
                                showFilterToggle={false}
                                showRowsPerPage={false}
                                showColumnVisibility={false}
                                showToolbar={false}
                                storageKey="table_user_staff_price_bonus"
                            />
                            <p className="text-sm text-muted-foreground">
                                Harga dipotong dari saldo Anda; bonus langsung masuk ke saldo pengguna baru.
                            </p>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2 text-base">
                                <UserPlus className="size-4 text-primary" aria-hidden="true" />
                                Tambah Pengguna
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <form onSubmit={submitAdd} className="grid gap-4" autoComplete="off">
                                <div className="grid gap-2">
                                    <Label htmlFor="email" isRequired>
                                        Email
                                    </Label>
                                    <Input
                                        id="email"
                                        type="email"
                                        value={addForm.data.email}
                                        aria-invalid={Boolean(addForm.errors.email)}
                                        onChange={(event) => addForm.setData('email', event.target.value)}
                                    />
                                    {addForm.errors.email ? (
                                        <p className="text-sm text-destructive">{addForm.errors.email}</p>
                                    ) : (
                                        <p className="text-sm text-muted-foreground">Wajib email yang aktif.</p>
                                    )}
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="full_name" isRequired>
                                        Nama Lengkap
                                    </Label>
                                    <Input
                                        id="full_name"
                                        type="text"
                                        value={addForm.data.full_name}
                                        maxLength={100}
                                        aria-invalid={Boolean(addForm.errors.full_name)}
                                        onChange={(event) => addForm.setData('full_name', event.target.value)}
                                    />
                                    {addForm.errors.full_name && (
                                        <p className="text-sm text-destructive">{addForm.errors.full_name}</p>
                                    )}
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="username" isRequired>
                                        Username
                                    </Label>
                                    <Input
                                        id="username"
                                        type="text"
                                        value={addForm.data.username}
                                        minLength={5}
                                        maxLength={12}
                                        aria-invalid={Boolean(addForm.errors.username)}
                                        onChange={(event) => addForm.setData('username', event.target.value)}
                                    />
                                    {addForm.errors.username ? (
                                        <p className="text-sm text-destructive">{addForm.errors.username}</p>
                                    ) : (
                                        <p className="text-sm text-muted-foreground">5-12 karakter, huruf/angka saja.</p>
                                    )}
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="password" isRequired>
                                        Password
                                    </Label>
                                    <Input
                                        id="password"
                                        type="password"
                                        value={addForm.data.password}
                                        aria-invalid={Boolean(addForm.errors.password)}
                                        onChange={(event) => addForm.setData('password', event.target.value)}
                                    />
                                    {addForm.errors.password && (
                                        <p className="text-sm text-destructive">{addForm.errors.password}</p>
                                    )}
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="level" isRequired>
                                        Hak Akses
                                    </Label>
                                    <select
                                        id="level"
                                        value={addForm.data.level}
                                        onChange={(event) => addForm.setData('level', event.target.value)}
                                        className={SELECT_CLASS}
                                    >
                                        {list_level.map((level) => (
                                            <option key={level} value={level}>
                                                {level}
                                            </option>
                                        ))}
                                    </select>
                                    {addForm.errors.level && <p className="text-sm text-destructive">{addForm.errors.level}</p>}
                                </div>

                                <div className="flex gap-2">
                                    <Button type="button" variant="destructive" onClick={() => addForm.reset()}>
                                        Reset
                                    </Button>
                                    <Button type="submit" disabled={addForm.processing} className="flex-1">
                                        {addForm.processing ? 'Menyimpan...' : 'Submit'}
                                    </Button>
                                </div>
                            </form>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2 text-base">
                                <ArrowLeftRight className="size-4 text-primary" aria-hidden="true" />
                                Transfer Saldo
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <form onSubmit={submitTransfer} className="grid gap-4" autoComplete="off">
                                <div className="grid gap-2">
                                    <Label htmlFor="transfer_username" isRequired>
                                        Username (Penerima Saldo)
                                    </Label>
                                    <Input
                                        id="transfer_username"
                                        type="text"
                                        value={transferForm.data.username}
                                        aria-invalid={Boolean(transferForm.errors.username)}
                                        onChange={(event) => transferForm.setData('username', event.target.value)}
                                    />
                                    {transferForm.errors.username && (
                                        <p className="text-sm text-destructive">{transferForm.errors.username}</p>
                                    )}
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="amount" isRequired>
                                        Jumlah Transfer Saldo <span className="text-muted-foreground">(Min. 1.000)</span>
                                    </Label>
                                    <Input
                                        id="amount"
                                        type="number"
                                        min="1000"
                                        value={transferForm.data.amount}
                                        aria-invalid={Boolean(transferForm.errors.amount)}
                                        onChange={(event) => transferForm.setData('amount', event.target.value)}
                                    />
                                    {transferForm.errors.amount && (
                                        <p className="text-sm text-destructive">{transferForm.errors.amount}</p>
                                    )}
                                </div>

                                <div className="flex gap-2">
                                    <Button type="button" variant="destructive" onClick={() => transferForm.reset()}>
                                        Reset
                                    </Button>
                                    <Button type="submit" disabled={transferForm.processing} className="flex-1">
                                        {transferForm.processing ? 'Mengirim...' : 'Submit'}
                                    </Button>
                                </div>
                            </form>
                        </CardContent>
                    </Card>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-base">
                            <Users className="size-4 text-primary" aria-hidden="true" />
                            Pengguna yang Anda Daftarkan
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <DataTable
                            columns={staffColumns}
                            {...(isArrayData ? { data: staff } : { tableData: staff })}
                            card={false}
                            emptyText="Belum ada pengguna yang Anda daftarkan."
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            storageKey="table_user_staff_registered_users"
                        />
                    </CardContent>
                </Card>
            </div>
        </UserLayout>
    );
}
