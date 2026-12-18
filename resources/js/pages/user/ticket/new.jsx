import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft, Loader2, MessageSquareText, RotateCcw, Send } from 'lucide-react';

import { Button, buttonVariants } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Separator } from '../../../components/ui/separator.jsx';
import { Textarea } from '../../../components/ui/textarea.jsx';
import UserLayout from '../../../Layouts/UserLayout.jsx';
import { cn } from '../../../lib/utils.js';

/**
 * Buat tiket baru — pola UI wuzzuser `pages/user/ticket/send.jsx`:
 * kolom sempit terpusat (`sm:max-w-md`), tombol kembali kecil di atas
 * kartu, Card dengan header judul, form `grid gap-4` berisi
 * Label + Input/Textarea, tombol kirim selebar kolom.
 *
 * Hanya PRESENTASI yang berubah. Handler/field dipertahankan persis:
 * useForm { subject, message }, POST /ticket, tombol Ulangi = reset(),
 * maxLength existing (subject 50, message 255), dan tampilan error field.
 *
 * Deviasi dari wuzzuser: field departemen/data_id/request tidak
 * ditampilkan karena TicketController::store Laravel tidak menerima
 * field tersebut (type di-hardcode 'lainnya' di backend) — sama seperti
 * halaman existing; tombol Ulangi (reset) dipertahankan dari existing.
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

            <div className="mx-auto flex w-full flex-col items-stretch gap-4 sm:max-w-md">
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
                    <CardContent className="pt-3">
                        <form onSubmit={submit} className="grid gap-4" autoComplete="off">
                            <div className="grid gap-2">
                                <Label htmlFor="subject" isRequired>
                                    Subjek
                                </Label>
                                <Input
                                    id="subject"
                                    type="text"
                                    name="subject"
                                    value={data.subject}
                                    maxLength={50}
                                    aria-invalid={Boolean(errors.subject)}
                                    onChange={(event) => setData('subject', event.target.value)}
                                />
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
