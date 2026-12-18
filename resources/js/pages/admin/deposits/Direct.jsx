import { Head, useForm } from '@inertiajs/react';
import { Check, ChevronsUpDown, Loader2, Send } from 'lucide-react';
import { useState } from 'react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Command, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList } from '../../../components/ui/command.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Popover, PopoverContent, PopoverTrigger } from '../../../components/ui/popover.jsx';
import { cn, formatRupiah } from '../../../lib/utils.js';

export default function DirectDeposit({ users = [], depositMethods = [] }) {
    const [userOpen, setUserOpen] = useState(false);
    const [methodOpen, setMethodOpen] = useState(false);

    const { data, setData, post, processing, errors, reset } = useForm({
        user: '',
        deposit_method: '',
        amount: '',
    });

    const selectedUser = users.find((item) => String(item.id) === String(data.user));
    const selectedMethod = depositMethods.find((item) => String(item.id) === String(data.deposit_method));

    const submit = (event) => {
        event.preventDefault();

        post('/admin/deposit/direct', {
            preserveScroll: true,
            onSuccess: () => {
                reset();
                setUserOpen(false);
                setMethodOpen(false);
            },
        });
    };

    return (
        <AdminLayout title="Kirim Saldo">
            <Head title="Kirim Saldo" />

            <div className="mx-auto w-full max-w-2xl space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Kirim Saldo</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Kirim saldo langsung ke pengguna. Saldo pengguna dan bonus referral akan langsung diperbarui.
                    </p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Form Kirim Saldo</CardTitle>
                        <CardDescription>
                            Pilih pengguna tujuan dan metode deposit, lalu tentukan jumlah saldo yang akan dikirim.
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={submit} className="grid gap-5" autoComplete="off">
                            <div className="grid gap-2">
                                <Label htmlFor="direct-user" isRequired>
                                    Pengguna
                                </Label>
                                <Popover open={userOpen} onOpenChange={setUserOpen}>
                                    <PopoverTrigger asChild>
                                        <Button
                                            id="direct-user"
                                            type="button"
                                            variant="outline"
                                            role="combobox"
                                            aria-expanded={userOpen}
                                            aria-invalid={errors.user ? true : undefined}
                                            className={cn(
                                                'w-full justify-between font-normal',
                                                !selectedUser && 'text-muted-foreground',
                                                errors.user && 'border-destructive text-destructive hover:text-destructive',
                                            )}
                                        >
                                            <span className="flex min-w-0 items-center gap-2">
                                                {selectedUser ? (
                                                    <>
                                                        <span className="truncate font-medium">{selectedUser.username}</span>
                                                        {selectedUser.full_name && (
                                                            <span className="truncate text-xs text-muted-foreground">
                                                                {selectedUser.full_name}
                                                            </span>
                                                        )}
                                                    </>
                                                ) : (
                                                    'Pilih pengguna...'
                                                )}
                                            </span>
                                            <ChevronsUpDown className="ml-2 h-4 w-4 shrink-0 opacity-50" aria-hidden="true" />
                                        </Button>
                                    </PopoverTrigger>
                                    <PopoverContent
                                        align="start"
                                        className="w-[var(--radix-popover-trigger-width)] min-w-[260px] p-0"
                                    >
                                        <Command>
                                            <CommandInput placeholder="Cari username atau nama lengkap..." className="h-9" />
                                            <CommandList>
                                                <CommandEmpty>Pengguna tidak ditemukan.</CommandEmpty>
                                                <CommandGroup>
                                                    {users.map((user) => (
                                                        <CommandItem
                                                            key={user.id}
                                                            value={`${user.username} ${user.full_name ?? ''} ${user.id}`}
                                                            onSelect={() => {
                                                                setData('user', String(user.id));
                                                                setUserOpen(false);
                                                            }}
                                                        >
                                                            <div className="flex min-w-0 flex-1 flex-col">
                                                                <span className="truncate font-medium">{user.username}</span>
                                                                <span className="truncate text-xs text-muted-foreground">
                                                                    {user.full_name || '-'} · Saldo {formatRupiah(user.balance)}
                                                                </span>
                                                            </div>
                                                            <Check
                                                                className={cn(
                                                                    'ml-auto h-4 w-4 shrink-0',
                                                                    String(data.user) === String(user.id)
                                                                        ? 'opacity-100'
                                                                        : 'opacity-0',
                                                                )}
                                                                aria-hidden="true"
                                                            />
                                                        </CommandItem>
                                                    ))}
                                                </CommandGroup>
                                            </CommandList>
                                        </Command>
                                    </PopoverContent>
                                </Popover>
                                {selectedUser && (
                                    <p className="text-xs text-muted-foreground">
                                        Saldo saat ini:{' '}
                                        <span className="font-medium text-foreground">
                                            {formatRupiah(selectedUser.balance)}
                                        </span>
                                    </p>
                                )}
                                {errors.user && <p className="text-sm text-destructive">{errors.user}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="direct-deposit-method" isRequired>
                                    Metode Deposit
                                </Label>
                                <Popover open={methodOpen} onOpenChange={setMethodOpen}>
                                    <PopoverTrigger asChild>
                                        <Button
                                            id="direct-deposit-method"
                                            type="button"
                                            variant="outline"
                                            role="combobox"
                                            aria-expanded={methodOpen}
                                            aria-invalid={errors.deposit_method ? true : undefined}
                                            className={cn(
                                                'w-full justify-between font-normal',
                                                !selectedMethod && 'text-muted-foreground',
                                                errors.deposit_method &&
                                                    'border-destructive text-destructive hover:text-destructive',
                                            )}
                                        >
                                            <span className="truncate">
                                                {selectedMethod ? selectedMethod.name : 'Pilih metode deposit...'}
                                            </span>
                                            <ChevronsUpDown className="ml-2 h-4 w-4 shrink-0 opacity-50" aria-hidden="true" />
                                        </Button>
                                    </PopoverTrigger>
                                    <PopoverContent
                                        align="start"
                                        className="w-[var(--radix-popover-trigger-width)] min-w-[260px] p-0"
                                    >
                                        <Command>
                                            <CommandInput placeholder="Cari metode deposit..." className="h-9" />
                                            <CommandList>
                                                <CommandEmpty>Metode deposit tidak ditemukan.</CommandEmpty>
                                                <CommandGroup>
                                                    {depositMethods.map((method) => (
                                                        <CommandItem
                                                            key={method.id}
                                                            value={`${method.name} ${method.id}`}
                                                            onSelect={() => {
                                                                setData('deposit_method', String(method.id));
                                                                setMethodOpen(false);
                                                            }}
                                                        >
                                                            <span className="truncate">{method.name}</span>
                                                            <Check
                                                                className={cn(
                                                                    'ml-auto h-4 w-4 shrink-0',
                                                                    String(data.deposit_method) === String(method.id)
                                                                        ? 'opacity-100'
                                                                        : 'opacity-0',
                                                                )}
                                                                aria-hidden="true"
                                                            />
                                                        </CommandItem>
                                                    ))}
                                                </CommandGroup>
                                            </CommandList>
                                        </Command>
                                    </PopoverContent>
                                </Popover>
                                {errors.deposit_method && (
                                    <p className="text-sm text-destructive">{errors.deposit_method}</p>
                                )}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="direct-amount" isRequired>
                                    Jumlah
                                </Label>
                                <div className="relative">
                                    <span className="pointer-events-none absolute inset-y-0 left-3 z-10 flex items-center text-sm font-medium text-muted-foreground">
                                        Rp
                                    </span>
                                    <Input
                                        id="direct-amount"
                                        type="number"
                                        min="1"
                                        step="any"
                                        inputMode="decimal"
                                        placeholder="Contoh: 100000"
                                        className="pl-10"
                                        value={data.amount}
                                        onChange={(event) => setData('amount', event.target.value)}
                                        aria-invalid={errors.amount ? true : undefined}
                                    />
                                </div>
                                {errors.amount && <p className="text-sm text-destructive">{errors.amount}</p>}
                            </div>

                            <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                                <Button type="submit" disabled={processing} className="w-full sm:w-auto sm:min-w-48">
                                    {processing ? (
                                        <>
                                            <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                                            Memproses...
                                        </>
                                    ) : (
                                        <>
                                            <Send className="h-4 w-4" aria-hidden="true" />
                                            Kirim Saldo
                                        </>
                                    )}
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
