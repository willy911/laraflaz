<?php

namespace App\Http\Controllers\Ajax;

use App\Http\Controllers\Controller;
use App\Models\DepositMethod;
use App\Models\DepositMethodeParam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Porting endpoint AJAX baca CI `application/controllers/request/
 * Methode_deposit.php`:
 *  - list($type, $category) -> list()
 *  - detail()               -> detail()
 *  - get_balance()          -> getBalance()
 *
 * Auth mengikuti CI: konstruktor CI menolak request non-AJAX lalu
 * `if (user() == false) exit('No direct script access allowed')` sehingga
 * SEMUA method wajib login. Di sini guest dibalas JsonResponse 401 dengan
 * pesan teks CI yang sama ('No direct script access allowed'); wiring route
 * tetap perlu menaruh endpoint ini di grup auth. Catatan deviasi: helper CI
 * user() juga mensyaratkan status=1 & is_verif=1 — syarat verifikasi itu
 * TIDAK direplikasi di controller agar konsisten dengan controller user
 * lain di porting ini (mis. User\DepositController) dan tidak memutus akun
 * yang lolos middleware sesi; cukup autentikasi sesi.
 *
 * Keamanan: respons hanya memuat field yang CI kirim ke browser. Kolom
 * deposit_method yang tidak dipakai CI (payment_gateway,
 * payment_gateway_code) tidak pernah dipilih/dikirim. Semua tetap lokal DB,
 * tanpa HTTP eksternal.
 *
 * Deviasi kecil (bentuk, bukan data):
 *  - CI get_balance() menutup dengan exit(json_encode(..., JSON_PRETTY_PRINT))
 *    dan get_balance()/list()/detail() meng-exit teks polos untuk input
 *    tidak valid; di sini semuanya JsonResponse (kontrak method unit ini),
 *    dengan pesan/nilai yang sama.
 *  - Nama/deskripsi metode di-escape htmlspecialchars saat dirangkai ke
 *    HTML (CI tidak meng-escape); untuk data normal output identik.
 */
class LegacyDepositMethodAjaxController extends Controller
{
    private const LOGIN_REQUIRED = 'No direct script access allowed';

    private const TYPES = ['auto', 'manual'];

    private const CATEGORIES = ['bank', 'emoney', 'pulsa', 'va', 'qris', 'mart', 'usd'];

    /**
     * CI Methode_deposit::list (POST type, POST category) — kartu pilihan
     * metode deposit aktif. Wajib login.
     */
    public function list(Request $request): JsonResponse
    {
        if (! $this->user($request)) {
            return $this->loginRequired();
        }

        $type = (string) $request->input('type', '');
        $category = (string) $request->input('category', '');

        if (! in_array($type, self::TYPES, true)) {
            return response()->json(['msg' => self::LOGIN_REQUIRED]);
        }

        if (! in_array($category, self::CATEGORIES, true)) {
            return response()->json(['msg' => self::LOGIN_REQUIRED]);
        }

        $methods = DepositMethod::query()
            ->select(['id', 'image', 'name', 'description'])
            ->where('type', $type)
            ->where('category', $category)
            ->where('status', 1)
            ->get();

        if ($methods->isEmpty()) {
            return response()->json([
                'msg' => '<div class="col-12"><p>Metode pembayaran tidak tersedia.</p></div>',
            ]);
        }

        $list = '';
        foreach ($methods as $method) {
            $image = '';
            if (! empty($method->image)) {
                $image = '<img src="'.e(url($method->image)).'" width="80px" alt="'.e($method->name).'" class="mb-2">';
            }
            $list .= '<div class="col-md-6 mb-3"> <!-- Membagi menjadi 2 kolom -->
                <div class="card shadow-sm rounded border border-primary method-card" style="cursor: pointer;">
                    <div class="card-body d-flex align-items-center justify-content-center p-3 text-center">
                        <input id="method-'.$method->id.'" name="method" value="'.$method->id.'" type="radio" class="d-none">
                        <label class="d-flex align-items-center" for="method-'.$method->id.'" style="cursor: pointer;">
                            <div class="mb-2">
                                '.$image.'
                                <div class="text-center">
                                    <h6 class="mb-1">'.e($method->name).'</h6>
                                    <p class="m-0 small lh-sm">'.e($method->description).'</p>
                                </div>
                            </div>
                        </label>
                    </div>
                </div>
            </div>';
        }

        return response()->json(['msg' => $list]);
    }

    /**
     * CI Methode_deposit::detail (POST method) — minimal deposit + tabel
     * bonus bertingkat (deposit_methode_param type='custom'). Wajib login.
     */
    public function detail(Request $request): JsonResponse
    {
        if (! $this->user($request)) {
            return $this->loginRequired();
        }

        $methodId = (string) $request->input('method', '');

        $method = ($methodId === '')
            ? null
            : DepositMethod::query()
                ->select(['id', 'min_deposit'])
                ->where('id', $methodId)
                ->where('status', 1)
                ->first();

        $bonus = ($methodId === '')
            ? collect()
            : DepositMethodeParam::query()
                ->select(['id', 'methode_id', 'type', 'pertama', 'kedua', 'rate_key'])
                ->where('methode_id', $methodId)
                ->where('type', 'custom')
                ->get();

        if ($bonus->isNotEmpty()) {
            $detail = '';
            $detail .= '<table class="table table-sm table-bordered">';
            $detail .= '<tbody>';
            $detail .= '<tr>';
            $detail .= '<th colspan="2" class="text-center">Bonus Deposit</th>';
            $detail .= '</tr>';
            $detail .= '<tr>';
            $detail .= '<th>Jumlah Deposit (Minimal)</th>';
            $detail .= '<th>Bonus</th>';
            $detail .= '</tr>';

            foreach ($bonus as $row) {
                $rate_percent = number_format(((float) $row->rate_key - 1) * 100).'%';
                $detail .= '<tr>';
                $detail .= '<td class="align-middle">Rp '.$this->currency($row->pertama).' >=</td>';
                $detail .= '<td class="align-middle">'.htmlspecialchars($rate_percent).'</td>';
                $detail .= '</tr>';
            }

            $detail .= '</tbody>';
            $detail .= '</table>';
        } else {
            $detail = '';
        }

        if (! $method) {
            return response()->json(['msg' => ['min_deposit' => '0']]);
        }

        return response()->json(['msg' => [
            'min_deposit' => 'Rp '.$this->currency($method->min_deposit),
            'detail' => $detail,
        ]]);
    }

    /**
     * CI Methode_deposit::get_balance (POST method, POST amount) — saldo
     * yang diterima: rate bertingkat deposit_methode_param (semua type,
     * urutan baris apa adanya) yang memenuhi pertama <= amount <= kedua,
     * fallback deposit_method.rate; hasil round(rate * amount). Wajib login.
     */
    public function getBalance(Request $request): JsonResponse
    {
        if (! $this->user($request)) {
            return $this->loginRequired();
        }

        $methodId = (string) $request->input('method', '');
        $amount = $request->input('amount');

        if (! is_numeric($amount)) {
            return response()->json(['msg' => self::LOGIN_REQUIRED]);
        }

        $method = ($methodId === '')
            ? null
            : DepositMethod::query()->select(['id', 'rate'])->find($methodId);

        if (! $method) {
            return response()->json(['msg' => 0]);
        }

        $rate = (float) $method->rate;

        $params = DepositMethodeParam::query()
            ->select(['id', 'methode_id', 'pertama', 'kedua', 'rate_key', 'type'])
            ->where('methode_id', $methodId)
            ->get();

        foreach ($params as $param) {
            if ($amount >= $param->pertama && $amount <= $param->kedua) {
                $rate = (float) $param->rate_key;
                break;
            }
        }

        return response()->json(['msg' => round($rate * (float) $amount)]);
    }

    private function user(Request $request)
    {
        return $request->user();
    }

    private function loginRequired(): JsonResponse
    {
        return response()->json(['msg' => self::LOGIN_REQUIRED], 401);
    }

    /**
     * Helper CI currency(): number_format($value, 0, ".", ".").
     */
    private function currency(mixed $value): string
    {
        return number_format((float) $value, 0, '.', '.');
    }
}
