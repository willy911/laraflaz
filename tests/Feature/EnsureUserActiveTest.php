<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\UserController;
use App\Http\Middleware\EnsureUserActive;
use App\Models\Admin;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Uji T15: user nonaktif (status !== 1) harus kehilangan sesi dan ditolak,
 * serta admin yang menonaktifkan user mencabut sesi + merotasi remember_token.
 *
 * Test middleware tidak membutuhkan database. Test admin berjalan di
 * fp_test_dev dan seluruh tulisannya dibungkus transaksi yang di-rollback.
 */
class EnsureUserActiveTest extends TestCase
{
    private const DENIED_MESSAGE = 'Akun Anda telah dinonaktifkan. Silakan hubungi admin.';

    public function test_guest_passes_through_middleware(): void
    {
        $this->app['auth']->forgetGuards();

        $request = $this->makeRequest('/dashboard');
        $response = (new EnsureUserActive())->handle($request, fn () => response('OK'));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame('OK', $response->getContent());
    }

    public function test_active_user_passes_through_middleware(): void
    {
        $user = new User(['id' => 999001, 'status' => 1, 'remember_token' => null]);
        $this->actingAs($user, 'web');

        $request = $this->makeRequest('/dashboard');
        $response = (new EnsureUserActive())->handle($request, fn () => response('OK'));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame('OK', $response->getContent());
        $this->assertTrue(auth('web')->check(), 'User aktif harus tetap login.');
    }

    public function test_inactive_user_web_request_is_logged_out_and_redirected_to_login(): void
    {
        $user = new User(['id' => 999002, 'status' => 0, 'remember_token' => null]);
        $this->actingAs($user, 'web');

        $request = $this->makeRequest('/dashboard');
        $session = $request->session();
        $oldToken = $session->token();
        $session->put('zz_probe', 'must-be-cleared');

        $response = (new EnsureUserActive())->handle($request, fn () => response('OK'));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(route('login'), $response->getTargetUrl());
        $this->assertSame(self::DENIED_MESSAGE, $response->getSession()->get('responseError'));

        $this->assertFalse(auth('web')->check(), 'Guard web harus logout untuk user nonaktif.');
        $this->assertNull($session->get('zz_probe'), 'Session harus di-invalidate.');
        $this->assertNotSame($oldToken, $session->token(), 'CSRF token harus diregenerasi.');
        $this->assertNull($session->get(auth('web')->getName()), 'Kunci login guard web harus dihapus.');
    }

    public function test_inactive_user_request_ajax_endpoint_gets_401_json(): void
    {
        $user = new User(['id' => 999003, 'status' => 0, 'remember_token' => null]);

        $this->actingAs($user, 'web');
        $request = $this->makeRequest('/request/order/single', 'POST');

        $response = (new EnsureUserActive())->handle($request, fn () => response('OK'));

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        $this->assertSame([
            'status' => false,
            'type' => 'alert',
            'msg' => self::DENIED_MESSAGE,
        ], $response->getData(true));
        $this->assertFalse(auth('web')->check());
    }

    public function test_inactive_user_json_request_gets_401_json(): void
    {
        $user = new User(['id' => 999004, 'status' => 0, 'remember_token' => null]);

        $this->actingAs($user, 'web');
        $request = $this->makeRequest('/dashboard', 'GET', ['HTTP_ACCEPT' => 'application/json']);

        $response = (new EnsureUserActive())->handle($request, fn () => response('OK'));

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        $this->assertSame([
            'status' => false,
            'type' => 'alert',
            'msg' => self::DENIED_MESSAGE,
        ], $response->getData(true));
        $this->assertFalse(auth('web')->check());
    }

    public function test_admin_toggle_status_deactivation_revokes_sessions_and_rotates_remember_token(): void
    {
        $this->requireDisposableDatabase();

        $this->withinTransaction(function (): void {
            $userId = $this->insertDisposableUser(1, 'old-toggle-token');
            $this->insertDisposableSession($userId);

            $otherUserId = $this->insertDisposableUser(1, 'other-token');
            $otherSessionId = $this->insertDisposableSession($otherUserId);

            $controller = app(UserController::class);
            $response = $controller->toggleStatus(
                $this->adminRequest('POST', "/admin/user/{$userId}/status", ['status' => 0]),
                $userId
            );

            $row = DB::table('user')->where('id', $userId)->first();
            $this->assertSame(0, (int) $row->status);
            $this->assertNotSame('old-toggle-token', (string) $row->remember_token);
            $this->assertSame(60, strlen((string) $row->remember_token));

            $this->assertSame(0, DB::table('sessions')->where('user_id', $userId)->count(), 'Sesi user nonaktif harus dihapus.');
            $this->assertSame(1, DB::table('sessions')->where('id', $otherSessionId)->count(), 'Sesi user lain tidak boleh ikut terhapus.');

            $this->assertExistingFlashMessage($response, 'Status berhasil diubah.');
        });
    }

    public function test_admin_update_deactivation_revokes_sessions_and_rotates_remember_token(): void
    {
        $this->requireDisposableDatabase();

        $this->withinTransaction(function (): void {
            $userId = $this->insertDisposableUser(1, 'old-update-token');
            $this->insertDisposableSession($userId);
            $before = DB::table('user')->where('id', $userId)->first();

            $controller = app(UserController::class);
            $response = $controller->update(
                $this->adminRequest('PUT', "/admin/user/{$userId}", [
                    'username' => $before->username,
                    'email' => $before->email,
                    'full_name' => $before->full_name,
                    'status' => 0,
                ]),
                $userId
            );

            $row = DB::table('user')->where('id', $userId)->first();
            $this->assertSame(0, (int) $row->status);
            $this->assertNotSame('old-update-token', (string) $row->remember_token);
            $this->assertSame(60, strlen((string) $row->remember_token));
            $this->assertSame(0, DB::table('sessions')->where('user_id', $userId)->count(), 'Sesi user nonaktif harus dihapus.');

            $this->assertExistingFlashMessage($response, "Data #{$userId} berhasil diperbarui.");
        });
    }

    public function test_admin_activating_user_does_not_revoke_sessions_or_rotate_remember_token(): void
    {
        $this->requireDisposableDatabase();

        $this->withinTransaction(function (): void {
            $userId = $this->insertDisposableUser(0, 'keep-active-token');
            $sessionId = $this->insertDisposableSession($userId);
            $before = DB::table('user')->where('id', $userId)->first();

            $controller = app(UserController::class);
            $controller->toggleStatus(
                $this->adminRequest('POST', "/admin/user/{$userId}/status", ['status' => 1]),
                $userId
            );

            $row = DB::table('user')->where('id', $userId)->first();
            $this->assertSame(1, (int) $row->status);
            $this->assertSame('keep-active-token', (string) $row->remember_token, 'Status aktif tidak boleh merotasi remember_token.');
            $this->assertSame(1, DB::table('sessions')->where('id', $sessionId)->count(), 'Status aktif tidak boleh menghapus sesi.');

            $controller->update(
                $this->adminRequest('PUT', "/admin/user/{$userId}", [
                    'username' => $before->username,
                    'email' => $before->email,
                    'full_name' => $before->full_name,
                    'status' => 1,
                ]),
                $userId
            );

            $row = DB::table('user')->where('id', $userId)->first();
            $this->assertSame(1, (int) $row->status);
            $this->assertSame('keep-active-token', (string) $row->remember_token, 'Update status aktif tidak boleh merotasi remember_token.');
            $this->assertSame(1, DB::table('sessions')->where('id', $sessionId)->count(), 'Update status aktif tidak boleh menghapus sesi.');
        });
    }

    private function makeRequest(string $uri, string $method = 'GET', array $server = []): Request
    {
        $request = Request::create($uri, $method, server: $server);
        $session = app('session.store');
        $session->start();
        $request->setLaravelSession($session);
        // Samakan dengan resolver yang dipasang AuthServiceProvider saat
        // request di-bind ke container pada HTTP kernel.
        $request->setUserResolver(static fn (?string $guard = null) => auth($guard ?: 'web')->user());

        return $request;
    }

    private function requireDisposableDatabase(): void
    {
        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin session revocation tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');
    }

    /**
     * @param  callable(): void  $callback
     */
    private function withinTransaction(callable $callback): void
    {
        DB::beginTransaction();

        try {
            $callback();
        } finally {
            DB::rollBack();
        }
    }

    private function insertDisposableUser(int $status, string $rememberToken): int
    {
        $suffix = Str::lower(Str::random(6));

        return DB::table('user')->insertGetId([
            'username' => 'zzua'.$suffix,
            'password' => Hash::make(Str::random(16)),
            'full_name' => 'ZZ Ensure User Active',
            'email' => 'zzua'.$suffix.'@example.test',
            'balance' => 0,
            'level' => 'Member',
            'status' => $status,
            'is_verif' => 0,
            'api_key' => Str::random(32),
            'pin' => 0,
            'verification_key' => Str::random(32),
            'log_token' => '',
            'token' => '',
            'whitelist_ip' => '',
            'whatsapp_number' => '081234567890',
            'is_read_popup' => 0,
            'remember_token' => $rememberToken,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertDisposableSession(int $userId): string
    {
        $id = 'zzua-session-'.Str::random(32);

        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $userId,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'ZZ Ensure User Active Test',
            'payload' => base64_encode(serialize([])),
            'last_activity' => time(),
        ]);

        return $id;
    }

    private function adminRequest(string $method, string $uri, array $parameters = []): Request
    {
        $request = Request::create($uri, $method, $parameters);
        $admin = new Admin(['username' => 'zzua_admin', 'level' => 'owner']);

        $request->setUserResolver(static fn (?string $guard = null): Admin => $admin);

        return $request;
    }

    private function assertExistingFlashMessage(mixed $response, string $expected): void
    {
        if (method_exists($response, 'getSession') && $response->getSession() !== null) {
            $this->assertSame($expected, (string) $response->getSession()->get('responseSuccess', ''));
        }
    }
}
