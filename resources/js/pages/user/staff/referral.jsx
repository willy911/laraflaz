import { Head, Link } from '@inertiajs/react';
import { Copy, Filter, Link2, Search, Users, Wallet } from 'lucide-react';
import { toast } from 'sonner';

import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Avatar, AvatarFallback } from '../../../components/ui/avatar.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import UserLayout from '../../../Layouts/UserLayout.jsx';

/**
 * Referral staff — port tampilan CI `public/staff/refferal` (shell vertical):
 * kartu profil kiri (avatar, nama/kode, input link referral + tombol salin)
 * dan kartu Refferal kanan (filter tanggal/pencarian, DataTable
 * Tanggal/Waktu–Username–Nama).
 *
 * Handler/props dipertahankan persis: props { referral_code, referral_url,
 * referrals, total_data, rows_options, bonus_refferal_percent, filters },
 * filter live via `useLiveFilterForm` ke /staff/referral (start_date,
 * end_date, search, rows; debounce, `preserveUrl: true`), dan salin link
 * via clipboard existing.
 *
 * Gaya Tailwind + shadcn mengikuti pola wuzzuser `pages/user/affiliate.jsx`
 * (kartu profil + input link read-only + tombol salin) dan tabel riwayat.
 */
function formatDate(value) {
    if (!value) {
        return '-';
    }

    const match = String(value).match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/);

    if (!match) {
        return value;
    }

    const months = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

    return `${match[3]} ${months[Number(match[2]) - 1]} ${match[1]}${match[4] ? `, ${match[4]}:${match[5]}` : ''}`;
}

const SEARCH_DEBOUNCE_MS = 200;
const SELECT_CLASS =
    'border-input focus-visible:border-ring focus-visible:ring-ring/50 dark:bg-input/30 flex h-9 w-full rounded-md border bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:ring-[3px] disabled:cursor-not-allowed disabled:opacity-50';

async function copyText(value) {
    const text = String(value ?? '');

    if (text === '') {
        return false;
    }

    try {
        if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(text);

            return true;
        }
    } catch {
        // Clipboard API bisa ditolak browser; jatuh ke textarea legacy.
    }

    const helper = document.createElement('textarea');
    helper.value = text;
    helper.setAttribute('readonly', 'readonly');
    document.body.appendChild(helper);

    try {
        helper.select();

        return document.execCommand('copy');
    } catch {
        return false;
    } finally {
        document.body.removeChild(helper);
    }
}

export default function StaffReferral({
    referral_code,
    referral_url,
    referrals,
    total_data = 0,
    rows_options = [10, 25, 50, 100],
    bonus_refferal_percent = 0,
    filters = {},
}) {
    const isArrayData = Array.isArray(referrals);

    // Hook live-filter: submit via FormData tanpa mengubah URL browser.
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({
        action: '/staff/referral',
        debounce: SEARCH_DEBOUNCE_MS,
    });

    const copyReferral = async () => {
        const text = String(referral_url ?? '');

        if (text === '') {
            toast.error('Gagal!', { description: 'Tidak ada data untuk disalin.' });

            return;
        }

        const copied = await copyText(text);

        if (copied) {
            toast.success('Berhasil!', { description: 'Link referral berhasil disalin.' });
        } else {
            toast.error('Gagal!', { description: 'Gagal menyalin ke clipboard.' });
        }
    };

    const columns = [
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'Tanggal / Waktu',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tanggal / Waktu" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap">{formatDate(row.original.created_at)}</span>
            ),
        },
        {
            id: 'username',
            accessorKey: 'username',
            headerName: 'Username',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Username" />,
            cell: ({ row }) => <span className="font-bold">{row.original.username}</span>,
        },
        {
            id: 'full_name',
            accessorKey: 'full_name',
            headerName: 'Nama',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Nama" />,
            cell: ({ row }) => <span className="whitespace-normal">{row.original.full_name}</span>,
        },
    ];

    return (
        <UserLayout>
            <Head title="Referral" />

            <div className="space-y-6">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">Referral</h1>
                        <p className="text-sm text-muted-foreground">
                            Bagikan kode referral Anda dan pantau pengguna yang bergabung melaluinya.
                        </p>
                    </div>
                    <Button asChild size="sm">
                        <Link href="/staff/users/create">
                            <Users className="size-4" aria-hidden="true" />
                            Staff &amp; Pengguna
                        </Link>
                    </Button>
                </div>

                <div className="grid grid-cols-1 items-start gap-4 lg:grid-cols-12">
                    <div className="lg:col-span-4">
                        <Card>
                            <CardContent className="space-y-4 pt-6 text-center">
                                <Avatar className="mx-auto size-20">
                                    <AvatarFallback className="text-primary bg-primary/10 text-2xl font-bold">
                                        {String(referral_code ?? '?').charAt(0).toUpperCase()}
                                    </AvatarFallback>
                                </Avatar>

                                <div className="space-y-1">
                                    <h2 className="text-lg font-bold">{referral_code}</h2>
                                    <p className="text-sm text-muted-foreground">Kode Referral</p>
                                </div>

                                <div className="space-y-2 text-left">
                                    <Label htmlFor="referral_url">Link Referral</Label>
                                    <div className="flex gap-2">
                                        <div className="flex-1">
                                            <Input
                                                id="referral_url"
                                                type="text"
                                                readOnly
                                                title="Click to copy"
                                                value={referral_url ?? ''}
                                            />
                                        </div>
                                        <Button
                                            type="button"
                                            onClick={copyReferral}
                                            variant="default"
                                            className="shrink-0"
                                        >
                                            <Copy className="size-4" aria-hidden="true" />
                                            Salin
                                        </Button>
                                    </div>
                                </div>

                                <p className="text-sm text-muted-foreground">
                                    Bagikan link Anda; bonus {bonus_refferal_percent}% diberikan saat pengguna yang Anda ajak
                                    menerima transfer saldo.
                                </p>

                                <div className="bg-muted/50 flex items-center justify-center gap-2 rounded-lg border px-4 py-3 text-sm">
                                    <Link2 className="text-muted-foreground size-4" aria-hidden="true" />
                                    Total referral: <span className="font-bold">{total_data}</span>
                                </div>
                            </CardContent>
                        </Card>
                    </div>

                    <div className="lg:col-span-8">
                        <Card>
                            <CardHeader>
                                <CardTitle className="flex items-center gap-2 text-base">
                                    <Wallet className="size-4 text-primary" aria-hidden="true" />
                                    Refferal
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-4">
                                <form
                                    ref={formRef}
                                    onSubmit={onSubmit}
                                    onChange={onChange}
                                    className="grid gap-2 md:grid-cols-12"
                                >
                                    <div className="flex flex-wrap items-center gap-2 md:col-span-6">
                                        <Label htmlFor="start_date" className="sr-only">
                                            Dari Tanggal
                                        </Label>
                                        <div className="flex-1">
                                            <Input
                                                id="start_date"
                                                type="date"
                                                name="start_date"
                                                defaultValue={filters.start_date ?? ''}
                                            />
                                        </div>
                                        <span className="text-muted-foreground text-sm">sampai</span>
                                        <Label htmlFor="end_date" className="sr-only">
                                            Sampai Tanggal
                                        </Label>
                                        <div className="flex-1">
                                            <Input
                                                id="end_date"
                                                type="date"
                                                name="end_date"
                                                defaultValue={filters.end_date ?? ''}
                                            />
                                        </div>
                                        <Button type="submit" aria-label="Filter">
                                            <Filter className="size-4" aria-hidden="true" />
                                            Filter
                                        </Button>
                                    </div>

                                    <div className="flex flex-wrap items-center gap-2 md:col-span-4">
                                        <Label htmlFor="search" className="sr-only">
                                            Cari
                                        </Label>
                                        <div className="flex-1">
                                            <Input
                                                id="search"
                                                type="text"
                                                name="search"
                                                placeholder="Cari..."
                                                defaultValue={filters.search ?? ''}
                                            />
                                        </div>
                                        <Button type="submit" aria-label="Cari">
                                            <Search className="size-4" aria-hidden="true" />
                                            Cari
                                        </Button>
                                    </div>

                                    <div className="flex items-center gap-2 md:col-span-2">
                                        <Label htmlFor="rows" className="text-sm whitespace-nowrap">
                                            Baris
                                        </Label>
                                        <select
                                            id="rows"
                                            name="rows"
                                            defaultValue={filters.rows ?? 10}
                                            className={SELECT_CLASS}
                                        >
                                            {rows_options.map((option) => (
                                                <option key={option} value={option}>
                                                    {option}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                </form>

                                <DataTable
                                    columns={columns}
                                    {...(isArrayData ? { data: referrals } : { tableData: referrals })}
                                    isLoading={loading}
                                    emptyText="Belum ada referral pada rentang tanggal ini."
                                    showSearch={false}
                                    showFilterToggle={false}
                                    showRowsPerPage={false}
                                    card={false}
                                    storageKey="table_user_staff_referral"
                                />
                            </CardContent>
                        </Card>
                    </div>
                </div>
            </div>
        </UserLayout>
    );
}
