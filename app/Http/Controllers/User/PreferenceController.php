<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Preferensi tampilan user — port CI User::mode(), User::layout(),
 * dan User::read_popup().
 *
 * CI menyimpan ketiganya di kolom tabel `user` (bukan session/cookie):
 *   mode($mode)          -> user.mode = $mode          ('true'/'false')
 *   layout($layout)      -> user.layout = $layout      ('preset-1'..'preset-10')
 *   read_popup()         -> user.is_read_popup = '1'
 * Nilai mode/layout dibaca dari parameter route bila ada ({mode}/
 * {layout}), selain itu dari body/query (`mode`/`layout`) — kontrak
 * wiring route-map.md memakai PUT /user/preferences/mode dan
 * PUT /user/preferences/layout tanpa parameter route.
 *
 * CI tidak memvalidasi nilai (langsung update kolom enum); di sini
 * divalidasi terhadap nilai enum kolom agar nilai liar tidak menabrak
 * enum MySQL. Respons berupa redirect back (flash untuk mode/layout,
 * tanpa flash untuk read_popup seperti CI yang tidak mengembalikan apa-apa).
 */
class PreferenceController extends Controller
{
    /** @var list<string> Nilai enum kolom user.mode. */
    public const MODES = ['false', 'true'];

    /** @var list<string> Nilai enum kolom user.layout. */
    public const LAYOUTS = [
        'preset-1',
        'preset-2',
        'preset-3',
        'preset-4',
        'preset-5',
        'preset-6',
        'preset-7',
        'preset-8',
        'preset-9',
        'preset-10',
    ];

    public function mode(Request $request): RedirectResponse
    {
        $user = $this->authenticatedUser($request);

        $value = $request->route('mode') ?? $request->input('mode');

        if (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        }

        $value = is_string($value) ? trim($value) : null;

        if (! in_array($value, self::MODES, true)) {
            return back()
                ->withErrors(['mode' => 'Mode tidak valid.'])
                ->with('responseError', 'Mode tidak valid.');
        }

        $user->forceFill(['mode' => $value])->save();

        return back()->with('responseSuccess', 'Mode tampilan berhasil diubah.');
    }

    public function layout(Request $request): RedirectResponse
    {
        $user = $this->authenticatedUser($request);

        $value = $request->route('layout') ?? $request->input('layout');
        $value = is_string($value) ? trim($value) : null;

        if (! in_array($value, self::LAYOUTS, true)) {
            return back()
                ->withErrors(['layout' => 'Layout tidak valid.'])
                ->with('responseError', 'Layout tidak valid.');
        }

        $user->forceFill(['layout' => $value])->save();

        return back()->with('responseSuccess', 'Layout berhasil diubah.');
    }

    public function readPopup(Request $request): RedirectResponse
    {
        $user = $this->authenticatedUser($request);

        $user->forceFill(['is_read_popup' => 1])->save();

        return back();
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();

        if (! $user) {
            abort(401);
        }

        return User::query()->findOrFail($user->getKey());
    }
}
