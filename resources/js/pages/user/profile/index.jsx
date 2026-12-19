import { Head, useForm } from '@inertiajs/react';
import { Info, KeyRound, Loader2, LogIn, RotateCcw, Send, Settings, Wallet } from 'lucide-react';

import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Separator } from '../../../components/ui/separator.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import UserLayout from '../../../Layouts/UserLayout.jsx';
import { formatRupiah } from '../../../lib/utils.js';

/**
 * Pengaturan akun — pola UI wuzzuser `pages/user/account/settings.jsx`
 * (Card + CardHeader/CardTitle + CardContent, form `grid gap-4` berisi
 * Label + Input, tombol submit) dan log akun wuzzuser
 * (`account/log/signin.jsx`, `account/log/balance.jsx`: tabel tanggal/
 * IP/user-agent dan tanggal/tipe/kategori/jumlah/deskripsi).
 *
 * Hanya PRESENTASI yang berubah; susunan kartu: Pengaturan Akun |
 * Ganti Password, lalu Log Masuk dan Log Penggunaan Saldo berdampingan.
 * Handler/props dipertahankan persis: PUT /user/settings,
 * PUT /user/settings/password.
 *
 * Kartu "Tampilan" (preferensi mode/layout) sengaja dihilangkan dari
 * halaman; route backend preferensi tetap tersedia.
 *
 * Deviasi yang disengaja: tab API/notifikasi wuzzuser tidak dipakai —
 * kartu API Key tidak ditampilkan karena props profile Laravel tidak
 * pernah memuat api_key (allowlist aman di ProfileController), sama
 * seperti halaman existing.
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

/** Ikon tooltip existing dengan title bawaan. */
function InfoTip({ title }) {
    return (
        <span title={title} aria-label={title} className="text-primary inline-flex align-middle">
            <Info className="size-4" aria-hidden="true" />
        </span>
    );
}

export default function ProfileIndex({ profile, loginLogs, balanceLogs }) {
    const loginRows = Array.isArray(loginLogs) ? loginLogs : [];
    const balanceRows = Array.isArray(balanceLogs) ? balanceLogs : [];

    const profileForm = useForm({
        full_name: profile?.full_name ?? '',
        whatsapp_number: profile?.whatsapp_number ?? '',
        current_password: '',
    });

    const passwordForm = useForm({
        current_password: '',
        password: '',
        password_confirmation: '',
    });

    const submitProfile = (event) => {
        event.preventDefault();
        profileForm.put('/user/settings', {
            preserveScroll: true,
            onSuccess: () => profileForm.reset('current_password'),
        });
    };

    const submitPassword = (event) => {
        event.preventDefault();
        passwordForm.put('/user/settings/password', {
            preserveScroll: true,
            onSuccess: () => passwordForm.reset(),
        });
    };

    return (
        <UserLayout>
            <Head title="Pengaturan Akun" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-semibold tracking-tight">Pengaturan Akun</h1>
                    <p className="text-sm text-muted-foreground">
                        Kelola profil, keamanan, serta riwayat aktivitas akun Anda.
                    </p>
                </div>

                <div className="grid grid-cols-1 items-stretch gap-4 lg:grid-cols-2">
                    <div>
                        <Card className="h-full">
                            <CardHeader>
                                <CardTitle className="flex items-center gap-2 text-base">
                                    <Settings className="size-4 text-primary" aria-hidden="true" />
                                    Pengaturan Akun
                                </CardTitle>
                            </CardHeader>
                            <CardContent>
                                <form onSubmit={submitProfile} className="grid gap-4" autoComplete="off">
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <div className="grid gap-2">
                                            <Label htmlFor="email">Email</Label>
                                            <Input id="email" type="email" value={profile?.email ?? ''} readOnly disabled />
                                        </div>

                                        <div className="grid gap-2">
                                            <Label htmlFor="username">Username</Label>
                                            <Input id="username" type="text" value={profile?.username ?? ''} readOnly disabled />
                                        </div>

                                        <div className="grid gap-2">
                                            <Label htmlFor="full_name" isRequired>
                                                Nama Lengkap
                                            </Label>
                                            <Input
                                                id="full_name"
                                                type="text"
                                                maxLength={20}
                                                value={profileForm.data.full_name}
                                                aria-invalid={Boolean(profileForm.errors.full_name)}
                                                onChange={(event) => profileForm.setData('full_name', event.target.value)}
                                            />
                                            {profileForm.errors.full_name && (
                                                <p className="text-sm text-destructive">{profileForm.errors.full_name}</p>
                                            )}
                                        </div>

                                        <div className="grid gap-2">
                                            <Label htmlFor="whatsapp_number" isRequired>
                                                Whatsapp{' '}
                                                <InfoTip title="Isi dengan awalan (628) bukan (08) contoh 6282265******" />
                                            </Label>
                                            <Input
                                                id="whatsapp_number"
                                                type="text"
                                                inputMode="numeric"
                                                maxLength={50}
                                                value={profileForm.data.whatsapp_number ?? ''}
                                                aria-invalid={Boolean(profileForm.errors.whatsapp_number)}
                                                onChange={(event) => profileForm.setData('whatsapp_number', event.target.value)}
                                            />
                                            {profileForm.errors.whatsapp_number && (
                                                <p className="text-sm text-destructive">{profileForm.errors.whatsapp_number}</p>
                                            )}
                                            <p className="text-sm text-muted-foreground">Gunakan awalan 628, bukan 08.</p>
                                        </div>

                                        <div className="grid gap-2 sm:col-span-2">
                                            <Label htmlFor="profile-current-password" isRequired>
                                                Password Saat Ini
                                            </Label>
                                            <Input
                                                id="profile-current-password"
                                                type="password"
                                                autoComplete="current-password"
                                                value={profileForm.data.current_password}
                                                aria-invalid={Boolean(profileForm.errors.current_password)}
                                                onChange={(event) =>
                                                    profileForm.setData('current_password', event.target.value)
                                                }
                                            />
                                            {profileForm.errors.current_password && (
                                                <p className="text-sm text-destructive">{profileForm.errors.current_password}</p>
                                            )}
                                        </div>
                                    </div>

                                    <Separator />

                                    <div className="flex justify-end gap-2">
                                        <Button type="button" variant="destructive" onClick={() => profileForm.reset()}>
                                            <RotateCcw className="size-4" aria-hidden="true" />
                                            Ulangi
                                        </Button>
                                        <Button type="submit" disabled={profileForm.processing}>
                                            {profileForm.processing ? (
                                                <>
                                                    <Loader2 className="size-4 animate-spin" aria-hidden="true" />
                                                    Menyimpan...
                                                </>
                                            ) : (
                                                <>
                                                    <Send className="size-4" aria-hidden="true" />
                                                    Ubah
                                                </>
                                            )}
                                        </Button>
                                    </div>
                                </form>
                            </CardContent>
                        </Card>
                    </div>

                    <div className="flex flex-col gap-4">
                        <Card className="h-full">
                            <CardHeader>
                                <CardTitle className="flex items-center gap-2 text-base">
                                    <KeyRound className="size-4 text-primary" aria-hidden="true" />
                                    Ganti Password
                                </CardTitle>
                            </CardHeader>
                            <CardContent>
                                <form onSubmit={submitPassword} className="grid gap-4" autoComplete="off">
                                    <div className="grid gap-2">
                                        <Label htmlFor="current_password" isRequired>
                                            Password Saat Ini
                                        </Label>
                                        <Input
                                            id="current_password"
                                            type="password"
                                            autoComplete="current-password"
                                            value={passwordForm.data.current_password}
                                            aria-invalid={Boolean(passwordForm.errors.current_password)}
                                            onChange={(event) => passwordForm.setData('current_password', event.target.value)}
                                        />
                                        {passwordForm.errors.current_password && (
                                            <p className="text-sm text-destructive">{passwordForm.errors.current_password}</p>
                                        )}
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="password">
                                            Password Baru <InfoTip title="Kosongkan jika tidak ingin membuat Password" />
                                        </Label>
                                        <Input
                                            id="password"
                                            type="password"
                                            autoComplete="new-password"
                                            value={passwordForm.data.password}
                                            aria-invalid={Boolean(passwordForm.errors.password)}
                                            onChange={(event) => passwordForm.setData('password', event.target.value)}
                                        />
                                        {passwordForm.errors.password && (
                                            <p className="text-sm text-destructive">{passwordForm.errors.password}</p>
                                        )}
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="password_confirmation">
                                            Konfirmasi Password Baru{' '}
                                            <InfoTip title="Kosongkan jika tidak ingin membuat Password" />
                                        </Label>
                                        <Input
                                            id="password_confirmation"
                                            type="password"
                                            autoComplete="new-password"
                                            value={passwordForm.data.password_confirmation}
                                            aria-invalid={Boolean(passwordForm.errors.password_confirmation)}
                                            onChange={(event) =>
                                                passwordForm.setData('password_confirmation', event.target.value)
                                            }
                                        />
                                        {passwordForm.errors.password_confirmation && (
                                            <p className="text-sm text-destructive">{passwordForm.errors.password_confirmation}</p>
                                        )}
                                    </div>

                                    <Separator />

                                    <div className="flex justify-end gap-2">
                                        <Button type="button" variant="destructive" onClick={() => passwordForm.reset()}>
                                            <RotateCcw className="size-4" aria-hidden="true" />
                                            Ulangi
                                        </Button>
                                        <Button type="submit" disabled={passwordForm.processing}>
                                            {passwordForm.processing ? (
                                                <>
                                                    <Loader2 className="size-4 animate-spin" aria-hidden="true" />
                                                    Menyimpan...
                                                </>
                                            ) : (
                                                <>
                                                    <Send className="size-4" aria-hidden="true" />
                                                    Ganti Password
                                                </>
                                            )}
                                        </Button>
                                    </div>
                                </form>
                            </CardContent>
                        </Card>
                    </div>
                </div>

                <div className="grid grid-cols-1 items-stretch gap-4 lg:grid-cols-2">
                    <Card className="h-full">
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2 text-base">
                                <LogIn className="size-4 text-primary" aria-hidden="true" />
                                Log Masuk
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <div className="overflow-x-auto">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead scope="col" className="uppercase">
                                                Tanggal/Waktu
                                            </TableHead>
                                            <TableHead scope="col" className="uppercase">
                                                Alamat IP
                                            </TableHead>
                                            <TableHead scope="col" className="uppercase">
                                                User Agent
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {loginRows.length === 0 ? (
                                            <TableRow>
                                                <TableCell colSpan={3} className="py-6 text-center text-sm text-muted-foreground">
                                                    Belum ada riwayat login.
                                                </TableCell>
                                            </TableRow>
                                        ) : (
                                            loginRows.map((log) => (
                                                <TableRow key={log.id}>
                                                    <TableCell className="whitespace-nowrap">{formatDate(log.created_at)}</TableCell>
                                                    <TableCell className="whitespace-nowrap">{log.ip_address || '-'}</TableCell>
                                                    <TableCell className="max-w-[220px] truncate" title={log.user_agent ?? ''}>
                                                        {log.user_agent || '-'}
                                                    </TableCell>
                                                </TableRow>
                                            ))
                                        )}
                                    </TableBody>
                                </Table>
                            </div>
                        </CardContent>
                    </Card>

                    <Card className="h-full">
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2 text-base">
                                <Wallet className="size-4 text-primary" aria-hidden="true" />
                                Log Penggunaan Saldo
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <div className="overflow-x-auto">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead scope="col" className="uppercase">
                                                Tanggal/Waktu
                                            </TableHead>
                                            <TableHead scope="col" className="uppercase">
                                                Tipe
                                            </TableHead>
                                            <TableHead scope="col" className="uppercase">
                                                Kategori
                                            </TableHead>
                                            <TableHead scope="col" className="uppercase">
                                                Jumlah
                                            </TableHead>
                                            <TableHead scope="col" className="uppercase">
                                                Deskripsi
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {balanceRows.length === 0 ? (
                                            <TableRow>
                                                <TableCell colSpan={5} className="py-6 text-center text-sm text-muted-foreground">
                                                    Belum ada riwayat pemakaian saldo.
                                                </TableCell>
                                            </TableRow>
                                        ) : (
                                            balanceRows.map((log) => (
                                                <TableRow key={log.id} className={log.type === 'plus' ? 'bg-emerald-50' : 'bg-red-50'}>
                                                    <TableCell className="whitespace-nowrap">{formatDate(log.created_at)}</TableCell>
                                                    <TableCell className="font-bold">
                                                        {String(log.type ?? '').toUpperCase() || '-'}
                                                    </TableCell>
                                                    <TableCell>{String(log.category ?? '').toUpperCase() || '-'}</TableCell>
                                                    <TableCell className="whitespace-nowrap">
                                                        {log.type === 'plus' ? '+' : '-'} {formatRupiah(log.amount)}
                                                    </TableCell>
                                                    <TableCell className="max-w-[220px] truncate" title={log.description ?? ''}>
                                                        {log.description || '-'}
                                                    </TableCell>
                                                </TableRow>
                                            ))
                                        )}
                                    </TableBody>
                                </Table>
                            </div>
                        </CardContent>
                    </Card>
                </div>
            </div>
        </UserLayout>
    );
}
