<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Models\TicketReply;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin tiket — port CI admin/Ticket (index, delete, status, submit/reply).
 *
 * Balasan admin mengikuti CI reply() persis: insert ticket_reply sender
 * 'admin' dengan msg strip_tags, lalu status tiket menjadi 'Responded',
 * is_read_user = 0, is_read_admin = 1, updated_at diperbarui — semua dalam
 * satu transaksi. CI admin reply tidak memeriksa status Closed (balasan
 * pada tiket Closed tetap diterima dan statusnya menjadi Responded);
 * perilaku itu dipertahankan di sini. Membuka show() menandai
 * is_read_admin = 1 seperti CI yang menandainya saat halaman reply dibuka.
 */
class TicketController extends Controller
{
    /** Daftar status persis CI admin/Ticket::index()/status(). */
    public const STATUSES = ['Waiting', 'User Reply', 'Responded', 'Closed'];

    /** Tipe tiket persis CI admin/Ticket::submit(). */
    public const TYPES = ['order', 'deposit', 'api', 'layanan', 'lainnya'];

    private const INDEX_PATH = '/admin/ticket';

    public function index(Request $request): InertiaResponse
    {
        $status = (string) $request->query('status', '');
        $search = trim((string) $request->query('search', ''));

        $ticketsQuery = Ticket::query()
            ->leftJoin('user as u', 'u.id', '=', 'ticket.user_id')
            ->when($status !== '', fn ($query) => $query->where('ticket.status', $status))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    if (ctype_digit($search)) {
                        $query->where('ticket.id', (int) $search);
                    }
                    $query->orWhere('u.username', 'like', '%'.$search.'%')
                        ->orWhere('ticket.subject', 'like', '%'.$search.'%');
                });
            });

        $tickets = $this->applyTableSort($ticketsQuery, $request, 'updated_at', 'desc', 'ticket', [
            'username' => 'u.username',
        ])
            // Tie-breaker lama dipertahankan (default: updated_at DESC, id DESC).
            ->orderByDesc('ticket.id')
            ->select([
                'ticket.id', 'ticket.user_id', 'u.username', 'ticket.type',
                'ticket.subject', 'ticket.status',
                'ticket.is_read_admin', 'ticket.is_read_user',
                'ticket.created_at', 'ticket.updated_at',
            ])
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Ticket $ticket): array => $this->safeTicket($ticket));

        return Inertia::render('admin/tickets/Index', [
            'tickets' => $tickets,
            'filters' => [
                'status' => $status,
                'search' => $search,
            ],
            'statuses' => self::STATUSES,
            'types' => self::TYPES,
        ]);
    }

    public function show(Request $request, int $id): InertiaResponse|JsonResponse
    {
        $ticket = $this->findTicketForDetail($id);

        $data = [
            'ticket' => $this->safeTicket($ticket, true),
        ];

        if ($request->wantsJson()) {
            return response()->json($data);
        }

        return Inertia::render('admin/tickets/Show', $data);
    }

    /**
     * Detail balasan/chat tiket — dipisah dari show() agar modal Detail
     * cukup memuat tiket dan modal Balas memuat tiket + replies.
     */
    public function showReply(Request $request, int $id): InertiaResponse|JsonResponse
    {
        $ticket = $this->findTicketForDetail($id);

        // Urutan insert (id) adalah sumber kebenaran: timestamp data legacy
        // (WIB) dan baris baru Laravel bisa berasal dari zona berbeda, jadi
        // jangan pernah mengurutkan balasan berdasarkan created_at.
        $replies = $ticket->replies()
            ->orderBy('id')
            ->get(['id', 'ticket_id', 'sender', 'msg', 'created_at'])
            ->map(fn (TicketReply $reply): array => [
                'id' => (int) $reply->id,
                'sender' => $reply->sender,
                'sender_label' => $reply->sender === 'admin' ? 'Admin' : 'User',
                'message' => $reply->msg,
                'msg' => $reply->msg,
                'created_at' => $reply->created_at,
            ])
            ->values();

        $data = [
            'ticket' => $this->safeTicket($ticket, true),
            'replies' => $replies,
        ];

        if ($request->wantsJson()) {
            return response()->json($data);
        }

        return Inertia::render('admin/tickets/Reply', $data);
    }

    public function reply(Request $request, $id): RedirectResponse
    {
        $ticket = Ticket::query()->findOrFail($id);
        $this->normalizeMessageAlias($request);

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:5000'],
        ], [
            'message.required' => 'Pesan wajib diisi.',
            'message.max' => 'Pesan maksimal 5000 karakter.',
        ]);

        $now = now()->toDateTimeString();
        $message = strip_tags(trim($validated['message']));

        DB::transaction(function () use ($ticket, $message, $now) {
            TicketReply::query()->create([
                'ticket_id' => (int) $ticket->id,
                'sender' => 'admin',
                'msg' => $message,
                'created_at' => $now,
            ]);

            // Status persis CI admin reply(): 'Responded'.
            $ticket->forceFill([
                'is_read_admin' => 1,
                'is_read_user' => 0,
                'status' => 'Responded',
                'updated_at' => $now,
            ])->save();
        });

        return back(fallback: self::INDEX_PATH.'/'.$ticket->id)
            ->with('responseSuccess', 'Balasan berhasil dikirim.');
    }

    public function updateStatus(Request $request, $id): RedirectResponse|JsonResponse
    {
        $ticket = Ticket::query()->findOrFail($id);

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', self::STATUSES)],
        ], [
            'status.required' => 'Status wajib diisi.',
            'status.in' => 'Status tidak valid.',
        ]);

        $ticket->forceFill([
            'status' => $validated['status'],
            'updated_at' => now()->toDateTimeString(),
        ])->save();

        $message = 'Data #'.$ticket->id.' berhasil diubah.';

        if ($request->wantsJson()) {
            return response()->json([
                'status' => true,
                'message' => $message,
                'ticket' => [
                    'id' => (int) $ticket->id,
                    'status' => $ticket->status,
                    'updated_at' => $ticket->updated_at,
                ],
            ]);
        }

        return back(fallback: self::INDEX_PATH.'/'.$ticket->id)
            ->with('responseSuccess', $message);
    }

    public function destroy(Request $request, $id): RedirectResponse
    {
        $ticket = Ticket::query()->findOrFail($id);

        DB::transaction(function () use ($ticket) {
            TicketReply::query()->where('ticket_id', $ticket->id)->delete();
            $ticket->delete();
        });

        return redirect(self::INDEX_PATH)
            ->with('responseSuccess', 'Data #'.$id.' berhasil dihapus.');
    }

    public function bulkDestroy(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ], [
            'ids.required' => 'Pilih minimal satu tiket.',
            'ids.min' => 'Pilih minimal satu tiket.',
            'ids.max' => 'Maksimal 500 tiket sekali hapus.',
        ]);

        $ids = array_values(array_map(static fn ($id): int => (int) $id, $validated['ids']));

        $deleted = DB::transaction(function () use ($ids): int {
            TicketReply::query()->whereIn('ticket_id', $ids)->delete();

            return Ticket::query()->whereIn('id', $ids)->delete();
        });

        $message = "{$deleted} tiket berhasil dihapus.";

        if ($request->wantsJson()) {
            return response()->json(['status' => true, 'message' => $message]);
        }

        return redirect()->back(fallback: self::INDEX_PATH)
            ->with('responseSuccess', $message);
    }

    /**
     * Ambil tiket untuk halaman detail/balasan (join user) dan tandai
     * is_read_admin = 1 seperti CI saat halaman reply dibuka.
     */
    private function findTicketForDetail(int $id): Ticket
    {
        $ticket = Ticket::query()
            ->leftJoin('user as u', 'u.id', '=', 'ticket.user_id')
            ->where('ticket.id', $id)
            ->select([
                'ticket.id', 'ticket.user_id', 'u.username', 'u.full_name as user_full_name',
                'ticket.type', 'ticket.subject', 'ticket.status',
                'ticket.is_read_admin', 'ticket.is_read_user',
                'ticket.created_at', 'ticket.updated_at',
            ])
            ->first();

        abort_if($ticket === null, 404);

        // CI reply(): membuka tiket menandai sudah dibaca admin.
        if ((int) $ticket->is_read_admin !== 1) {
            Ticket::query()->where('id', $ticket->id)->update(['is_read_admin' => 1]);
            $ticket->forceFill(['is_read_admin' => 1]);
        }

        return $ticket;
    }

    /** @return array<string, mixed> */
    private function safeTicket(Ticket $ticket, bool $detail = false): array
    {
        $data = [
            'id' => (int) $ticket->id,
            'user_id' => (int) $ticket->user_id,
            'username' => $ticket->getAttribute('username'),
            'type' => $ticket->type,
            'subject' => $ticket->subject,
            'status' => $ticket->status,
            'is_read_admin' => (int) $ticket->is_read_admin,
            'is_read_user' => (int) $ticket->is_read_user,
            'created_at' => $ticket->created_at,
            'updated_at' => $ticket->updated_at,
        ];

        if ($detail) {
            $data['user_full_name'] = $ticket->getAttribute('user_full_name');
        }

        return $data;
    }

    private function normalizeMessageAlias(Request $request): void
    {
        // Nama field CI lama adalah "msg"; form baru memakai "message".
        if (! $request->has('message') && $request->has('msg')) {
            $request->merge(['message' => $request->input('msg')]);
        }
    }
}
