<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Models\TicketReply;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class TicketController extends Controller
{
    public function index(Request $request): InertiaResponse
    {
        $userId = $this->userId($request);

        $query = Ticket::where('user_id', $userId);

        $this->applyTableSort($query, $request, 'id', 'desc', 'ticket');

        $tickets = $query
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Ticket $ticket) => [
                'id' => (int) $ticket->id,
                'subject' => $ticket->subject,
                'type' => $ticket->type,
                'status' => $ticket->status,
                'is_read_user' => (int) $ticket->is_read_user,
                'created_at' => $ticket->created_at,
                'updated_at' => $ticket->updated_at,
            ]);

        return Inertia::render('user/ticket/index', [
            'tickets' => $tickets,
        ]);
    }

    public function create(): InertiaResponse
    {
        return Inertia::render('user/ticket/new');
    }

    public function store(Request $request): RedirectResponse
    {
        $userId = $this->userId($request);
        $this->normalizeMessageAlias($request);

        // Panjang mengikuti CI Ticket::submit(): subject max 50, msg max 255.
        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:50'],
            'message' => ['required', 'string', 'max:255'],
        ], [
            'subject.required' => 'Subjek wajib diisi.',
            'subject.max' => 'Subjek maksimal 50 karakter.',
            'message.required' => 'Pesan wajib diisi.',
            'message.max' => 'Pesan maksimal 255 karakter.',
        ]);

        $subject = trim($validated['subject']);

        // Select web mengirim label ('Pesanan'/'Layanan'/'Lainnya'); subject
        // teks bebas lama tetap diterima dan dipetakan ke 'lainnya'.
        $type = match ($subject) {
            'Pesanan' => 'order',
            'Layanan' => 'layanan',
            default => 'lainnya',
        };

        $now = now()->toDateTimeString();

        $ticket = DB::transaction(function () use ($userId, $subject, $type, $validated, $now) {
            $ticket = Ticket::create([
                'user_id' => $userId,
                'type' => $type,
                'subject' => $subject,
                'status' => 'Waiting',
                'is_read_admin' => 0,
                'is_read_user' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            TicketReply::create([
                'ticket_id' => $ticket->id,
                'sender' => 'user',
                'msg' => trim($validated['message']),
                'created_at' => $now,
            ]);

            return $ticket;
        });

        return redirect("/ticket/{$ticket->id}")
            ->with('responseSuccess', 'Tiket berhasil dibuat.');
    }

    public function show(Request $request, $id): InertiaResponse
    {
        $ticket = $this->ownedTicket($request, $id);

        // Urutan insert (id) adalah sumber kebenaran: timestamp data legacy
        // (WIB) dan baris baru Laravel bisa berasal dari zona berbeda, jadi
        // jangan pernah mengurutkan balasan berdasarkan created_at.
        $replies = $ticket->replies()
            ->orderBy('id')
            ->get(['id', 'ticket_id', 'sender', 'msg', 'created_at'])
            ->map(fn (TicketReply $reply) => [
                'id' => (int) $reply->id,
                'sender' => $reply->sender,
                'sender_label' => $reply->sender === 'admin' ? 'Admin' : 'Anda',
                'message' => $reply->msg,
                'msg' => $reply->msg,
                'created_at' => $reply->created_at,
            ])
            ->values();

        return Inertia::render('user/ticket/detail', [
            'ticket' => [
                'id' => (int) $ticket->id,
                'subject' => $ticket->subject,
                'type' => $ticket->type,
                'status' => $ticket->status,
                'is_read_user' => (int) $ticket->is_read_user,
                'created_at' => $ticket->created_at,
                'updated_at' => $ticket->updated_at,
            ],
            'replies' => $replies,
        ]);
    }

    public function reply(Request $request, $id): RedirectResponse
    {
        $userId = $this->userId($request);
        $ticket = $this->ownedTicket($request, $id);
        $this->normalizeMessageAlias($request);

        // CI Ticket::reply() tidak menetapkan batas panjang, pakai maks 5000.
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:5000'],
        ], [
            'message.required' => 'Pesan wajib diisi.',
            'message.max' => 'Pesan maksimal 5000 karakter.',
        ]);

        if ($ticket->status === 'Closed') {
            return redirect("/ticket/{$ticket->id}")
                ->with('responseError', 'Tiket sudah ditutup.');
        }

        $now = now()->toDateTimeString();

        DB::transaction(function () use ($ticket, $validated, $userId, $now) {
            TicketReply::create([
                'ticket_id' => $ticket->id,
                'sender' => 'user',
                'msg' => trim($validated['message']),
                'created_at' => $now,
            ]);

            $ticket->update([
                'is_read_admin' => 0,
                'is_read_user' => 1,
                'status' => 'User Reply',
                'updated_at' => $now,
            ]);
        });

        return redirect("/ticket/{$ticket->id}")
            ->with('responseSuccess', 'Balasan berhasil dikirim.');
    }

    private function userId(Request $request): int
    {
        $user = $request->user();

        if (! $user) {
            abort(401);
        }

        return (int) $user->getKey();
    }

    private function ownedTicket(Request $request, $id): Ticket
    {
        return Ticket::where('id', $id)
            ->where('user_id', $this->userId($request))
            ->firstOrFail();
    }

    private function normalizeMessageAlias(Request $request): void
    {
        // Nama field CI lama adalah "msg"; form baru memakai "message".
        if (! $request->has('message') && $request->has('msg')) {
            $request->merge(['message' => $request->input('msg')]);
        }
    }
}
