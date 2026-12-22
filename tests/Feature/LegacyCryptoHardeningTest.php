<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\LegacyApiController;
use App\Support\LegacyCrypto;
use Illuminate\Http\Request;
use RuntimeException;
use Tests\TestCase;

/**
 * Uji hardening LegacyCrypto (T14): config-based secret, fail-closed,
 * format v2 terautentikasi (random IV + HMAC), dan pesan auth seragam.
 * Tidak membutuhkan database.
 */
class LegacyCryptoHardeningTest extends TestCase
{
    private const VALID_KEY = 'test-legacy-secret-key-0123456789abcdef';

    private const VALID_IV = 'test-legacy-secret-iv-0123456789abcdef!';

    private const EXPECTED_AUTH_ERROR = 'Secret key atau API key salah';

    /** @var array<string, mixed> */
    private array $originalEnv = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['FLAZ_LEGACY_SECRET_KEY', 'FLAZ_LEGACY_SECRET_IV'] as $name) {
            $this->originalEnv[$name] = [
                'env' => $_ENV[$name] ?? null,
                'server' => $_SERVER[$name] ?? null,
                'getenv' => getenv($name),
            ];
        }

        config([
            'flazpedia.legacy_secret_key' => self::VALID_KEY,
            'flazpedia.legacy_secret_iv' => self::VALID_IV,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnv as $name => $values) {
            if ($values['env'] === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $values['env'];
            }

            if ($values['server'] === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $values['server'];
            }

            if ($values['getenv'] === false) {
                putenv($name);
            } else {
                putenv($name.'='.$values['getenv']);
            }
        }

        parent::tearDown();
    }

    public function test_roundtrip_uses_v2_authenticated_format(): void
    {
        $cipher = LegacyCrypto::encrypt('12345');

        $this->assertStringStartsWith('v2:', $cipher);
        $this->assertSame('12345', LegacyCrypto::decrypt($cipher));
        $this->assertSame('', LegacyCrypto::decrypt(LegacyCrypto::encrypt('')));
    }

    public function test_encrypt_is_not_deterministic(): void
    {
        $first = LegacyCrypto::encrypt('same-plaintext');
        $second = LegacyCrypto::encrypt('same-plaintext');

        $this->assertNotSame($first, $second);
        $this->assertSame('same-plaintext', LegacyCrypto::decrypt($first));
        $this->assertSame('same-plaintext', LegacyCrypto::decrypt($second));
    }

    public function test_tampered_ciphertext_iv_or_mac_returns_null(): void
    {
        $cipher = LegacyCrypto::encrypt('12345');
        $raw = base64_decode(substr($cipher, 3), true);
        $this->assertIsString($raw);

        $iv = substr($raw, 0, 16);
        $ciphertext = substr($raw, 16, -32);
        $mac = substr($raw, -32);

        $tamperedCiphertext = 'v2:'.base64_encode($iv.$this->flipByte($ciphertext).$mac);
        $tamperedIv = 'v2:'.base64_encode($this->flipByte($iv).$ciphertext.$mac);
        $tamperedMac = 'v2:'.base64_encode($iv.$ciphertext.$this->flipByte($mac));

        $this->assertNull(LegacyCrypto::decrypt($tamperedCiphertext));
        $this->assertNull(LegacyCrypto::decrypt($tamperedIv));
        $this->assertNull(LegacyCrypto::decrypt($tamperedMac));
    }

    public function test_malformed_or_legacy_format_returns_null(): void
    {
        $this->assertNull(LegacyCrypto::decrypt('not-a-cipher'));
        $this->assertNull(LegacyCrypto::decrypt('v2:'));
        $this->assertNull(LegacyCrypto::decrypt('v2:!!!not-base64!!!'));
        $this->assertNull(LegacyCrypto::decrypt('v2:'.base64_encode('short')));
        $this->assertNull(LegacyCrypto::decrypt('v1:'.base64_encode(str_repeat('a', 64))));
        $this->assertNull(LegacyCrypto::decrypt(base64_encode('legacy-deterministic-ciphertext')));
    }

    public function test_fail_closed_when_config_missing_or_too_short(): void
    {
        $invalidConfigs = [
            [null, null],
            ['', ''],
            [str_repeat('k', 31), self::VALID_IV],
            [self::VALID_KEY, str_repeat('i', 31)],
            [str_repeat('k', 32), 'short'],
            [str_repeat('k', 31), str_repeat('i', 31)],
            [12345, 67890],
            [self::VALID_KEY, null],
            [null, self::VALID_IV],
        ];

        foreach ($invalidConfigs as [$key, $iv]) {
            config([
                'flazpedia.legacy_secret_key' => $key,
                'flazpedia.legacy_secret_iv' => $iv,
            ]);

            $encryptThrew = false;
            try {
                LegacyCrypto::encrypt('12345');
            } catch (RuntimeException) {
                $encryptThrew = true;
            }

            $this->assertTrue($encryptThrew, 'encrypt() harus fail-closed untuk config tidak valid.');
            $this->assertNull(LegacyCrypto::decrypt('v2:'.base64_encode(str_repeat('x', 64))));
            $this->assertNull(LegacyCrypto::decrypt(''));
        }
    }

    public function test_uses_config_not_env(): void
    {
        $fakeEnv = str_repeat('e', 64);
        $this->setEnv('FLAZ_LEGACY_SECRET_KEY', $fakeEnv);
        $this->setEnv('FLAZ_LEGACY_SECRET_IV', $fakeEnv);

        // Config valid tetap dipakai walau env berisi nilai lain.
        $cipher = LegacyCrypto::encrypt('777');
        $this->assertSame('777', LegacyCrypto::decrypt($cipher));

        // Config lemah harus fail-closed walau env berisi nilai panjang valid.
        config([
            'flazpedia.legacy_secret_key' => '',
            'flazpedia.legacy_secret_iv' => '',
        ]);

        $this->expectException(RuntimeException::class);
        LegacyCrypto::encrypt('777');
    }

    public function test_controller_returns_uniform_auth_error_without_db(): void
    {
        // Secret bukan format v2 yang valid -> gagal sebelum query user (tanpa DB).
        $response = app(LegacyApiController::class)->profile(
            Request::create('/api/profile', 'POST', [
                'secret_key' => 'invalid-secret',
                'api_key' => 'any-api-key',
            ])
        );

        $this->assertSame(
            ['status' => false, 'data' => self::EXPECTED_AUTH_ERROR],
            $response->getData(true)
        );

        // Secret valid tapi bukan id numerik -> pesan sama.
        $response = app(LegacyApiController::class)->profile(
            Request::create('/api/profile', 'POST', [
                'secret_key' => LegacyCrypto::encrypt('not-a-user-id'),
                'api_key' => 'any-api-key',
            ])
        );

        $this->assertSame(
            ['status' => false, 'data' => self::EXPECTED_AUTH_ERROR],
            $response->getData(true)
        );

        // Config tidak valid -> decrypt fail-closed, pesan sama.
        $validCipher = LegacyCrypto::encrypt('12345');
        config([
            'flazpedia.legacy_secret_key' => 'short',
            'flazpedia.legacy_secret_iv' => 'short',
        ]);

        $response = app(LegacyApiController::class)->services(
            Request::create('/api/services', 'POST', [
                'secret_key' => $validCipher,
                'api_key' => 'any-api-key',
            ])
        );

        $this->assertSame(
            ['status' => false, 'data' => self::EXPECTED_AUTH_ERROR],
            $response->getData(true)
        );
    }

    private function flipByte(string $bytes): string
    {
        $this->assertNotSame('', $bytes);
        $bytes[0] = chr(ord($bytes[0]) ^ 0xFF);

        return $bytes;
    }

    private function setEnv(string $name, string $value): void
    {
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
        putenv($name.'='.$value);
    }
}
