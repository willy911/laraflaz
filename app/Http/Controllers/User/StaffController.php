<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\DepositMethod;
use App\Models\LogBalanceUsage;
use App\Models\User;
use App\Models\UserRefferal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Porting Staff CI (controllers/Staff.php + request/Staff.php):
 *  - Semua halaman staff hanya untuk level != Member (CI __construct).
 *  - Tambah pengguna: Owner boleh membuat Member/Reseller, Reseller &
 *    Agen hanya Member. Harga dibayar dari saldo pembuat, pengguna baru
 *    menerima bonus saldo, dicatat di log_balance_usage ('add user') dan
 *    relasinya dicatat di user_refferal (pembuat = user_id).
 *  - Transfer saldo: min > 999 (CI greater_than[999]), penerima dicari
 *    dari username, transfer ke diri sendiri / saldo kurang ditolak,
 *    dua log_balance_usage ('balance transfer' minus + 'deposit' plus),
 *    satu baris deposit 'Success' via deposit_method type=direct, dan
 *    bonus referral sebesar bonus_refferal%% untuk pemilik referral
 *    penerima bila pemiliknya bukan pengirim.
 */
class StaffController extends Controller
{
    /**
     * Harga pendaftaran & bonus saldo pengguna baru per level (CI).
     *
     * @var array<string, array{price: int, bonus: int}>
     */
    private const PRICE_BONUS = [
        'Member' => ['price' => 0, 'bonus' => 0],
        // 'Agen' => ['price' => 35000, 'bonus' => 10000], // nonaktif di CI
        'Reseller' => ['price' => 100000, 'bonus' => 50000],
    ];

    public function index(Request $request): InertiaResponse
    {
        $user = $this->staffUser($request);
        $listLevel = $this->creatableLevels((string) $user->level);

        if ($listLevel === []) {
            abort(403);
        }

        $query = UserRefferal::query()
            ->join('user', 'user.id', '=', 'user_refferal.user_refferal_id')
            ->where('user_refferal.user_id', $user->id)
            ->select([
                'user_refferal.id as referral_id',
                'user_refferal.created_at',
                'user.id',
                'user.username',
                'user.full_name',
                'user.level',
            ]);

        $this->applyTableSort($query, $request, 'id', 'desc', 'user_refferal', [
            'username' => 'user.username',
            'full_name' => 'user.full_name',
            'level' => 'user.level',
        ]);

        $staff = $query
            ->paginate(15)
            ->withQueryString()
            ->through(static fn ($row): array => [
                'id' => (int) $row->id,
                'username' => $row->username,
                'full_name' => $row->full_name,
                'level' => $row->level,
                'created_at' => $row->created_at,
            ]);

        return Inertia::render('user/staff/index', [
            'staff' => $staff,
            'balance' => (float) $user->balance,
            'list_level' => $listLevel,
            'price_bonus' => self::PRICE_BONUS,
        ]);
    }

    public function addUser(Request $request): RedirectResponse
    {
        $user = $this->staffUser($request);
        $listLevel = $this->creatableLevels((string) $user->level);

        if ($listLevel === []) {
            abort(403);
        }

        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('user', 'email')],
            'full_name' => ['required', 'string', 'regex:/^[A-Za-z0-9 ]+$/', 'min:1', 'max:100'],
            'username' => [
                'required', 'string', 'regex:/^[A-Za-z0-9]+$/', 'min:5', 'max:12',
                Rule::unique('user', 'username'),
            ],
            'password' => ['required', 'string', 'min:5'],
            'level' => ['required', Rule::in($listLevel)],
        ], [
            'email.unique' => 'Email sudah terdaftar.',
            'username.unique' => 'Username sudah terdaftar.',
        ]);

        $level = $validated['level'];
        $price = self::PRICE_BONUS[$level]['price'];
        $bonus = self::PRICE_BONUS[$level]['bonus'];

        $insufficient = false;

        DB::transaction(function () use ($user, $validated, $level, $price, $bonus, &$insufficient): void {
            $parent = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ((float) $parent->balance < $price) {
                $insufficient = true;

                return;
            }

            $beginningBalance = (float) $parent->balance;
            $lastBalance = $beginningBalance - $price;

            $parent->forceFill(['balance' => $lastBalance])->save();

            $newUser = User::create([
                'username' => trim($validated['username']),
                'password' => Hash::make($validated['password']),
                'full_name' => trim($validated['full_name']),
                'email' => trim($validated['email']),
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

            LogBalanceUsage::create([
                'user_id' => $parent->id,
                'type' => 'minus',
                'category' => 'add user',
                'amount' => $price,
                'beginning_balance' => $beginningBalance,
                'last_balance' => $lastBalance,
                'description' => 'Pendaftaran pengguna #'.$newUser->username.'.',
                'created_at' => now(),
            ]);

            UserRefferal::create([
                'user_id' => $parent->id,
                'user_refferal_id' => $newUser->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        if ($insufficient) {
            $message = 'Sisa saldo anda tidak cukup untuk mendaftarkan pengguna';

            return back()
                ->withErrors(['balance' => $message])
                ->with('responseError', $message)
                ->withInput($request->except('password'));
        }

        return back()->with('responseSuccess', 'Pengguna berhasil didaftarkan!');
    }

    public function balanceTransfer(Request $request): RedirectResponse
    {
        $user = $this->staffUser($request);

        $validated = $request->validate([
            'username' => ['required', 'string'],
            'amount' => ['required', 'numeric', 'gt:999'],
        ], [
            'amount.gt' => 'Jumlah Transfer Saldo minimal 1.000.',
        ]);

        $username = trim($validated['username']);
        $amount = (float) $validated['amount'];

        $depositMethod = DepositMethod::query()->where('type', 'direct')->first();

        if ($depositMethod === null) {
            $message = 'Fitur ini sementara belum bisa digunakan';

            return back()
                ->withErrors(['amount' => $message])
                ->with('responseError', $message)
                ->withInput();
        }

        $targetId = User::query()->where('username', $username)->value('id');

        if ($targetId === null) {
            throw ValidationException::withMessages([
                'username' => 'Username tidak terdaftar.',
            ]);
        }

        $targetId = (int) $targetId;

        // Bonus referral CI: pemilik referral penerima, kecuali pengirim itu sendiri.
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

        // Kunci semua baris yang terlibat urut id agar tidak deadlock.
        $lockIds = array_values(array_unique(array_filter([
            (int) $user->id,
            $targetId,
            $referrerId,
        ])));
        sort($lockIds);

        DB::transaction(function () use ($user, $username, $amount, $targetId, $referrerId, $bonusPercent, $depositMethod, $lockIds): void {
            $locked = [];

            foreach ($lockIds as $lockId) {
                $locked[$lockId] = User::query()->whereKey($lockId)->lockForUpdate()->firstOrFail();
            }

            $sender = $locked[(int) $user->id];
            $target = $locked[$targetId];

            if ((int) $target->id === (int) $sender->id
                || strcasecmp((string) $target->username, (string) $sender->username) === 0
            ) {
                throw ValidationException::withMessages([
                    'username' => 'Username sama dengan username anda.',
                ]);
            }

            if ((float) $sender->balance < $amount) {
                throw ValidationException::withMessages([
                    'amount' => 'Sisa saldo Anda tidak cukup untuk melakukan transfer saldo',
                ]);
            }

            $senderBeginning = (float) $sender->balance;
            $senderLast = $senderBeginning - $amount;
            $targetBeginning = (float) $target->balance;
            $targetLast = $targetBeginning + $amount;

            $sender->forceFill(['balance' => $senderLast])->save();
            $target->forceFill(['balance' => $targetLast])->save();

            LogBalanceUsage::create([
                'user_id' => $sender->id,
                'type' => 'minus',
                'category' => 'balance transfer',
                'amount' => $amount,
                'beginning_balance' => $senderBeginning,
                'last_balance' => $senderLast,
                'description' => 'Transfer saldo ke pengguna #'.$username.'.',
                'created_at' => now(),
            ]);

            LogBalanceUsage::create([
                'user_id' => $target->id,
                'type' => 'plus',
                'category' => 'deposit',
                'amount' => $amount,
                'beginning_balance' => $targetBeginning,
                'last_balance' => $targetLast,
                'description' => 'Transfer saldo dari pengguna #'.$sender->username.'.',
                'created_at' => now(),
            ]);

            if ($referrerId !== null && isset($locked[$referrerId]) && $bonusPercent > 0) {
                $referrer = $locked[$referrerId];
                $bonus = $amount * $bonusPercent / 100;
                $referrerBeginning = (float) $referrer->balance;
                $referrerLast = $referrerBeginning + $bonus;

                $referrer->forceFill(['balance' => $referrerLast])->save();

                LogBalanceUsage::create([
                    'user_id' => $referrer->id,
                    'type' => 'plus',
                    'category' => 'refferal',
                    'amount' => $bonus,
                    'beginning_balance' => $referrerBeginning,
                    'last_balance' => $referrerLast,
                    'description' => 'Bonus refferal dari #'.$target->username.'.',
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
                'reference' => 'TRF-'.Str::upper(Str::random(20)),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return back()->with(
            'responseSuccess',
            'Transfer saldo berhasil! Username (Penerima): '.$username
            .' - Jumlah Transfer Saldo: Rp '.number_format($amount, 0, ',', '.')
        );
    }

    public function referral(Request $request): InertiaResponse
    {
        $user = $this->staffUser($request);

        $rowsOptions = [10, 25, 50, 100];
        $rows = (int) $request->query('rows', 10);
        $rows = in_array($rows, $rowsOptions, true) ? $rows : 10;

        $startDate = $this->validDate($request->query('start_date')) ?? '2000-01-01';
        $endDate = $this->validDate($request->query('end_date')) ?? now()->endOfMonth()->toDateString();
        $search = is_string($request->query('search')) ? trim($request->query('search')) : '';

        $query = UserRefferal::query()
            ->join('user', 'user.id', '=', 'user_refferal.user_refferal_id')
            ->where('user_refferal.user_id', $user->id)
            ->whereDate('user_refferal.created_at', '>=', $startDate)
            ->whereDate('user_refferal.created_at', '<=', $endDate)
            ->when($search !== '', static fn ($query) => $query->where(
                fn ($inner) => $inner
                    ->where('user.username', 'like', '%'.$search.'%')
                    ->orWhere('user.full_name', 'like', '%'.$search.'%')
            ))
            ->select([
                'user_refferal.id as referral_id',
                'user_refferal.created_at',
                'user.id',
                'user.username',
                'user.full_name',
            ]);

        $this->applyTableSort($query, $request, 'id', 'desc', 'user_refferal', [
            'username' => 'user.username',
            'full_name' => 'user.full_name',
        ]);

        $referrals = $query
            ->paginate($rows)
            ->withQueryString()
            ->through(static fn ($row): array => [
                'id' => (int) $row->id,
                'username' => $row->username,
                'full_name' => $row->full_name,
                'created_at' => $row->created_at,
            ]);

        return Inertia::render('user/staff/referral', [
            'referral_code' => $user->username,
            'referral_url' => url('/register/'.$user->username),
            'referrals' => $referrals,
            'total_data' => $referrals->total(),
            'rows_options' => $rowsOptions,
            'bonus_refferal_percent' => (int) (DB::table('website_config')
                ->where('name', 'bonus_refferal')
                ->value('value') ?? 0),
            'filters' => [
                'search' => $search,
                'start_date' => is_string($request->query('start_date')) ? $request->query('start_date') : '',
                'end_date' => is_string($request->query('end_date')) ? $request->query('end_date') : '',
                'rows' => $rows,
            ],
        ]);
    }

    /**
     * User login; halaman staff CI menolak level Member.
     */
    private function staffUser(Request $request): User
    {
        $user = $request->user();

        if ($user === null) {
            abort(401);
        }

        if ((string) $user->level === 'Member') {
            abort(403);
        }

        return $user;
    }

    /**
     * Level yang boleh dibuat oleh user dengan level tertentu (CI add_user).
     *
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

    private function validDate(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }
}
