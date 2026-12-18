<?php

namespace Tests\Unit;

use App\Support\LegacyText;
use PHPUnit\Framework\TestCase;

class LegacyTextTest extends TestCase
{
    public function test_repairs_superscript_mojibake(): void
    {
        $this->assertSame(
            'Tiktok Followers [ Almost Non Drop ] ᴺᴱᵂ',
            LegacyText::repairMojibake('Tiktok Followers [ Almost Non Drop ] á´ºá´±áµ‚'),
        );
    }

    public function test_repairs_cp1252_emoji_mojibake(): void
    {
        $this->assertSame('emoji 🔥', LegacyText::repairMojibake('emoji ðŸ”¥'));
    }

    public function test_leaves_clean_text_unchanged(): void
    {
        $samples = [
            'café naïve',
            'TikTok Likes [ Recommended ⭐ ] ᴺᴱᵂ',
            'Layanan biasa tanpa aksen',
            'emoji asli 🔥 🚀',
        ];

        foreach ($samples as $sample) {
            $this->assertSame($sample, LegacyText::repairMojibake($sample));
        }
    }

    public function test_handles_null_and_empty_string(): void
    {
        $this->assertNull(LegacyText::repairMojibake(null));
        $this->assertNull(LegacyText::repairName(null));
        $this->assertSame('', LegacyText::repairMojibake(''));
        $this->assertSame('', LegacyText::repairName(''));
    }

    public function test_repair_name_decodes_html_entities_and_mojibake(): void
    {
        $this->assertSame(
            'TikTok Live Likes & PK [ Provider ] ᴺᴱᵂ',
            LegacyText::repairName('TikTok Live Likes &amp; PK [ Provider ] á´ºá´±áµ‚'),
        );
        $this->assertSame(
            'Tiktok Followers [ Almost Non Drop ] ᴺᴱᵂ',
            LegacyText::repairName('Tiktok Followers [ Almost Non Drop ] á´ºá´±áµ‚'),
        );
    }

    public function test_repair_name_normalizes_turkish_i_artifacts_from_mojibake(): void
    {
        $this->assertSame(
            'TikTok PK BATTLE POINTS',
            LegacyText::repairName('TikTok PK BATTLE POÄ°NTS'),
        );
        $this->assertSame(
            'Threads Services [ MAIN PROVIDER ]',
            LegacyText::repairName('Threads Services [ MAÄ°N PROVÄ°DER ]'),
        );
        $this->assertSame('I', LegacyText::repairName("\u{0130}"));
        $this->assertSame('i', LegacyText::repairName("\u{0131}"));

        // repairMojibake tetap mempertahankan perilaku aslinya (tanpa normalisasi).
        $this->assertSame(
            "TikTok PK BATTLE PO\u{0130}NTS",
            LegacyText::repairMojibake('TikTok PK BATTLE POÄ°NTS'),
        );
    }

    public function test_repair_name_keeps_entities_and_superscript_mojibake_working(): void
    {
        $this->assertSame(
            'TikTok Live Likes & PK [ Provider ] ᴺᴱᵂ',
            LegacyText::repairName('TikTok Live Likes &amp; PK [ Provider ] á´ºá´±áµ‚'),
        );
        $this->assertSame(
            'Tiktok Followers [ Almost Non Drop ] ᴺᴱᵂ',
            LegacyText::repairName('Tiktok Followers [ Almost Non Drop ] á´ºá´±áµ‚'),
        );
    }
}
