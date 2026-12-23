<?php

namespace App\Http\Controllers\Callback;

use App\Http\Controllers\Controller;
use App\Models\Deposit;
use App\Services\Payment\DepositCompletionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Penerima notifikasi mutasi bank/e-money — port dari CI Notif.php:
 * gomerchant(), spay(), dana(), ovo(), gopay(), blubca(), jago(), neo(),
 * seabank(), listener().
 *
 * Route FROZEN dipasang mandor (/notif/<nama>); controller ini hanya
 * menerima Illuminate\Http\Request sesuai kontrak tersebut. Parameter
 * dibaca dari $request->all() (GET+POST, meniru $_GET CI).
 *
 * Kredit saldo memakai DepositCompletionService::completePendingByAmount()
 * dengan kontrak ketat (T-03): hanya deposit LOKAL (payment_gateway null
 * atau '') yang berstatus Pending dan beramount persis sama; deposit itu
 * harus TEPAT SATU. Nol, duplikat, atau deposit milik gateway lain tidak
 * dikreditkan. Tidak ada notifikasi eksternal sesudah sukses (CI mengirim
 * pesan WA — sengaja tidak direplikasi, lihat laporan unit ini).
 *
 * Validasi sign: CI membandingkan parameter sign dengan nilai statis di
 * controller asal. Di port ini nilai pembanding dibaca runtime dari
 * website_config (kunci cekmutasi_token) dan dibandingkan dengan
 * hash_equals. Nilai kosong/hilang di DB selalu gagal validasi.
 * Kode HTTP error meniru CI (400/401/403/404), sisanya HTTP 200.
 */
class MutationNotifController extends Controller
{
    /**
     * @var array<string, string|null>
     */
    private array $websiteConfigCache = [];

    private ?DepositCompletionService $completionService = null;

    public function __construct(?DepositCompletionService $completionService = null)
    {
        $this->completionService = $completionService;
    }

    public function gomerchant(Request $request): JsonResponse
    {
        return $this->handleMutation($request, [
            'pkg' => 'com.gojek.gopaymerchant',
            'parse_mode' => 'space_1_dot',
            'mismatch_value' => 'filter_amount',
            'not_found_message' => 'Deposit not found with method OVO pand status Pending',
        ]);
    }

    public function spay(Request $request): JsonResponse
    {
        return $this->handleMutation($request, [
            'pkg' => 'com.shopeepay.id',
            'parse_mode' => 'space_0_dot',
            'mismatch_value' => 'deposit_amount',
            'not_found_message' => 'Deposit not found with method DANA and status Pending',
        ]);
    }

    public function dana(Request $request): JsonResponse
    {
        return $this->handleMutation($request, [
            'pkg' => 'id.dana',
            'parse_mode' => 'space_0_dot',
            'mismatch_value' => 'deposit_amount',
            'not_found_message' => 'Deposit not found with method DANA and status Pending',
        ]);
    }

    public function ovo(Request $request): JsonResponse
    {
        return $this->handleMutation($request, [
            'pkg' => 'ovo.id',
            'parse_mode' => 'space_1_dot',
            'mismatch_value' => 'filter_amount',
            'not_found_message' => 'Deposit not found with method OVO pand status Pending',
        ]);
    }

    public function gopay(Request $request): JsonResponse
    {
        return $this->handleMutation($request, [
            'pkg' => 'com.gojek.gopay',
            'parse_mode' => 'space_0_dot',
            'mismatch_value' => 'deposit_amount',
            'not_found_message' => 'Deposit not found with method GOPAY and status Pending',
        ]);
    }

    public function blubca(Request $request): JsonResponse
    {
        return $this->handleMutation($request, [
            'pkg' => 'com.bcadigital.blu',
            'parse_mode' => 'percent20_0_dot',
            'mismatch_value' => 'filter_amount',
            'not_found_message' => 'Deposit not found with method BLUBCA and status Pending',
        ]);
    }

    public function jago(Request $request): JsonResponse
    {
        return $this->handleMutation($request, [
            'pkg' => 'com.jago.digitalBanking',
            'parse_mode' => 'space_0_dot',
            'mismatch_value' => 'deposit_amount',
            'not_found_message' => 'Deposit not found with method JAGO and status Pending',
        ]);
    }

    public function neo(Request $request): JsonResponse
    {
        return $this->handleMutation($request, [
            'pkg' => 'com.bnc.finance',
            'parse_mode' => 'comma_intval',
            'mismatch_value' => 'deposit_amount',
            'not_found_message' => 'Deposit not found with method JAGO and status Pending',
        ]);
    }

    public function seabank(Request $request): JsonResponse
    {
        return $this->handleMutation($request, [
            'pkg' => 'id.co.bankbkemobile.digitalbank',
            'parse_mode' => 'space_0_dot',
            'mismatch_value' => 'deposit_amount',
            'not_found_message' => 'Deposit not found with method JAGO and status Pending',
        ]);
    }

    public function listener(Request $request): JsonResponse
    {
        return $this->handleMutation($request, [
            'listener' => true,
            'parse_mode' => 'listener',
            'mismatch_value' => 'filter_amount',
            'not_found_message' => null,
            'allowed_pkgs' => [
                'com.bnc.finance',
                'id.dana',
                'com.gojek.app',
                'ovo.id',
                'com.jago.digitalBanking',
                'id.co.bankbkemobile.digitalbank',
                'com.gojek.gopaymerchant',
                'com.shopeepay.id',
                'com.gojek.gopay',
            ],
        ]);
    }

    // ------------------------------------------------------------------
    // Handler bersama
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $config
     */
    private function handleMutation(Request $request, array $config): JsonResponse
    {
        try {
            $all = $request->all();
            $isListener = (bool) ($config['listener'] ?? false);

            if ($all === []) {
                return response()->json(['status' => 'error', 'message' => 'Not found'], 404);
            }

            $expectedToken = $this->websiteConfig('cekmutasi_token');
            $tokenValid = $expectedToken !== null && $expectedToken !== '';

            if ($isListener) {
                $pkg = $this->scalarParam($all, 'pkg');
                $title = $this->scalarParam($all, 'title');
                $content = $this->scalarParam($all, 'content');
                $sign = $this->scalarParam($all, 'sign');

                if ($pkg === '' || $title === '' || $content === '' || $sign === '') {
                    return response()->json(['status' => 'error', 'message' => 'Bad request'], 400);
                }

                if (! $tokenValid || ! hash_equals($expectedToken, $sign)) {
                    return response()->json(['status' => 'error', 'message' => 'Invalid sign or package ID'], 401);
                }

                if (! in_array($pkg, $config['allowed_pkgs'], true)) {
                    return response()->json(['status' => 'error', 'message' => 'Forbidden'], 403);
                }

                $source = $content;
            } else {
                foreach (['pkg', 'bigtext', 'sign'] as $field) {
                    if (! isset($all[$field])) {
                        return response()->json(['status' => 'error', 'message' => 'Bad request'], 400);
                    }
                }

                $pkg = $this->scalarParam($all, 'pkg');
                $sign = $this->scalarParam($all, 'sign');
                $source = $this->scalarParam($all, 'bigtext');

                if ($pkg !== (string) $config['pkg'] || ! $tokenValid || ! hash_equals($expectedToken, $sign)) {
                    return response()->json(['status' => 'error', 'message' => 'Invalid sign or package ID'], 401);
                }
            }

            $amount = $this->parseAmount($source, (string) $config['parse_mode']);

            if ($amount === null) {
                return response()->json(['status' => 'error', 'message' => 'Bad request'], 400);
            }

            // Pengecekan keberadaan hanya untuk memilih teks respons ala CI;
            // penyelesaian + kredit tetap lewat DepositCompletionService.
            // Filter lokal (payment_gateway null/'') harus sama dengan
            // kontrak ketat service agar pesan not-found/mismatch konsisten.
            $existing = Deposit::query()
                ->where('amount', $amount)
                ->where('status', 'Pending')
                ->where(function ($query) {
                    $query->whereNull('payment_gateway')->orWhere('payment_gateway', '');
                })
                ->orderBy('id', 'asc')
                ->first();

            if (! $existing) {
                $message = $isListener
                    ? 'No pending deposit found for amount '.$amount
                    : (string) $config['not_found_message'];

                return response()->json(['status' => 'error', 'message' => $message], 200);
            }

            if ((float) $existing->amount != (float) $amount) {
                return response()->json([
                    'status' => 'error',
                    'message' => $this->mismatchMessage($config, $amount, $existing),
                ], 200);
            }

            $rawCallback = json_encode($all);

            $completed = $this->completion()->completePendingByAmount(
                $amount,
                $rawCallback === false ? null : $rawCallback
            );

            if (! $completed) {
                return response()->json([
                    'status' => 'error',
                    'message' => $this->mismatchMessage($config, $amount, $existing),
                ], 200);
            }

            if ($isListener) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Deposit Rp'.$amount.' success via '.$pkg,
                ], 200);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Deposit with amount RP. '.$this->formatAmount((float) $completed->amount).' is successful',
            ], 200);
        } catch (Throwable $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 200);
        }
    }

    /**
     * Parse nominal mengikuti quirks CI per method:
     *  - space_1_dot:    potongan setelah "rp", segmen spasi ke-1, hapus "."
     *  - space_0_dot:    potongan setelah "rp", segmen spasi ke-0, hapus "."
     *  - percent20_0_dot: potongan setelah "rp", segmen "%20" ke-0, hapus "."
     *  - comma_intval:   potongan setelah "rp", hapus "," lalu intval
     *  - listener:       potongan setelah "rp", segmen spasi ke-0, digit saja
     */
    private function parseAmount(string $source, string $mode): ?int
    {
        $lower = strtolower($source);
        $afterRp = explode('rp', $lower)[1] ?? null;

        if ($afterRp === null) {
            return null;
        }

        if ($mode === 'comma_intval') {
            $value = intval(implode('', explode(',', $afterRp)));

            return $value !== 0 ? $value : null;
        }

        if ($mode === 'space_1_dot') {
            $segment = explode(' ', $afterRp)[1] ?? null;
        } elseif ($mode === 'percent20_0_dot') {
            $segment = explode('%20', $afterRp)[0] ?? null;
        } else {
            $segment = explode(' ', $afterRp)[0] ?? null;
        }

        if ($segment === null) {
            return null;
        }

        $digits = $mode === 'listener'
            ? (string) preg_replace('/[^0-9]/', '', $segment)
            : implode('', explode('.', $segment));

        if ($digits === '' || $digits === '0') {
            return null;
        }

        $value = (int) $digits;

        return $value !== 0 ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function mismatchMessage(array $config, int $filterAmount, Deposit $deposit): string
    {
        $value = (($config['mismatch_value'] ?? 'filter_amount') === 'deposit_amount')
            ? $this->formatAmount((float) $deposit->amount)
            : (string) $filterAmount;

        return 'Data Deposit found {'.$value.'} but amount mismatch';
    }

    /**
     * @param  array<string, mixed>  $all
     */
    private function scalarParam(array $all, string $key): string
    {
        $value = $all[$key] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }

    private function completion(): DepositCompletionService
    {
        if ($this->completionService === null) {
            $this->completionService = app(DepositCompletionService::class);
        }

        return $this->completionService;
    }

    /**
     * website_config via DB dengan cache per instance controller.
     * Nilai null dikembalikan apa adanya (pemanggil memperlakukannya
     * sebagai kegagalan validasi, bukan exception).
     */
    private function websiteConfig(string $name): ?string
    {
        if (! array_key_exists($name, $this->websiteConfigCache)) {
            $value = DB::table('website_config')->where('name', $name)->value('value');
            $this->websiteConfigCache[$name] = $value === null ? null : (string) $value;
        }

        return $this->websiteConfigCache[$name];
    }

    /**
     * Format nominal ala cetakan CI untuk kolom double: 10000.0 -> "10000".
     */
    private function formatAmount(float $amount): string
    {
        $formatted = rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.');

        return $formatted === '' || $formatted === '-' ? '0' : $formatted;
    }
}
