<?php

namespace App\Http\Controllers\Ajax;

use App\Http\Controllers\Controller;
use App\Models\DepositMethod;
use App\Models\LogBalanceUsage;
use App\Models\Service;
use App\Models\Ticket;
use App\Models\TicketReply;
use App\Models\User;
use App\Models\UserRefferal;
use App\Services\Deposit\DepositCreationException;
use App\Services\Deposit\DepositCreationService;
use App\Services\Order\OrderPlacementException;
use App\Services\Order\OrderPlacementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Porting endpoint AJAX tulis CI:
 *  - request/Deposit.php::new()
 *  - request/Order.php::{single,massal}
 *  - request/Staff.php::{add_user,balance_transfer}
 *  - request/Ticket.php::{new,reply}
 *
 * Kontrak JSON dibekukan persis CI: {result, type, msg, redirect_url?};
 * semua respons HTTP 200. `type` = 'form-validation' (msg objek per
 * field) atau 'alert' (msg string).
 *
 * Order & deposit mendelegasikan seluruh aturan bisnis ke service yang
 * sudah diporting (OrderPlacementService / DepositCreationService),
 * sehingga tidak ada Http:: di unit ini. Staff & ticket meniru controller
 * lama (StaffController / TicketController) karena logikanya memang
 * hidup di sana: validasi + transaksi + log saldo + referral.
 *
 * Gate CI yang tidak dapat direplikasi apa adanya:
 *  - `is_ajax_request()` / redirect `auth/logout` diganti guard JSON.
 *  - Level Member ditolak untuk endpoint staff (CI redirect ke base).
 */
class LegacyWriteAjaxController extends Controller
{
    /**
     * Harga & bonus pendaftaran pengguna baru per level (CI request/Staff).
     *
     * @var array<string, array{price: int, bonus: int}>
     */
    private const PRICE_BONUS = [
        'Member' => ['price' => 0, 'bonus' => 0],
        // 'Agen' => ['price' => 35000, 'bonus' => 10000], // nonaktif di CI
        'Reseller' => ['price' => 100000, 'bonus' => 50000],
    ];

    public function __construct(
        private readonly OrderPlacementService $orderPlacementService,
        private readonly DepositCreationService $depositCreationService,
    ) {
    }

    public function depositNew(Request $request): JsonResponse
    {
        $user = $this->authUser($request);

        if (! $user) {
            return $this->authRequired();
        }

        $validator = Validator::make($request->all(), [
            'method' => ['required', 'numeric'],
            'phone_number' => ['nullable', 'numeric'],
            'amount' => ['required', 'numeric'],
        ]);

        if ($validator->fails()) {
            return $this->formValidation($validator);
        }

        $phoneNumber = $request->filled('phone_number')
            ? (string) $request->input('phone_number')
            : null;

        try {
            $result = $this->depositCreationService->create($user, [
                'method_id' => $request->input('method'),
                'amount' => $request->input('amount'),
                'phone_number' => $phoneNumber,
            ]);
        } catch (DepositCreationException $e) {
            return $this->depositError($e->getMessage());
        }

        $deposit = $result['deposit'];
        $redirectUrl = $result['redirect_url'];
        $redirectUrl = is_string($redirectUrl) && $redirectUrl !== ''
            ? $redirectUrl
            : url('/deposit/invoice/' . $deposit->id);

        return $this->json(true, 'alert', 'Deposit berhasil dibuat!', $redirectUrl);
    }

    public function orderSingle(Request $request): JsonResponse
    {
        $user = $this->authUser($request);

        if (! $user) {
            return $this->authRequired();
        }

        $validator = Validator::make($request->all(), [
            'category' => ['nullable'],
            'target' => ['required'],
            'service' => ['required', 'numeric'],
            'quantity' => ['nullable', 'numeric'],
        ]);

        if ($validator->fails()) {
            return $this->formValidation($validator);
        }

        $data = [
            'service_id' => $request->input('service'),
            'target' => $this->stripTags((string) $request->input('target')),
            'quantity' => $request->input('quantity'),
            'custom_comments' => $this->nullableStripTags($request->input('custom_comments')),
            'custom_link' => $this->nullableStripTags($request->input('custom_link')),
            'ip_address' => $request->ip(),
        ];

        $idempotencyKey = $request->input('idempotency_key');
        if (! is_scalar($idempotencyKey) || trim((string) $idempotencyKey) === '') {
            $idempotencyKey = $request->header('Idempotency-Key');
        }
        if (is_scalar($idempotencyKey) && trim((string) $idempotencyKey) !== '') {
            $data['idempotency_key'] = (string) $idempotencyKey;
        }

        try {
            $this->orderPlacementService->place($user, $data, 'web');
        } catch (OrderPlacementException $e) {
            return $this->orderError($e->getMessage());
        }

        return $this->json(true, 'alert', 'Pesanan berhasil dibuat!', url('/order/single'));
    }

    public function orderMassal(Request $request): JsonResponse
    {
        $user = $this->authUser($request);

        if (! $user) {
            return $this->authRequired();
        }

        $validator = Validator::make($request->all(), [
            'service' => ['required', 'numeric'],
            'data_order' => ['required'],
        ]);

        if ($validator->fails()) {
            return $this->formValidation($validator);
        }

        $service = Service::query()
            ->whereKey((int) $request->input('service'))
            ->where('status', 1)
            ->first();

        if (! $service) {
            return $this->json(false, 'form-validation', [
                'service' => 'Layanan tidak tersedia',
            ]);
        }

        // CI massal hanya melayani layanan bertipe Default.
        if ((string) $service->type !== 'Default') {
            return $this->json(false, 'form-validation', [
                'service' => 'Layanan ini tidak dapat dipesan melalui halaman ini.',
            ]);
        }

        $raw = (string) $request->input('data_order');
        $raw = str_replace('\r\n', "\r\n", $raw);
        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        $lines = array_values(array_filter($lines, static fn (string $line): bool => trim($line) !== ''));

        if (count($lines) > 50) {
            return $this->json(false, 'alert', 'Maksimal 50 baris perintah.');
        }

        foreach ($lines as $line) {
            $parts = explode('|', $line);

            if (count($parts) !== 2 || ! is_numeric(trim($parts[1]))) {
                continue;
            }

            try {
                $this->orderPlacementService->place($user, [
                    'service_id' => $service->id,
                    'target' => $this->stripTags(trim($parts[0])),
                    'quantity' => trim($parts[1]),
                    'ip_address' => $request->ip(),
                ], 'web');
            } catch (OrderPlacementException) {
                // CI mencatat kegagalan per baris lalu lanjut; JSON akhir
                // tetap sukses dengan pesan generik.
                continue;
            }
        }

        return $this->json(true, 'alert', 'Pesanan berhasil dibuat!', url('/order'));
    }

    public function staffAddUser(Request $request): JsonResponse
    {
        $user = $this->authUser($request);

        if (! $user) {
            return $this->authRequired();
        }

        $listLevel = $this->creatableLevels((string) $user->level);

        if ($listLevel === []) {
            return $this->forbidden();
        }

        $validator = Validator::make($request->all(), [
            'email' => ['required', 'string', 'email', 'max:255'],
            'full_name' => ['required', 'string', 'regex:/^[A-Za-z0-9 ]+$/', 'min:1', 'max:100'],
            'username' => ['required', 'string', 'regex:/^[A-Za-z0-9]+$/', 'min:5', 'max:12'],
            'password' => ['required', 'string', 'min:5'],
            'level' => ['required', Rule::in($listLevel)],
        ]);

        if ($validator->fails()) {
            return $this->formValidation($validator);
        }

        $validated = $validator->validated();
        $level = (string) $validated['level'];
        $price = self::PRICE_BONUS[$level]['price'];
        $bonus = self::PRICE_BONUS[$level]['bonus'];

        $email = trim((string) $validated['email']);
        $username = trim((string) $validated['username']);

        // Urutan cek CI: saldo pembuat dulu, baru duplikat email/username.
        if ((float) $user->balance < $price) {
            return $this->json(false, 'alert', 'Sisa saldo anda tidak cukup untuk mendaftarkan pengguna');
        }

        if (User::query()->where('email', $email)->exists()) {
            return $this->json(false, 'form-validation', [
                'eamil' => 'Email sudah terdaftar.',
            ]);
        }

        if (User::query()->where('username', $username)->exists()) {
            return $this->json(false, 'form-validation', [
                'username' => 'Username sudah terdaftar.',
            ]);
        }

        $insufficient = false;

        DB::transaction(function () use ($user, $validated, $level, $price, $bonus, $username, $email, &$insufficient): void {
            $parent = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ((float) $parent->balance < $price) {
                $insufficient = true;

                return;
            }

            $beginningBalance = (float) $parent->balance;
            $lastBalance = $beginningBalance - $price;

            $parent->forceFill(['balance' => $lastBalance])->save();

            $newUser = User::create([
                'username' => $username,
                'password' => Hash::make((string) $validated['password']),
                'full_name' => trim((string) $validated['full_name']),
                'email' => $email,
                'level' => $level,
                'balance' => $bonus,
                'status' => 1,
                'api_key' => Str::random(32),
                'verification_key' => Str::random(200),
                'is_verif' => 1,
                'pin' => 0,
                'whitelist_ip' => '',
                'whatsapp_number' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            LogBalanceUsage::query()->create([
                'user_id' => $parent->id,
                'type' => 'minus',
                'category' => 'add user',
                'amount' => $price,
                'beginning_balance' => $beginningBalance,
                'last_balance' => $lastBalance,
                'description' => 'Pendaftaran pengguna #' . $newUser->username . '.',
                'created_at' => now(),
            ]);

            UserRefferal::query()->create([
                'user_id' => $parent->id,
                'user_refferal_id' => $newUser->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        if ($insufficient) {
            return $this->json(false, 'alert', 'Sisa saldo anda tidak cukup untuk mendaftarkan pengguna');
        }

        return $this->json(true, 'alert', 'Pengguna berhasil didaftarkan!', url('/staff/add-user'));
    }

    public function staffBalanceTransfer(Request $request): JsonResponse
    {
        $user = $this->authUser($request);

        if (! $user) {
            return $this->authRequired();
        }

        if ((string) $user->level === 'Member') {
            return $this->forbidden();
        }

        $validator = Validator::make($request->all(), [
            'username' => ['required', 'string'],
            'amount' => ['required', 'numeric', 'gt:999'],
        ]);

        if ($validator->fails()) {
            return $this->formValidation($validator);
        }

        $username = trim((string) $request->input('username'));
        $amount = (float) $request->input('amount');

        $depositMethod = DepositMethod::query()->where('type', 'direct')->first();

        if (! $depositMethod) {
            return $this->json(false, 'alert', 'Fitur ini sementara belum bisa digunakan');
        }

        $targetId = User::query()->where('username', $username)->value('id');

        if ($targetId === null) {
            return $this->json(false, 'form-validation', [
                'username' => 'Username tidak terdaftar.',
            ]);
        }

        $targetId = (int) $targetId;

        if ($targetId === (int) $user->id) {
            return $this->json(false, 'form-validation', [
                'username' => 'Username sama dengan username anda.',
            ]);
        }

        $referrerId = null;
        $referralRow = UserRefferal::query()->where('user_refferal_id', $targetId)->first();

        if ($referralRow !== null
            && (int) $referralRow->user_id !== (int) $user->id
            && (int) $referralRow->user_id !== $targetId
        ) {
            $referrerId = (int) $referralRow->user_id;
        }

        $bonusPercent = (int) (DB::table('website_config')
            ->where('name', 'bonus_refferal')
            ->value('value') ?? 0);

        $lockIds = array_values(array_unique(array_filter([
            (int) $user->id,
            $targetId,
            $referrerId,
        ])));
        sort($lockIds);

        $insufficient = false;
        $sameUser = false;

        DB::transaction(function () use ($user, $username, $amount, $targetId, $referrerId, $bonusPercent, $depositMethod, $lockIds, &$insufficient, &$sameUser): void {
            $locked = [];

            foreach ($lockIds as $lockId) {
                $locked[$lockId] = User::query()->whereKey($lockId)->lockForUpdate()->firstOrFail();
            }

            $sender = $locked[(int) $user->id];
            $target = $locked[$targetId];

            if ((int) $target->id === (int) $sender->id
                || strcasecmp((string) $target->username, (string) $sender->username) === 0
            ) {
                $sameUser = true;

                return;
            }

            if ((float) $sender->balance < $amount) {
                $insufficient = true;

                return;
            }

            $senderBeginning = (float) $sender->balance;
            $senderLast = $senderBeginning - $amount;
            $targetBeginning = (float) $target->balance;
            $targetLast = $targetBeginning + $amount;

            $sender->forceFill(['balance' => $senderLast])->save();
            $target->forceFill(['balance' => $targetLast])->save();

            // LOG PENGIRIM
            LogBalanceUsage::query()->create([
                'user_id' => $sender->id,
                'type' => 'minus',
                'category' => 'balance transfer',
                'amount' => $amount,
                'beginning_balance' => $senderBeginning,
                'last_balance' => $senderLast,
                'description' => 'Transfer saldo ke pengguna #' . $username . '.',
                'created_at' => now(),
            ]);

            // LOG PENERIMA
            LogBalanceUsage::query()->create([
                'user_id' => $target->id,
                'type' => 'plus',
                'category' => 'deposit',
                'amount' => $amount,
                'beginning_balance' => $targetBeginning,
                'last_balance' => $targetLast,
                'description' => 'Transfer saldo dari pengguna #' . $sender->username . '.',
                'created_at' => now(),
            ]);

            if ($referrerId !== null && isset($locked[$referrerId]) && $bonusPercent > 0) {
                $referrer = $locked[$referrerId];
                $bonus = $amount * $bonusPercent / 100;
                $referrerBeginning = (float) $referrer->balance;
                $referrerLast = $referrerBeginning + $bonus;

                $referrer->forceFill(['balance' => $referrerLast])->save();

                LogBalanceUsage::query()->create([
                    'user_id' => $referrer->id,
                    'type' => 'plus',
                    'category' => 'refferal',
                    'amount' => $bonus,
                    'beginning_balance' => $referrerBeginning,
                    'last_balance' => $referrerLast,
                    'description' => 'Bonus refferal dari #' . $target->username . '.',
                    'created_at' => now(),
                ]);
            }

            DB::table('deposit')->insert([
                'user_id' => $target->id,
                'deposit_method_id' => $depositMethod->id,
                'amount' => $amount,
                'balance' => $amount,
                'status' => 'Success',
                'phone_number' => null,
                // Kolom reference NOT NULL di skema Laravel; CI tidak mengisinya.
                'reference' => 'TRF-' . Str::upper(Str::random(20)),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        if ($sameUser) {
            return $this->json(false, 'form-validation', [
                'username' => 'Username sama dengan username anda.',
            ]);
        }

        if ($insufficient) {
            return $this->json(false, 'alert', 'Sisa saldo Anda tidak cukup untuk melakukan transfer saldo');
        }

        return $this->json(true, 'alert', 'Transfer saldo berhasil!', url('/staff/balance-transfer'));
    }

    public function ticketNew(Request $request): JsonResponse
    {
        $user = $this->authUser($request);

        if (! $user) {
            return $this->authRequired();
        }

        $validator = Validator::make($request->all(), [
            'type' => ['required', Rule::in(['order', 'deposit', 'api', 'layanan', 'lainnya'])],
            'subject' => ['required', 'string', 'min:1', 'max:100'],
            'msg' => ['required', 'string', 'min:1', 'max:500'],
        ]);

        if ($validator->fails()) {
            return $this->formValidation($validator);
        }

        DB::transaction(function () use ($user, $request): void {
            $now = now();

            $ticket = Ticket::query()->create([
                'user_id' => $user->id,
                'type' => (string) $request->input('type'),
                'subject' => trim((string) $request->input('subject')),
                'status' => 'Waiting',
                'is_read_user' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            TicketReply::query()->create([
                'ticket_id' => $ticket->id,
                'sender' => 'user',
                'msg' => $this->stripTags((string) $request->input('msg')),
                'created_at' => $now,
            ]);
        });

        return $this->json(true, 'alert', 'Tiket berhasil dikirim!', url('/ticket/history'));
    }

    public function ticketReply(Request $request): JsonResponse
    {
        $user = $this->authUser($request);

        if (! $user) {
            return $this->authRequired();
        }

        $validator = Validator::make($request->all(), [
            'msg' => ['required', 'string', 'min:1', 'max:5000'],
        ]);

        if ($validator->fails()) {
            return $this->formValidation($validator);
        }

        $ticketId = (int) $request->input('id');

        $ticket = Ticket::query()
            ->where('id', $ticketId)
            ->where('user_id', $user->id)
            ->first();

        if (! $ticket) {
            return $this->json(false, 'alert', 'Tiket tidak tersedia');
        }

        if ($this->isTicketClosed($ticket->status)) {
            return $this->json(false, 'alert', 'Tiket sudah ditutup dan tidak dapat dibalas.');
        }

        $failure = null;

        DB::transaction(function () use ($ticket, $request, &$failure): void {
            // Kunci baris tiket agar status tidak berubah menjadi Closed di
            // antara pengecekan dan penulisan balasan.
            $locked = Ticket::query()
                ->whereKey($ticket->id)
                ->where('user_id', $ticket->user_id)
                ->lockForUpdate()
                ->first();

            if (! $locked) {
                $failure = 'not_found';

                return;
            }

            if ($this->isTicketClosed($locked->status)) {
                $failure = 'closed';

                return;
            }

            $now = now();

            TicketReply::query()->create([
                'ticket_id' => $locked->id,
                'sender' => 'user',
                'msg' => $this->stripTags((string) $request->input('msg')),
                'created_at' => $now,
            ]);

            $locked->forceFill([
                'is_read_admin' => 0,
                'status' => 'User Reply',
                'updated_at' => $now,
            ])->save();
        });

        if ($failure === 'not_found') {
            return $this->json(false, 'alert', 'Tiket tidak tersedia');
        }

        if ($failure === 'closed') {
            return $this->json(false, 'alert', 'Tiket sudah ditutup dan tidak dapat dibalas.');
        }

        return $this->json(true, 'alert', 'Balasan berhasil dikirim!', url('/ticket/history'));
    }

    private function isTicketClosed(?string $status): bool
    {
        return in_array(strtolower(trim((string) $status)), ['closed', 'close'], true);
    }

    /**
     * @return array<int, string>
     */
    private function creatableLevels(string $level): array
    {
        return match ($level) {
            'Owner' => ['Member', 'Reseller'],
            'Reseller', 'Agen' => ['Member'],
            default => [],
        };
    }

    private function authUser(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }

    private function orderError(string $message): JsonResponse
    {
        return match ($message) {
            'Layanan tidak tersedia' => $this->json(false, 'form-validation', [
                'service' => 'Layanan tidak tersedia',
            ]),
            'Jumlah pesanan tidak sesuai.' => $this->json(false, 'form-validation', [
                'quantity' => 'Jumlah pesanan tidak sesuai.',
            ]),
            'Target tidak boleh kosong' => $this->json(false, 'form-validation', [
                'target' => 'Target tidak boleh kosong',
            ]),
            'Saldo tidak mencukupi' => $this->json(false, 'alert', 'Saldo anda tidak mencukupi untuk melakukan pesanan ini'),
            default => $this->json(false, 'alert', 'Layanan sedang mengalami gangguan. (CODE A400)'),
        };
    }

    private function depositError(string $message): JsonResponse
    {
        if ($message === 'Metode deposit tidak tersedia') {
            return $this->json(false, 'form-validation', [
                'method' => 'Metode deposit tidak tersedia',
            ]);
        }

        if (str_starts_with($message, 'Jumlah deposit minimal')) {
            return $this->json(false, 'form-validation', [
                'amount' => $message,
            ]);
        }

        if (str_starts_with($message, 'Anda memiliki deposit Pending')) {
            return $this->json(false, 'alert', 'Anda membuat terlalu banyak permintaan deposit, batalkan permintaan sebelumnya.');
        }

        return $this->json(false, 'alert', $message !== '' ? $message : 'Terjadi kesalahan. (CODE A400)');
    }

    private function stripTags(string $value): string
    {
        return trim(strip_tags($value));
    }

    private function nullableStripTags(mixed $value): ?string
    {
        if ($value === null || is_array($value) || is_object($value)) {
            return null;
        }

        $cleaned = $this->stripTags((string) $value);

        return $cleaned === '' ? null : $cleaned;
    }

    private function authRequired(): JsonResponse
    {
        return $this->json(false, 'alert', 'Silakan login terlebih dahulu.');
    }

    private function forbidden(): JsonResponse
    {
        return $this->json(false, 'alert', 'Anda tidak memiliki akses ke fitur ini.');
    }

    /**
     * @param  string|array<string, string>  $msg
     */
    private function json(bool $result, string $type, $msg, ?string $redirectUrl = null): JsonResponse
    {
        $payload = [
            'result' => $result,
            'type' => $type,
            'msg' => $msg,
        ];

        if ($redirectUrl !== null) {
            $payload['redirect_url'] = $redirectUrl;
        }

        return response()->json($payload);
    }

    private function formValidation(\Illuminate\Validation\Validator $validator): JsonResponse
    {
        $messages = [];

        foreach ($validator->errors()->toArray() as $field => $fieldMessages) {
            $messages[$field] = (string) ($fieldMessages[0] ?? '');
        }

        return $this->json(false, 'form-validation', $messages);
    }
}
