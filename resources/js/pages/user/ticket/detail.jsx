import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft, BadgeCheck, Clock, Info, Loader2, Lock, Reply, RotateCcw, Send, User } from 'lucide-react';
import { useEffect, useRef } from 'react';

import { Badge } from '../../../components/ui/badge.jsx';
import { Button, buttonVariants } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Separator } from '../../../components/ui/separator.jsx';
import { Textarea } from '../../../components/ui/textarea.jsx';
import UserLayout from '../../../Layouts/UserLayout.jsx';
import { cn } from '../../../lib/utils.js';

/**
 * Detail & balasan tiket — pola UI wuzzuser `pages/user/ticket/reply.jsx`:
 * grid 12 kolom (utas chat col-span-8, info tiket col-span-4), tombol
 * kembali kecil, area percakapan berborder yang bisa di-scroll dengan
 * bubble user rata kanan (bg primary) dan bubble admin rata kiri (bg
 * muted) masing-masing dengan avatar ikon, auto-scroll ke pesan
 * terbaru, serta form balas di bawah utas pada kartu yang sama.
 *
 * Hanya PRESENTASI yang berubah. Handler/props dipertahankan persis:
 * props { ticket, replies }, form message POST /ticket/{id}/reply
 * (onSuccess reset('message')), tombol Ulangi = reset(), kondisi
 * tertutup `status === 'Closed'`, pembagi tanggal dan label waktu
 * relatif existing, serta field info existing (ID Tiket, Subjek, Tipe,
 * Status, Pembaruan Terakhir).
 */
/** Meniru Lib::time_elapsed_string CI ("baru saja" / "X jam yang lalu"). */
function timeElapsed(value) {
    if (!value) {
        return '-';
    }

    const date = new Date(String(value).replace(' ', 'T'));

    if (Number.isNaN(date.getTime())) {
        return value;
    }

    const diffSeconds = Math.max(0, Math.floor((Date.now() - date.getTime()) / 1000));

    if (diffSeconds < 60) {
        return 'baru saja';
    }

    const units = [
        ['tahun', 31536000],
        ['bulan', 2592000],
        ['minggu', 604800],
        ['hari', 86400],
        ['jam', 3600],
        ['menit', 60],
        ['detik', 1],
    ];

    for (const [label, seconds] of units) {
        const amount = Math.floor(diffSeconds / seconds);

        if (amount >= 1) {
            return `${amount} ${label} yang lalu`;
        }
    }

    return 'baru saja';
}

/** Label tipe existing: order→Pesanan, deposit→Deposit, service→Layanan, lainnya→Lainnya. */
function typeLabel(value) {
    switch (String(value ?? '').toLowerCase()) {
        case 'order':
            return 'Pesanan';
        case 'deposit':
            return 'Deposit';
        case 'service':
        case 'layanan':
            return 'Layanan';
        case 'api':
            return 'API';
        default:
            return 'Lainnya';
    }
}

/** Mapping varian Badge status existing ke varian shadcn. */
const STATUS_VARIANTS = {
    Waiting: 'amber',
    'User Reply': 'blue',
    Responded: 'green',
    Closed: 'red',
};

const STATUS_ICONS = {
    Waiting: Clock,
    'User Reply': Reply,
    Responded: BadgeCheck,
    Closed: Lock,
};

function dateKey(value) {
    return String(value ?? '').slice(0, 10);
}

function PersonAvatar({ isUser }) {
    return (
        <span
            className={cn(
                'flex size-10 shrink-0 items-center justify-center rounded-full text-white',
                isUser ? 'bg-primary' : 'bg-muted-foreground',
            )}
            aria-hidden="true"
        >
            <User className="size-5" />
        </span>
    );
}

export default function TicketDetail({ ticket, replies }) {
    const scrollAreaRef = useRef(null);

    const messages = Array.isArray(replies) ? replies : [];
    const isClosed = ticket?.status === 'Closed';

    const { data, setData, post, processing, errors, reset } = useForm({
        message: '',
    });

    // Pola wuzzuser reply.jsx: gulir ke pesan terbaru saat jumlah pesan berubah.
    useEffect(() => {
        scrollAreaRef.current?.scrollIntoView();
    }, [messages.length]);

    if (!ticket) {
        return (
            <UserLayout>
                <Head title="Detail Tiket" />
                <Card>
                    <CardContent>
                        <p className="text-sm text-muted-foreground">Tiket tidak ditemukan.</p>
                    </CardContent>
                </Card>
            </UserLayout>
        );
    }

    const submit = (event) => {
        event.preventDefault();
        post(`/ticket/${ticket.id}/reply`, {
            onSuccess: () => reset('message'),
        });
    };

    const messagesWithDividers = messages.map((reply, index) => ({
        ...reply,
        showDivider: index === 0 || dateKey(messages[index - 1]?.created_at) !== dateKey(reply.created_at),
    }));

    const StatusIcon = STATUS_ICONS[ticket.status] ?? Clock;

    const infoRows = [
        { label: 'ID Tiket', value: ticket.id },
        { label: 'Subjek', value: ticket.subject },
        { label: 'Tipe', value: typeLabel(ticket.type) },
        {
            label: 'Status',
            value: (
                <Badge variant={STATUS_VARIANTS[ticket.status] ?? 'secondary'} className="mt-1 uppercase">
                    <StatusIcon aria-hidden="true" />
                    {ticket.status}
                </Badge>
            ),
        },
        { label: 'Pembaruan Terakhir', value: timeElapsed(ticket.updated_at) },
    ];

    return (
        <UserLayout>
            <Head title={`Tiket #${ticket.id}`} />

            <div className="space-y-6">
                <div className="flex flex-wrap items-center gap-2">
                    <Link href="/ticket" className={cn(buttonVariants({ variant: 'default', size: 'sm' }))}>
                        <ArrowLeft className="size-4" aria-hidden="true" />
                        Kembali
                    </Link>
                </div>

                <div className="grid grid-cols-1 items-start gap-6 lg:grid-cols-12">
                    <div className="lg:col-span-8">
                        <Card>
                            <CardHeader>
                                <CardTitle className="flex items-center gap-2 text-base">
                                    <Reply className="size-4 text-primary" aria-hidden="true" />
                                    Balas Tiket
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-4 pt-3">
                                <div className="max-h-96 overflow-y-auto rounded-xl border py-3">
                                    <div className="px-4">
                                        {messagesWithDividers.length === 0 ? (
                                            <p className="py-8 text-center text-sm text-muted-foreground">Belum ada pesan.</p>
                                        ) : (
                                            messagesWithDividers.map((reply) => {
                                                const isUser = reply.sender === 'user';
                                                const label = reply.sender_label ?? (isUser ? 'Anda' : 'Admin');

                                                return (
                                                    <div key={reply.id}>
                                                        {reply.showDivider && (
                                                            <div className="py-2 text-center">
                                                                <span className="text-sm text-muted-foreground">
                                                                    {timeElapsed(reply.created_at)}
                                                                </span>
                                                            </div>
                                                        )}
                                                        <div className={cn('mb-4 flex items-end', isUser ? 'justify-end' : 'justify-start')}>
                                                            {!isUser && <PersonAvatar isUser={false} />}
                                                            <div className={cn('max-w-lg', isUser ? 'mr-2' : 'ml-2')}>
                                                                <div
                                                                    className={cn(
                                                                        'px-4 py-1.5 text-sm break-words whitespace-pre-line',
                                                                        isUser
                                                                            ? 'rounded-tl-3xl rounded-tr-xl rounded-bl-3xl bg-primary text-primary-foreground'
                                                                            : 'rounded-tl-xl rounded-tr-3xl rounded-br-3xl bg-muted text-muted-foreground',
                                                                    )}
                                                                >
                                                                    {reply.message ?? reply.msg}
                                                                </div>
                                                                <p className={cn('mt-1 text-xs text-muted-foreground', isUser && 'text-right')}>
                                                                    <span className="font-bold">{label}</span> · {timeElapsed(reply.created_at)}
                                                                </p>
                                                            </div>
                                                            {isUser && <PersonAvatar isUser />}
                                                        </div>
                                                    </div>
                                                );
                                            })
                                        )}
                                        <div ref={scrollAreaRef} />
                                    </div>
                                </div>

                                {isClosed ? (
                                    <p className="text-center font-bold text-destructive">Tiket sudah ditutup.</p>
                                ) : (
                                    <form onSubmit={submit} className="grid gap-2" autoComplete="off">
                                        <Label htmlFor="message" isRequired>
                                            Pesan
                                        </Label>
                                        <Textarea
                                            id="message"
                                            name="message"
                                            rows={4}
                                            value={data.message}
                                            aria-invalid={Boolean(errors.message)}
                                            onChange={(event) => setData('message', event.target.value)}
                                        />
                                        {errors.message && <p className="text-sm text-destructive">{errors.message}</p>}
                                        <Separator />
                                        <div className="flex gap-2">
                                            <Button type="button" variant="destructive" onClick={() => reset()}>
                                                <RotateCcw className="size-4" aria-hidden="true" />
                                                Ulangi
                                            </Button>
                                            <Button type="submit" disabled={processing} className="flex-1">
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
                                )}
                            </CardContent>
                        </Card>
                    </div>

                    <div className="lg:col-span-4">
                        <Card>
                            <CardHeader>
                                <CardTitle className="flex items-center gap-2 text-base">
                                    <Info className="size-4 text-primary" aria-hidden="true" />
                                    Informasi
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-3 p-3">
                                {infoRows.map((row, index) => (
                                    <div key={row.label} className={cn(index > 0 && 'border-t pt-3')}>
                                        <h3 className="mb-1 text-sm font-semibold">{row.label}</h3>
                                        <div className="text-sm break-words text-muted-foreground">{row.value}</div>
                                    </div>
                                ))}
                            </CardContent>
                        </Card>
                    </div>
                </div>
            </div>
        </UserLayout>
    );
}
