<?php

namespace Tests\Feature;

use App\Support\LegacyCrypto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LegacyApiReadTest extends TestCase
{
    private object $legacyUser;

    private string $secretKey;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test') {
            $this->markTestSkipped('Legacy API tests require DB_DATABASE=fp_test.');
        }

        if (! Schema::hasTable('user')) {
            $this->markTestSkipped('Legacy API tests require the fp_test user table.');
        }

        $user = DB::table('user')
            ->where('status', 1)
            ->whereNotNull('api_key')
            ->where('api_key', '<>', '')
            ->first();

        if (! $user) {
            $this->markTestSkipped('Legacy API tests require an active user with an api_key.');
        }

        $this->legacyUser = $user;
        $this->secretKey = LegacyCrypto::encrypt((string) $user->id);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'secret_key' => $this->secretKey,
            'api_key' => (string) $this->legacyUser->api_key,
        ], $overrides);
    }

    public function test_profile_returns_user_data_with_valid_credentials(): void
    {
        $response = $this->postJson('/api/profile', $this->payload());

        $response->assertStatus(200)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.username', $this->legacyUser->username);
    }

    public function test_profile_rejects_wrong_api_key(): void
    {
        $response = $this->postJson('/api/profile', $this->payload([
            'api_key' => 'invalid-api-key-for-test',
        ]));

        $response->assertStatus(200)
            ->assertJsonPath('status', false)
            ->assertJsonPath('data', 'Secret key atau API key salah');
    }

    public function test_services_returns_service_list(): void
    {
        $response = $this->postJson('/api/services', $this->payload());

        $response->assertStatus(200)
            ->assertJsonPath('status', true);

        $data = $response->json('data');
        $this->assertIsArray($data);

        if ($data !== []) {
            $this->assertArrayHasKey('category', $data[0]);
        }
    }

    public function test_status_returns_order_status_or_not_found(): void
    {
        $order = DB::table('order_list')
            ->where('user_id', $this->legacyUser->id)
            ->first();

        if ($order) {
            $response = $this->postJson('/api/status', $this->payload([
                'id' => $order->id,
            ]));

            $response->assertStatus(200)
                ->assertJsonPath('status', true)
                ->assertJsonPath('data.status', (string) $order->status);
        }

        $missingId = ((int) DB::table('order_list')->max('id')) + 1;

        $response = $this->postJson('/api/status', $this->payload([
            'id' => $missingId,
        ]));

        $response->assertStatus(200)
            ->assertJsonPath('status', false)
            ->assertJsonPath('data', 'Pesanan tidak ditemukan');
    }
}
