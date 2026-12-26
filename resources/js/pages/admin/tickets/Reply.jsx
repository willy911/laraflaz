import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft, Send } from 'lucide-react';
import { useEffect, useRef } from 'react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Separator } from '../../../components/ui/separator.jsx';
import { Textarea } from '../../../components/ui/textarea.jsx';
import { formatDateTime } from '../../../lib/utils.js';

/**
 * Konten Balas/Chat Tiket: HANYA percakapan + form balasan.
 * Detail tiket (tabel informasi & status) ada di Show.jsx, bukan di sini.
 */
export function TicketReplyContent({ ticket, replies = [], inDialog = false, onReplied }) {
    const replyForm = useForm({ message: '' });
    const scrollRef = useRef(null);
    const safeReplies = Array.isArray(replies) ? replies : [];

    // Gulir ke pesan terbaru saat daftar balasan berubah atau tiket berganti.
    useEffect(() => {
        const container = scrollRef.current;

        if (container) {
            container.scrollTop = container.scrollHeight;
        }
    }, [safeReplies.length, ticket?.id]);

    if (!ticket) {
        return <p className="text-sm text-muted-foreground">Tiket tidak ditemukan.</p>;
    }

    const submitReply = (event) => {
        event.preventDefault();
        replyForm.post(`/admin/ticket/${ticket.id}/reply`, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                replyForm.reset('message');
                onReplied?.();
            },
        });
    };

    const conversationContent =
        safeReplies.length === 0 ? (
            <p className="rounded-lg border border-dashed p-4 text-center text-sm text-muted-foreground">
                Belum ada balasan.
            </p>
        ) : (
            <div ref={scrollRef} className="max-h-96 overflow-y-auto rounded-lg border p-3">
                <ol className="space-y-4">
                    {safeReplies.map((reply) => (
                        <li
                            key={reply.id}
                            className={`w-fit max-w-[85%] rounded-lg border p-4 ${
                                reply.sender === 'admin'
                                    ? 'ml-auto border-primary/20 bg-primary/10'
                                    : 'mr-auto bg-muted/50'
                            }`}
                        >
                            <p className="mb-1 text-xs font-bold tracking-wide text-muted-foreground uppercase">
                                {reply.sender_label ?? (reply.sender === 'admin' ? 'Admin' : 'User')}
                                {reply.created_at ? ` • ${formatDateTime(reply.created_at)}` : ''}
                            </p>
                            <p className="text-sm break-words whitespace-pre-wrap">{reply.message ?? reply.msg}</p>
                        </li>
                    ))}
                </ol>
            </div>
        );

    const replyFormContent = (
        <form onSubmit={submitReply} className="space-y-3">
            <div className="grid gap-2">
                <Label htmlFor="ticket-reply">Pesan balasan</Label>
                <Textarea
                    id="ticket-reply"
                    value={replyForm.data.message}
                    onChange={(e) => replyForm.setData('message', e.target.value)}
                    rows={4}
                    placeholder="Tulis balasan..."
                />
                {replyForm.errors.message && <p className="text-sm text-destructive">{replyForm.errors.message}</p>}
            </div>
            <Button type="submit" disabled={replyForm.processing}>
                <Send className="h-4 w-4" aria-hidden="true" />
                {replyForm.processing ? 'Mengirim...' : 'Kirim Balasan'}
            </Button>
        </form>
    );

    if (inDialog) {
        return (
            <div className="space-y-6">
                <section className="space-y-3">
                    <h3 className="text-base font-semibold text-foreground">Percakapan</h3>
                    {conversationContent}
                </section>

                <Separator />

                <section className="space-y-3">
                    <h3 className="text-base font-semibold text-foreground">Balas Tiket</h3>
                    {replyFormContent}
                </section>
            </div>
        );
    }

    return (
        <div className="space-y-6">
            <Button variant="outline" size="sm" asChild>
                <Link href="/admin/ticket">
                    <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                    Kembali ke daftar tiket
                </Link>
            </Button>

            <Card>
                <CardHeader>
                    <CardTitle>Balas Tiket #{ticket.id}</CardTitle>
                </CardHeader>
                <CardContent className="space-y-6">
                    {conversationContent}

                    <Separator />

                    {replyFormContent}
                </CardContent>
            </Card>
        </div>
    );
}

export default function TicketReply({ ticket, replies = [] }) {
    if (!ticket) {
        return (
            <AdminLayout>
                <Head title="Balas Tiket" />
                <p className="text-sm text-muted-foreground">Tiket tidak ditemukan.</p>
            </AdminLayout>
        );
    }

    return (
        <AdminLayout>
            <Head title={`Balas Tiket #${ticket.id}`} />

            <div className="space-y-6">
                <TicketReplyContent ticket={ticket} replies={replies} />
            </div>
        </AdminLayout>
    );
}
