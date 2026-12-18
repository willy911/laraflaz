<?php

namespace Tests\Feature;

use App\Models\AutoDesc;
use App\Models\Info;
use App\Models\Page;
use App\Models\ReplaceKeyword;
use App\Models\TicketReply;
use App\Models\WebsiteConfig;
use App\Support\LegacyText;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Verifikasi perbaikan mojibake teks legacy secara global (read-time) lewat
 * listener Eloquent Model::retrieved.
 *
 * WAJIB DB_DATABASE=fp_test_dev. Test ini read-only terhadap database:
 * tidak membuat, mengubah, maupun menghapus baris apa pun.
 */
class GlobalLegacyTextTest extends TestCase
{
    /** Pola sisa mojibake yang tidak boleh muncul pada teks hasil repair. */
    private const MOJIBAKE_PATTERN = '/[ðâÃÄÅ]/u';

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Global legacy text tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');
    }

    public function test_replace_keyword_eloquent_attributes_are_repaired_without_writing_db(): void
    {
        $row = $this->findRawMojibakeRow('replace_keyword', 'name', ['id', 'name', 'target']);

        if ($row === null) {
            $this->markTestSkipped('fp_test_dev has no raw mojibake replace_keyword.name sample.');
        }

        $rawName = (string) $row->name;
        $expected = LegacyText::repairMojibake($rawName);
        $this->assertNotSame($rawName, $expected);

        $keyword = ReplaceKeyword::query()->findOrFail($row->id);

        $this->assertSame($expected, $keyword->name);
        $this->assertSame($expected, $keyword->getAttribute('name'));
        $this->assertSame($expected, $keyword->toArray()['name'] ?? null);
        $this->assertDoesNotMatchRegularExpression(self::MOJIBAKE_PATTERN, (string) $keyword->name);

        $rawTarget = $row->target;
        $expectedTarget = is_string($rawTarget) ? LegacyText::repairMojibake($rawTarget) : $rawTarget;
        $this->assertSame($expectedTarget, $keyword->target);
        $this->assertSame($expectedTarget, $keyword->toArray()['target'] ?? null);

        // Read-time: nilai mentah di database tidak boleh berubah.
        $this->assertSame(
            $rawName,
            DB::table('replace_keyword')->where('id', $row->id)->value('name'),
            'Reading ReplaceKeyword must not write repaired text back to database.'
        );
    }

    public function test_other_content_models_are_repaired_globally_without_writing_db(): void
    {
        $targets = [
            'auto_desc.name' => [AutoDesc::class, 'auto_desc', 'name'],
            'auto_desc.description' => [AutoDesc::class, 'auto_desc', 'description'],
            'info.content' => [Info::class, 'info', 'content'],
            'page.content' => [Page::class, 'page', 'content'],
            'ticket_reply.msg' => [TicketReply::class, 'ticket_reply', 'msg'],
            'website_config.value' => [WebsiteConfig::class, 'website_config', 'value'],
        ];

        $verified = 0;

        foreach ($targets as $label => [$modelClass, $table, $column]) {
            $row = $this->findRawMojibakeRow($table, $column);

            if ($row === null) {
                continue;
            }

            $raw = (string) $row->{$column};
            $expected = LegacyText::repairMojibake($raw);
            $this->assertNotSame($raw, $expected, "{$label} sample must be mojibake.");

            /** @var Model $model */
            $model = $modelClass::query()->find($row->id);
            $this->assertNotNull($model, "{$label} model must be loadable via Eloquent.");

            $this->assertSame(
                $expected,
                $model->getAttribute($column),
                "{$label} must be repaired globally via Model::retrieved."
            );

            // Read-time: nilai mentah di database tidak boleh berubah.
            $this->assertSame(
                $raw,
                DB::table($table)->where('id', $row->id)->value($column),
                "{$label} must not be written back to database."
            );

            $verified++;
        }

        if ($verified === 0) {
            $this->markTestSkipped('fp_test_dev has no raw mojibake samples for the global content models.');
        }
    }

    /**
     * Cari baris pertama (read-only) yang kolomnya masih mojibake.
     *
     * @param  array<int, string>  $columns
     */
    private function findRawMojibakeRow(string $table, string $column, array $columns = []): ?object
    {
        $select = $columns === [] ? ['id', $column] : $columns;

        if (! in_array('id', $select, true)) {
            array_unshift($select, 'id');
        }

        if (! in_array($column, $select, true)) {
            $select[] = $column;
        }

        $select = array_values(array_unique($select));

        foreach (DB::table($table)->select($select)->lazyById(200) as $row) {
            $value = $row->{$column};

            if (is_string($value) && $value !== '' && LegacyText::repairMojibake($value) !== $value) {
                return $row;
            }
        }

        return null;
    }
}
