<?php

namespace Tests\Unit;

use App\Services\Fetch\ProviderDescriptionScraper;
use PHPUnit\Framework\TestCase;

/**
 * Uji murni ProviderDescriptionScraper tanpa DB/HTTP/model/boot Laravel:
 * mode HTML (pattern bertoken) dan mode JSON inline.
 */
class ProviderDescriptionScraperTest extends TestCase
{
    public function test_build_regex_returns_null_when_id_token_missing(): void
    {
        $this->assertNull(
            ProviderDescriptionScraper::buildDescriptionPatternRegex('<span>{desc}</span>')
        );
    }

    public function test_build_regex_returns_null_when_desc_token_missing(): void
    {
        $this->assertNull(
            ProviderDescriptionScraper::buildDescriptionPatternRegex('<span id="serviceDesc{id}"></span>')
        );
    }

    public function test_build_regex_returns_null_when_both_tokens_missing(): void
    {
        $this->assertNull(
            ProviderDescriptionScraper::buildDescriptionPatternRegex('<span>literal only</span>')
        );
    }

    public function test_build_regex_uses_default_id_pattern_and_named_groups(): void
    {
        $regex = ProviderDescriptionScraper::buildDescriptionPatternRegex(
            '<span id="serviceDesc{id}" class="d-none">{desc}</span>'
        );

        $this->assertNotNull($regex);
        $this->assertStringStartsWith('~', $regex);
        $this->assertStringEndsWith('~s', $regex);

        // Default id_pattern = \d+ dan grup bernama id/desc tersedia.
        $this->assertSame(1, preg_match(
            $regex,
            '<span id="serviceDesc42" class="d-none">Isi</span>',
            $matches
        ));
        $this->assertSame('42', $matches['id']);
        $this->assertSame('Isi', $matches['desc']);

        // Bukan digit -> tidak cocok (membuktikan id_pattern default \d+ dipakai).
        $this->assertSame(0, preg_match(
            $regex,
            '<span id="serviceDescabc" class="d-none">Isi</span>'
        ));
    }

    public function test_build_regex_returns_null_for_duplicate_tokens(): void
    {
        // Dua named group dengan nama sama ditolak PCRE; kita tolak lebih awal.
        $this->assertNull(
            ProviderDescriptionScraper::buildDescriptionPatternRegex('<b id="{id}">x</b><b id="{id}">{desc}</b>')
        );
        $this->assertNull(
            ProviderDescriptionScraper::buildDescriptionPatternRegex('<b id="{id}">{desc}</b><i>{desc}</i>')
        );
        $this->assertSame(
            [],
            ProviderDescriptionScraper::extractDescriptionsByPattern(
                '<b id="1">A</b><b id="2">B</b>',
                '<b id="{id}">x</b><b id="{id}">{desc}</b>'
            )
        );
    }

    public function test_extracts_sl_style_descriptions_raw(): void
    {
        $body = '<span id="serviceDesc591" class="d-none">Halo<br /> Dunia</span>'
            .'<span id="serviceDesc592" class="d-none">  </span>';

        $pattern = '<span id="serviceDesc{id}" class="d-none">{desc}</span>';

        $map = ProviderDescriptionScraper::extractDescriptionsByPattern($body, $pattern);

        $this->assertSame([
            '591' => 'Halo<br /> Dunia',
            '592' => '  ',
        ], $map);
    }

    public function test_extracts_globalsmm_style_with_wildcard_token(): void
    {
        $body = '<div class="service-public-data" id="service-public-data-702" style="display:none;">'
            .'<div data-title>X</div><div data-desc>Isi 702</div>';

        $pattern = '<div class="service-public-data" id="service-public-data-{id}"{*}<div data-desc>{desc}</div>';

        $map = ProviderDescriptionScraper::extractDescriptionsByPattern($body, $pattern);

        $this->assertSame(['702' => 'Isi 702'], $map);
    }

    public function test_first_occurrence_wins_for_duplicate_ids(): void
    {
        $body = '<span id="serviceDesc10" class="d-none">Pertama</span>'
            .'<span id="serviceDesc10" class="d-none">Kedua</span>';

        $pattern = '<span id="serviceDesc{id}" class="d-none">{desc}</span>';

        $map = ProviderDescriptionScraper::extractDescriptionsByPattern($body, $pattern);

        $this->assertSame(['10' => 'Pertama'], $map);
    }

    public function test_literal_regex_characters_are_escaped(): void
    {
        $patternWithoutId = '<p class="a?b">{desc}</p>';
        $patternWithId = '<p class="a?b" data-id="{id}">{desc}</p>';
        $matchingBody = '<p class="a?b" data-id="7">cocok</p>';
        $nonMatchingBody = '<p class="aXb" data-id="7">tidak cocok</p>';

        $this->assertSame(
            ['7' => 'cocok'],
            ProviderDescriptionScraper::extractDescriptionsByPattern($matchingBody, $patternWithId)
        );

        // Karakter "?" dan "." tidak boleh berperilaku sebagai regex pada teks literal.
        $this->assertSame(
            [],
            ProviderDescriptionScraper::extractDescriptionsByPattern($nonMatchingBody, $patternWithId)
        );

        // Pattern tanpa {id} dianggap tidak valid -> tidak ada ekstraksi.
        $this->assertSame(
            [],
            ProviderDescriptionScraper::extractDescriptionsByPattern($matchingBody, $patternWithoutId)
        );
    }

    public function test_extract_returns_empty_when_pattern_invalid(): void
    {
        $this->assertSame(
            [],
            ProviderDescriptionScraper::extractDescriptionsByPattern('<p>x</p>', '{desc}')
        );
    }

    public function test_broken_id_pattern_falls_back_and_never_warns(): void
    {
        $body = '<b id="11">Halo</b>';

        // id_pattern tidak valid (kurung tak tertutup) -> fallback ke \d+, tanpa warning.
        $this->assertSame(
            ['11' => 'Halo'],
            ProviderDescriptionScraper::extractDescriptionsByPattern($body, '<b id="{id}">{desc}</b>', '(unclosed')
        );

        // id_pattern yang membawa named group sendiri juga diabaikan.
        $this->assertSame(
            ['11' => 'Halo'],
            ProviderDescriptionScraper::extractDescriptionsByPattern($body, '<b id="{id}">{desc}</b>', '(?<x>\d+)')
        );

        // Named group sintaks PCRE lain juga diabaikan.
        $this->assertSame(
            ['11' => 'Halo'],
            ProviderDescriptionScraper::extractDescriptionsByPattern($body, '<b id="{id}">{desc}</b>', '(?P<x>\\d+)')
        );

        // id_pattern kosong -> default \d+.
        $this->assertSame(
            ['11' => 'Halo'],
            ProviderDescriptionScraper::extractDescriptionsByPattern($body, '<b id="{id}">{desc}</b>', '')
        );
    }

    public function test_extract_inline_json_returns_array_payload(): void
    {
        $body = '<html><script>window.SERVICES_DATA = [{"id":1,"description":"Satu"}];</script></html>';

        $this->assertSame(
            '[{"id":1,"description":"Satu"}]',
            ProviderDescriptionScraper::extractInlineJson($body, 'SERVICES_DATA')
        );
    }

    public function test_extract_inline_json_fallback_handles_bracket_semicolon_inside_string(): void
    {
        $body = '<script>window.SERVICES_DATA = ['
            .'{"id": 1, "description": "a ]; b"}, '
            .'{"id": 2, "description": "dua"}'
            .'];</script>';

        $json = ProviderDescriptionScraper::extractInlineJson($body, 'SERVICES_DATA');

        $this->assertNotNull($json);
        $decoded = json_decode($json, true);
        $this->assertCount(2, $decoded);
        $this->assertSame(1, $decoded[0]['id']);
        $this->assertSame('a ]; b', $decoded[0]['description']);
    }

    public function test_extract_inline_json_returns_null_when_missing_empty_key_or_not_array(): void
    {
        $this->assertNull(ProviderDescriptionScraper::extractInlineJson('<div>no data</div>', 'SERVICES_DATA'));
        $this->assertNull(ProviderDescriptionScraper::extractInlineJson(
            'window.SERVICES_DATA = [{"id":1}];',
            ''
        ));
        $this->assertNull(ProviderDescriptionScraper::extractInlineJson(
            'window.SERVICES_DATA = {"id":1};',
            'SERVICES_DATA'
        ));
        $this->assertNull(ProviderDescriptionScraper::extractInlineJson(
            'window.SERVICES_DATA = "bukan array";',
            'SERVICES_DATA'
        ));
    }

    public function test_extract_json_descriptions_uses_default_fields_and_skips_invalid_items(): void
    {
        $body = '<script>window.SERVICES_DATA = ['
            .'{"id": 1, "description": "Satu"},'
            .'{"id": "2", "description": "Dua <br /> baru"},'
            .'"bukan item",'
            .'{"description": "tanpa id"},'
            .'{"id": "", "description": "id kosong"},'
            .'{"id": ["1"], "description": "id non-scalar"}'
            .'];</script>';

        $map = ProviderDescriptionScraper::extractJsonDescriptions($body, 'SERVICES_DATA');

        $this->assertSame([
            '1' => 'Satu',
            '2' => 'Dua <br /> baru',
        ], $map);
    }

    public function test_extract_json_descriptions_supports_nested_fields(): void
    {
        $body = '<script>window.SERVICES_DATA = ['
            .'{"service": {"id": 77}, "detail": {"description": "Nested"}}'
            .'];</script>';

        $map = ProviderDescriptionScraper::extractJsonDescriptions(
            $body,
            'SERVICES_DATA',
            'service.id',
            'detail.description'
        );

        $this->assertSame(['77' => 'Nested'], $map);
    }

    public function test_extract_json_descriptions_returns_empty_without_payload(): void
    {
        $this->assertSame([], ProviderDescriptionScraper::extractJsonDescriptions('<div>x</div>', 'SERVICES_DATA'));
        $this->assertSame([], ProviderDescriptionScraper::extractJsonDescriptions('window.SERVICES_DATA = [];', 'SERVICES_DATA'));
    }

    public function test_extract_from_body_mode_json(): void
    {
        $body = '<script>window.SERVICES_DATA = [{"sid": 5, "desc": "Isi lima"}];</script>';

        $this->assertSame(
            ['5' => 'Isi lima'],
            ProviderDescriptionScraper::extractFromBody($body, [
                'mode' => 'json',
                'data_key' => 'SERVICES_DATA',
                'id_field' => 'sid',
                'description_field' => 'desc',
            ])
        );
    }

    public function test_extract_from_body_mode_json_returns_empty_when_data_key_empty(): void
    {
        $body = '<script>window.SERVICES_DATA = [{"id": 5, "description": "Isi lima"}];</script>';

        $this->assertSame([], ProviderDescriptionScraper::extractFromBody($body, ['mode' => 'json']));
    }

    public function test_extract_from_body_mode_html(): void
    {
        $body = '<span id="serviceDesc8" class="d-none">Isi 8</span>';

        $this->assertSame(
            ['8' => 'Isi 8'],
            ProviderDescriptionScraper::extractFromBody($body, [
                'mode' => 'html',
                'description_pattern' => '<span id="serviceDesc{id}" class="d-none">{desc}</span>',
            ])
        );

        $this->assertSame([], ProviderDescriptionScraper::extractFromBody($body, [
            'mode' => 'html',
            'description_pattern' => '',
        ]));
    }

    public function test_extract_from_body_explicit_mode_overrides_data_key(): void
    {
        $htmlBody = '<span id="serviceDesc8" class="d-none">Isi 8</span>';

        $this->assertSame(
            ['8' => 'Isi 8'],
            ProviderDescriptionScraper::extractFromBody($htmlBody, [
                'mode' => 'HTML',
                'data_key' => 'SERVICES_DATA',
                'description_pattern' => '<span id="serviceDesc{id}" class="d-none">{desc}</span>',
            ])
        );
    }

    public function test_extract_from_body_auto_selects_json_when_data_key_present(): void
    {
        $body = '<script>window.SERVICES_DATA = [{"id": 1, "description": "Satu"}];</script>';

        $this->assertSame(
            ['1' => 'Satu'],
            ProviderDescriptionScraper::extractFromBody($body, [
                'data_key' => 'SERVICES_DATA',
            ])
        );
    }

    public function test_extract_from_body_auto_selects_html_without_data_key(): void
    {
        $body = '<span id="serviceDesc9" class="d-none">Isi 9</span>';

        $this->assertSame(
            ['9' => 'Isi 9'],
            ProviderDescriptionScraper::extractFromBody($body, [
                'data_key' => '',
                'description_pattern' => '<span id="serviceDesc{id}" class="d-none">{desc}</span>',
            ])
        );
    }

    public function test_extract_from_body_unknown_mode_returns_empty(): void
    {
        $body = '<span id="serviceDesc9" class="d-none">Isi 9</span>';

        $this->assertSame([], ProviderDescriptionScraper::extractFromBody($body, [
            'mode' => 'xml',
            'data_key' => 'SERVICES_DATA',
            'description_pattern' => '<span id="serviceDesc{id}" class="d-none">{desc}</span>',
        ]));
    }
}
