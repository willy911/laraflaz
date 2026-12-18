<?php

namespace Tests\Unit;

use App\Support\UsernameMask;
use PHPUnit\Framework\TestCase;

class UsernameMaskTest extends TestCase
{
    public function test_long_usernames_keep_three_prefix_and_two_suffix_characters(): void
    {
        $this->assertSame('jud***re', UsernameMask::mask('judaslnhere'));
        $this->assertSame('zz_***st', UsernameMask::mask('zz_dash_test'));
        $this->assertSame('abc***gh', UsernameMask::mask('abcdefgh'));
    }

    public function test_short_usernames_follow_length_rules(): void
    {
        $this->assertSame('***', UsernameMask::mask('abc'));
        $this->assertSame('a***d', UsernameMask::mask('abcd'));
        $this->assertSame('a***e', UsernameMask::mask('abcde'));
        $this->assertSame('ab***ef', UsernameMask::mask('abcdef'));
    }

    public function test_empty_or_null_username_returns_empty_string(): void
    {
        $this->assertSame('', UsernameMask::mask(''));
        $this->assertSame('', UsernameMask::mask(null));
        $this->assertSame('', UsernameMask::mask('   '));
    }

    public function test_input_is_trimmed_before_masking(): void
    {
        $this->assertSame('jud***re', UsernameMask::mask('  judaslnhere  '));
        $this->assertSame('a***d', UsernameMask::mask(" \tabcd\n"));
    }

    public function test_multibyte_utf8_characters_are_counted_as_single_characters(): void
    {
        $this->assertSame('ñ***ú', UsernameMask::mask('ñandú'));
    }
}
