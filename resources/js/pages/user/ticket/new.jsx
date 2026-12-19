import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft, Loader2, MessageSquareText, RotateCcw, Send } from 'lucide-react';

import { Button, buttonVariants } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Separator } from '../../../components/ui/separator.jsx';
import { Textarea } from '../../../components/ui/textarea.jsx';
import UserLayout from '../../../Layouts/UserLayout.jsx';
import { cn } from '../../../lib/utils.js';

// Select native bergaya shadcn (pola sama dengan admin/orders/MassEdit.jsx):
// nilai label subjek tetap terkirim lewat form Inertia yang dikelola useForm.
const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

const SUBJECT_OPTIONS = [
    { value: 'Pesanan', label: 'Pesanan' },
    { value: 'Layanan', label: 'Layanan' },
    { value: 'Lainnya', label: 'Lainnya' },
];

/**
 * Buat tiket baru — kartu lebar terpusat (`max-w-3xl`), tombol kembali
 * kecil di atas kartu, Card dengan header judul, form berisi
 * Label + Select/Textarea, tombol kirim.
 *
 * Field dikirim persis: useForm { subject, message }, POST /ticket,
 * tombol Ulangi = reset(), maxLength message 255, tampilan error field.
 * Subjek kini select wajib (Pesanan/Layanan/Lainnya) yang dipetakan
 * backend ke type tiket: order/layanan/lainnya.
 */
export default function TicketNew() {
    const { data, setData, post, processing, errors, reset } = useForm({
        subject: '',
        message: '',
    });

    const submit = (event) => {
        event.preventDefault();
        post('/ticket');
    };

    return (
        <UserLayout>
            <Head title="Buat Tiket Baru" />

            <div className="mx-auto flex w-full max-w-3xl flex-col items-stretch gap-4">
                <div>
                    <Link href="/ticket" className={cn(buttonVariants({ variant: 'default', size: 'sm' }))}>
                        <ArrowLeft className="size-4" aria-hidden="true" />
                        Kembali
                    </Link>
                </div>

                <Card className="w-full">
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-base">
                            <MessageSquareText className="size-4 text-primary" aria-hidden="true" />
                            Tiket Baru
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="pt-3 pb-6">
                        <form onSubmit={submit} className="grid gap-5" autoComplete="off">
                            <div className="grid gap-2">
                                <Label htmlFor="subject" isRequired>
                                    Subjek
                                </Label>
                                <select
                                    id="subject"
                                    name="subject"
                                    value={data.subject}
                                    required
                                    aria-invalid={Boolean(errors.subject)}
                                    onChange={(event) => setData('subject', event.target.value)}
                                    className={cn(SELECT_CLASS, errors.subject && 'border-destructive')}
                                >
                                    <option value="" disabled>
                                        Pilih subjek
                                    </option>
                                    {SUBJECT_OPTIONS.map((option) => (
                                        <option key={option.value} value={option.value}>
                                            {option.label}
                                        </option>
                                    ))}
                                </select>
                                {errors.subject && <p className="text-sm text-destructive">{errors.subject}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="message" isRequired>
                                    Pesan
                                </Label>
                                <Textarea
                                    id="message"
                                    name="message"
                                    rows={4}
                                    required
                                    value={data.message}
                                    maxLength={255}
                                    aria-invalid={Boolean(errors.message)}
                                    onChange={(event) => setData('message', event.target.value)}
                                    className="min-h-[160px]"
                                />
                                {errors.message && <p className="text-sm text-destructive">{errors.message}</p>}
                            </div>

                            <Separator />

                            <div className="flex justify-end gap-2">
                                <Button type="button" variant="destructive" onClick={() => reset()}>
                                    <RotateCcw className="size-4" aria-hidden="true" />
                                    Ulangi
                                </Button>
                                <Button type="submit" disabled={processing} className="flex-1 sm:flex-none">
                                    {processing ? (
                                        <>
                                            <Loader2 className="size-4 animate-spin" aria-hidden="true" />
                                            Mengirim...
                                        </>
                                    ) : (
                                        <>
                                            <Send className="size-4" aria-hidden="true" />
                                            Kirim
                                        </>
                                    )}
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>
            </div>
        </UserLayout>
    );
}
