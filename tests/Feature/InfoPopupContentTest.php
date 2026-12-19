<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Uji shared prop `info_popup`: konten legacy yang tersimpan sebagai
 * mojibake di tabel info dipulihkan saat dibaca (read-time) lewat
 * LegacyText::repairMojibake, tanpa mengubah baris mentah di database.
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev — test menyisipkan
 * satu baris info disposable dan selalu menghapusnya di blok finally.
 */
class InfoPopupContentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Info popup content tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');
    }

    public function test_info_popup_content_is_repaired_at_read_time_without_touching_database(): void
    {
        $user = User::query()->orderBy('id')->first();

        if (! $user) {
            $this->markTestSkipped('Tidak ada baris user di database untuk actingAs.');
        }

        $marker = 'ZZ Info Popup '.Str::random(8);

        // Mojibake UTF-8 yang terbaca sebagai cp1252/latin-1, dibentuk
        // dengan escape eksplisit agar karakter kontrol tidak hilang.
        $recycleMojibake = "\u{00E2}\u{2122}\u{00BB}\u{00EF}\u{00B8}\u{008F}";
        $rocketMojibake = "\u{00F0}\u{0178}\u{0161}\u{20AC}";

        // Kolom info.category bertipe ENUM('info','service','maintenance','update')
        // sehingga hanya nilai enum valid yang bisa disisipkan; mojibake ada di content.
        $originalCategory = 'update';
        $originalContent = '<p>'.$marker.'<br />30 Days '.$recycleMojibake.' | Day 100K '.$rocketMojibake.'</p>';

        $now = now()->format('Y-m-d H:i:s');
        $infoId = null;

        try {
            $infoId = DB::table('info')->insertGetId([
                'category' => $originalCategory,
                'content' => $originalContent,
                'created_at' => $now,
                'updated_at' => $now,
                'is_popup' => 1,
            ]);

            $this->actingAs($user, 'web');

            $this->get('/dashboard')
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('user/dashboard')
                    ->whereType('info_popup', 'array')
                    ->where('info_popup', function ($infoPopup) use ($infoId, $marker, $originalCategory, $recycleMojibake, $rocketMojibake): bool {
                        $matched = null;
                        foreach ($infoPopup as $row) {
                            if ((int) ($row['id'] ?? 0) === (int) $infoId) {
                                $matched = $row;
                                break;
                            }
                        }

                        $this->assertNotNull($matched, 'Baris info popup disposable harus ada di shared props info_popup.');
                        $this->assertArrayHasKey('category', $matched);
                        $this->assertArrayHasKey('content', $matched);
                        $this->assertArrayHasKey('created_at', $matched);

                        $this->assertSame($originalCategory, $matched['category']);
                        $this->assertStringContainsString($marker, $matched['content']);
                        $this->assertStringContainsString('♻️', $matched['content']);
                        $this->assertStringContainsString('🚀', $matched['content']);
                        $this->assertStringNotContainsString($recycleMojibake, $matched['content']);
                        $this->assertStringNotContainsString($rocketMojibake, $matched['content']);
                        $this->assertStringStartsWith('<p>', $matched['content']);
                        $this->assertStringEndsWith('</p>', $matched['content']);

                        return true;
                    })
                    ->etc());

            // Bukti read-time repair: baris mentah di DB tidak berubah.
            $raw = DB::table('info')->where('id', $infoId)->first();
            $this->assertNotNull($raw);
            $this->assertSame($originalCategory, $raw->category);
            $this->assertSame($originalContent, $raw->content);
        } finally {
            try {
                if ($infoId !== null) {
                    DB::table('info')->where('id', $infoId)->delete();
                }

                DB::table('info')->where('content', 'like', '%'.$marker.'%')->delete();
            } catch (\Throwable) {
                // Cleanup best-effort: jangan tutupi hasil test bila DB bermasalah.
            }
        }
    }
}
