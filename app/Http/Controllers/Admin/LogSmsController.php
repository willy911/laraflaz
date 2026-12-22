<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\LogSms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin log SMS — port CI admin/Log_sms@index (read-only).
 *
 * Skema nyata log_sms: id, code, operator, phone_number, msg, sms_id,
 * status (tanpa kolom tanggal, jadi tidak ada filter tanggal). Tidak ada
 * kode yang menulis tabel ini di CI maupun Laravel saat ini.
 *
 * Kebijakan masking (server-side, nilai mentah TIDAK PERNAH dikirim ke
 * browser):
 *  - phone_number: hanya 4 digit pertama + 2 digit terakhir yang tampil,
 *    tengahnya '••••'. Kolom props bernama phone_number_masked.
 *  - code: bila berisi rangkaian digit >= 3 (potensi kode OTP/PIN) atau
 *    rangkaian digit >= 4 di dalamnya, digitnya diganti '••••••'.
 *  - msg: rangkaian digit panjang ala nomor telepon (>= 9 digit) dan
 *    rangkaian 4-8 digit yang berdiri sendiri (potensi OTP/PIN) diganti
 *    '••••••'. Ini konservatif: angka lain (mis. nominal) yang berdiri
 *    sendiri ikut tersamar, demi memastikan OTP tidak bocor.
 *  - sms_id (id pesan gateway): tidak dikirim sama sekali (tidak tampil
 *    di view CI dan tidak diperlukan admin dari daftar log ini).
 *
 * Filter sederhana: search (operator/nomor/pesan server-side), operator,
 * status. Pencarian tetap server-side atas nilai mentah; yang dikirim ke
 * browser selalu versi tersamar.
 *
 * Otorisasi route (auth:admin + level owner, seperti CI) diwiring mandor.
 */
class LogSmsController extends Controller
{
    use AuthorizesAdminOwner;

    private const MASK = '••••••';

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $search = trim((string) $request->query('search', ''));
        $operator = trim((string) $request->query('operator', ''));
        $status = (string) $request->query('status', '');

        $logsQuery = LogSms::query()
            ->when(in_array($status, ['0', '1'], true), fn ($query) => $query->where('status', (int) $status))
            ->when($operator !== '', fn ($query) => $query->where('operator', 'like', '%'.$operator.'%'))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('operator', 'like', '%'.$search.'%')
                        ->orWhere('phone_number', 'like', '%'.$search.'%')
                        ->orWhere('msg', 'like', '%'.$search.'%');
                });
            });

        $logs = $this->applyTableSort($logsQuery, $request, 'id', 'desc', 'log_sms', [
            'phone_number_masked' => 'phone_number',
        ])
            ->select(['id', 'code', 'operator', 'phone_number', 'msg', 'status'])
            ->paginate(15)
            ->withQueryString()
            ->through(fn (LogSms $log): array => [
                'id' => (int) $log->id,
                'code' => $this->maskCode($log->code),
                'operator' => $log->operator,
                'phone_number_masked' => $this->maskPhone($log->phone_number),
                'msg' => $this->maskMessage($log->msg),
                'status' => (int) $log->status,
            ]);

        return Inertia::render('admin/sms-logs/Index', [
            'logs' => $logs,
            'filters' => [
                'search' => $search,
                'operator' => $operator,
                'status' => $status,
            ],
            'statuses' => [0, 1],
        ]);
    }

    private function maskPhone(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $phone = trim($phone);

        if ($phone === '') {
            return $phone;
        }

        if (mb_strlen($phone) <= 6) {
            return str_repeat('•', mb_strlen($phone));
        }

        return mb_substr($phone, 0, 4).'••••'.mb_substr($phone, -2);
    }

    private function maskCode(?string $code): ?string
    {
        if ($code === null) {
            return null;
        }

        $code = trim($code);

        if ($code === '') {
            return $code;
        }

        if (preg_match('/^\d{3,}$/', $code) === 1) {
            return self::MASK;
        }

        return (string) preg_replace('/\d{4,}/', self::MASK, $code);
    }

    private function maskMessage(?string $msg): ?string
    {
        if ($msg === null) {
            return null;
        }

        // Nomor telepon ala digit panjang (termasuk berawalan +) lebih dulu,
        // baru rangkaian 4-8 digit berdiri sendiri (potensi OTP/PIN).
        $masked = preg_replace('/\+?\d{9,}/', self::MASK, $msg);
        $masked = preg_replace('/(?<![\d+])\d{4,8}(?!\d)/', self::MASK, (string) $masked);

        return (string) $masked;
    }
}
