<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Jobs\ExtractMeiliFileTextJob;
use Exceedone\Exment\Jobs\SyncMeiliDocumentJob;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\File;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\FileServer\TextExtractor;
use Exceedone\Exment\Services\Meili\DocumentMapper;
use Exceedone\Exment\Services\Meili\FileText;
use Exceedone\Exment\Services\Meili\FileTextReader;
use Exceedone\Exment\Services\Meili\GlobalSearch\HeaderSuggester;
use Exceedone\Exment\Services\Meili\GlobalSearch\ReadableAttributes;
use Exceedone\Exment\Services\Meili\IndexSettings;
use Exceedone\Exment\Services\Meili\MeiliSearchService;
use Exceedone\Exment\Services\Meili\MeiliSync;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

/**
 * The full-text search of the contents of the files of the records (ISS00051, phase 2): off at
 * first; the text from the cache only (the reading queued); the limits; a file column hidden from
 * a viewer neither matches nor gives the excerpt; the excerpt escaped; the reading in a child
 * process; a zip bomb and an XML external entity refused; an attachment syncs its record.
 */
class MeiliFileTextTest extends UnitTestBase
{
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL;

    /** @var array<int, string> */
    protected array $temps = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        $this->setFileText(false);
    }

    protected function tearDown(): void
    {
        FileTextReader::$runner = null;
        foreach ($this->temps as $temp) {
            @unlink($temp);
        }
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }

    public function testOffAtFirstNothingIsAddedOrQueued(): void
    {
        $this->assertFalse(FileText::enabled());
        Queue::fake();
        [$record] = $this->recordWithFiles(['memo.txt' => 'apple banana']);
        $doc = $this->map($record);
        $this->assertArrayNotHasKey(FileText::ATTRIBUTE, $doc);
        Queue::assertNotPushed(ExtractMeiliFileTextJob::class);
        $this->assertNotContains(FileText::ATTRIBUTE, IndexSettings::build([])['searchableAttributes']);
        $this->assertSame([], FileText::cropAttributes());
    }

    public function testOnTheTextComesFromTheCacheAndAFileNotReadYetIsQueuedOnce(): void
    {
        $this->setFileText(true);
        Queue::fake();
        [$record, $files] = $this->recordWithFiles(['memo.txt' => 'apple banana', 'notes.md' => 'cherry']);
        $doc = $this->map($record);
        $this->assertArrayNotHasKey(FileText::ATTRIBUTE, $doc, 'nothing read in the request');
        Queue::assertPushed(ExtractMeiliFileTextJob::class, 2);
        $this->map($record);
        Queue::assertPushed(ExtractMeiliFileTextJob::class, 2);

        FileText::remember($files[0], 'apple banana', 'done');
        FileText::remember($files[1], 'cherry', 'done');
        $doc = $this->map($record);
        $this->assertSame([FileText::ATTACHMENTS => "apple banana\ncherry"], $doc[FileText::ATTRIBUTE]);
        $this->assertContains(FileText::ATTRIBUTE, IndexSettings::build([])['searchableAttributes']);
        $this->assertSame([FileText::ATTRIBUTE], FileText::cropAttributes());
    }

    public function testTheJobReadsInAChildKeepsTheTextAndSyncsTheRecord(): void
    {
        $this->setFileText(true);
        Queue::fake();
        [$record, $files] = $this->recordWithFiles(['memo.txt' => 'apple banana']);
        FileTextReader::$runner = function (string $local, string $name) {
            return [strtoupper((string) file_get_contents($local)), 'text'];
        };
        (new ExtractMeiliFileTextJob(strval($files[0]->uuid), self::TABLE, $record->id))->handle();
        $this->assertSame(['text' => 'APPLE BANANA', 'status' => 'done'], Cache::get(FileText::cacheKey($files[0])));
        Queue::assertPushed(SyncMeiliDocumentJob::class, fn ($job) => $job->tableName === self::TABLE && intval($job->valueId) === intval($record->id));
    }

    public function testAFileNotReadIsKeptAsSuchAndTold(): void
    {
        $this->setFileText(true);
        Queue::fake();
        [$record, $files] = $this->recordWithFiles(['broken.docx' => 'not a docx']);
        // the child gives no text (a broken, encrypted or too deep file)
        FileTextReader::$runner = fn (string $local, string $name) => null;
        $log = \Illuminate\Support\Facades\Log::spy();
        (new ExtractMeiliFileTextJob(strval($files[0]->uuid), self::TABLE, $record->id))->handle();

        $this->assertSame(['text' => '', 'status' => 'unreadable'], Cache::get(FileText::cacheKey($files[0])));
        $log->shouldHaveReceived('notice')->withArgs(function ($message) use ($files) {
            return str_contains($message, '(unreadable)') && str_contains($message, strval($files[0]->uuid)) && !str_contains($message, 'broken.docx');
        })->once();
    }

    public function testTheAttachmentsAreSearchedOnTheDatabaseWithoutMeilisearch(): void
    {
        if (!\Exceedone\Exment\Services\Meili\FileTextDb::tableReady()) {
            $this->markTestSkipped('the table file_texts is not there (migrate)');
        }
        $this->setFileText(true);
        System::meili_global_search(false);
        System::clearRequestSession();
        \Illuminate\Support\Facades\Queue::fake();
        $this->assertTrue(\Exceedone\Exment\Services\Meili\FileTextDb::searched());

        [$record, $files] = $this->recordWithFiles(['memo.txt' => 'not read here']);
        FileTextReader::$runner = fn (string $local, string $name) => ['見積の控え ftxtalpha 鳳凰堂かすてら', 'text'];
        (new ExtractMeiliFileTextJob(strval($files[0]->uuid), self::TABLE, $record->id))->handle();

        $row = \DB::table('file_texts')->where('file_uuid', $files[0]->uuid)->first();
        $this->assertNotNull($row);
        $this->assertSame([FileText::ATTACHMENTS, self::TABLE, intval($record->id)], [$row->file_key, $row->parent_type, intval($row->parent_id)]);

        // the search of Exment on the database finds the record by the words of its file. With LIKE:
        // InnoDB's FULLTEXT index sees no row before the commit, and this test is in a transaction
        // (the ngram index is checked outside a transaction)
        \Exceedone\Exment\Services\Meili\FileTextDb::$forceMode = 'like';
        $table = CustomTable::getEloquent(self::TABLE);
        foreach (['ftxtalpha', '鳳凰堂'] as $word) {
            $ids = $table->searchValue($word, ['searchDocument' => true, 'maxCount' => 1000])->pluck('id')->map(fn ($id) => intval($id))->all();
            $this->assertContains(intval($record->id), $ids, $word . ' (' . \Exceedone\Exment\Services\Meili\FileTextDb::mode() . ')');
        }
        $this->assertNotContains(intval($record->id), $table->searchValue('nowhere-to-be-found', ['searchDocument' => true])->pluck('id')->map(fn ($id) => intval($id))->all());

        // with the search of Meilisearch on, the database is not searched for it
        System::meili_global_search(true);
        System::clearRequestSession();
        $this->assertFalse(\Exceedone\Exment\Services\Meili\FileTextDb::searched());

        // the attachment removed: its text too
        \Exceedone\Exment\Services\Meili\FileTextDb::forget(strval($files[0]->uuid));
        $this->assertNull(\DB::table('file_texts')->where('file_uuid', $files[0]->uuid)->first());
        \Exceedone\Exment\Services\Meili\FileTextDb::reset();
    }

    /**
     * MATCH ... AGAINST only with the FULLTEXT index (MySQL): without it (a migration stopped after
     * the table was made) the search uses LIKE instead of failing.
     */
    public function testTheSearchUsesMatchOnlyWithTheIndex(): void
    {
        \Exceedone\Exment\Services\Meili\FileTextDb::reset();
        try {
            $mysql = \DB::connection()->getDriverName() === 'mysql'
                && stripos(strval(\DB::selectOne('select version() as v')->v ?? ''), 'mariadb') === false;
            $index = \Exceedone\Exment\Services\Meili\FileTextDb::hasFulltextIndex();
            if ($mysql) {
                $this->assertTrue($index, 'the migration made the index');
            } else {
                $this->assertFalse($index);
            }
            $this->assertSame($index ? 'fulltext' : 'like', \Exceedone\Exment\Services\Meili\FileTextDb::mode());
        } finally {
            \Exceedone\Exment\Services\Meili\FileTextDb::reset();
        }
    }

    public function testTheFilesOfBeforeAreReadAFewAtATime(): void
    {
        if (!\Exceedone\Exment\Services\Meili\FileTextDb::tableReady()) {
            $this->markTestSkipped('the table file_texts is not there (migrate)');
        }
        $backfill = \Exceedone\Exment\Services\Meili\FileTextBackfill::class;
        $backfill::reset();
        // off: nothing
        Queue::fake();
        $this->assertSame(0, $backfill::step());
        Queue::assertNothingPushed();

        $this->setFileText(true);
        System::meili_global_search(false);
        System::clearRequestSession();
        Queue::fake();
        [$record, $files] = $this->recordWithFiles(['a.txt' => 'a', 'b.txt' => 'b', 'c.txt' => 'c']);
        // a file whose text is kept already is not read again
        \DB::table('file_texts')->insert(['file_uuid' => strval($files[2]->uuid), 'parent_type' => self::TABLE, 'parent_id' => $record->id, 'file_key' => FileText::ATTACHMENTS, 'text' => 'kept', 'created_at' => now(), 'updated_at' => now()]);
        $waiting = $backfill::filesQuery()->pluck('uuid')->map(fn ($uuid) => strval($uuid))->all();
        $this->assertContains(strval($files[0]->uuid), $waiting);
        $this->assertContains(strval($files[1]->uuid), $waiting);
        $this->assertNotContains(strval($files[2]->uuid), $waiting);

        // one at a time: each step goes on after the one before
        $backfill::start();
        $this->assertSame(1, $backfill::step(1));
        $this->assertSame($waiting[0], $backfill::state()['cursor']);
        $this->assertTrue($backfill::running());
        $this->assertSame(1, $backfill::step(1));
        $this->assertSame($waiting[1], $backfill::state()['cursor']);
        Queue::assertPushed(ExtractMeiliFileTextJob::class, 2);

        // to the end: every file waiting is queued once, then it stops
        $guard = count($waiting) + 2;
        while ($backfill::running() && $guard-- > 0) {
            $backfill::step(50);
        }
        $this->assertFalse($backfill::running());
        $this->assertNotNull($backfill::state()['finished_at']);
        $this->assertSame(count($waiting), $backfill::state()['queued']);
        foreach ([$files[0], $files[1]] as $file) {
            Queue::assertPushed(ExtractMeiliFileTextJob::class, fn ($job) => $job->fileUuid === strval($file->uuid) && $job->tableName === self::TABLE && intval($job->valueId) === intval($record->id));
        }
        Queue::assertNotPushed(ExtractMeiliFileTextJob::class, fn ($job) => $job->fileUuid === strval($files[2]->uuid));
        $progress = $backfill::progress();
        $this->assertGreaterThanOrEqual(3, $progress['total']);
        $this->assertGreaterThanOrEqual(1, $progress['kept']);

        // the settings page: the button, and pressing it starts from the first file
        $html = $this->get(admin_url('meili_setting'))->assertStatus(200)->getContent();
        $this->assertStringContainsString('meili-file-text-backfill-button', strval($html));
        Queue::fake();
        $this->post(admin_url('meili_setting/file-text-backfill'))->assertRedirect(admin_url('meili_setting'));
        // from the first file again: the first files in the order of their uuid are queued (which
        // ones depends on the other files of the database, and a queue of "sync" takes 20 only)
        $first = $backfill::filesQuery()->limit(1)->value('uuid');
        Queue::assertPushed(ExtractMeiliFileTextJob::class, fn ($job) => $job->fileUuid === strval($first));
        $this->assertGreaterThan(0, $backfill::state()['queued']);
        // with the search of Meilisearch on, no button (the index reads the files of before)
        System::meili_global_search(true);
        System::clearRequestSession();
        System::clearCache();
        $this->assertFalse(\Exceedone\Exment\Services\Meili\FileTextDb::searched());
        $this->assertStringNotContainsString('meili-file-text-backfill-button', strval($this->get(admin_url('meili_setting'))->getContent()));
        $backfill::reset();
    }

    public function testTheLimits(): void
    {
        $this->setFileText(true);
        Queue::fake();
        [$record, $files] = $this->recordWithFiles(['a.txt' => 'x', 'b.txt' => 'y', 'c.png' => 'image']);
        FileText::remember($files[0], str_repeat('a', FileText::MAX_CHARS - 5), 'done');
        FileText::remember($files[1], str_repeat('b', 100), 'done');
        $text = $this->map($record)[FileText::ATTRIBUTE][FileText::ATTACHMENTS];
        $this->assertSame(FileText::MAX_CHARS + 1, mb_strlen($text), 'at most MAX_CHARS of text (and the line between)');
        Queue::assertNotPushed(ExtractMeiliFileTextJob::class, fn ($job) => $job->fileUuid === strval($files[2]->uuid));
        $this->assertSame(20, FileText::MAX_FILES);
        $this->assertSame(10 * 1024 * 1024, FileText::MAX_FILE_BYTES);
    }

    public function testAFileColumnHiddenFromTheViewerIsNotSearchedNorExcerpted(): void
    {
        $this->setFileText(true);
        $table = CustomTable::getEloquent(self::TABLE);
        $this->assertNull(FileText::readableKeys($table), 'an administrator reads every file');

        $this->hideFileColumn(true);
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_USER2), 'admin');
        System::clearRequestSession();
        $keys = FileText::readableKeys($table);
        $this->assertSame([FileText::ATTACHMENTS], $keys);
        $this->assertFalse(FileText::isReadableKey($table, FileText::COLUMN_PREFIX . 'file'));
        $paths = ReadableAttributes::forTable($table);
        $this->assertIsArray($paths);
        $this->assertContains('files.' . FileText::ATTACHMENTS, $paths);
        $this->assertNotContains('files.' . FileText::COLUMN_PREFIX . 'file', $paths);
        $this->assertNotContains(FileText::ATTRIBUTE, $paths);

        // the suggestions in the header: a hit whose only match is in the hidden column is dropped
        $pre = MeiliSearchService::highlightPre();
        $post = MeiliSearchService::highlightPost();
        $hit = [
            'label' => 'Record', 'table_name' => self::TABLE,
            'formatted' => ['label' => 'Record', 'files' => [FileText::COLUMN_PREFIX . 'file' => "secret {$pre}word{$post}"]],
            'matches' => ['files.' . FileText::COLUMN_PREFIX . 'file' => [['start' => 7, 'length' => 4]]],
        ];
        $this->assertNull($this->permittedSnippet($hit, $table, 'Record'));
        // the attachments are read by whoever reads the record
        $hit['formatted']['files'] = [FileText::ATTACHMENTS => "memo {$pre}word{$post}"];
        $hit['matches'] = ['files.' . FileText::ATTACHMENTS => [['start' => 5, 'length' => 4]]];
        $this->assertSame("memo {$pre}word{$post}", $this->permittedSnippet($hit, $table, 'Record'));

        // shown again in the form: read again
        $this->hideFileColumn(false);
        System::clearRequestSession();
        $this->assertNull(FileText::readableKeys($table));

        // a text column hidden, every file readable: the files are still searched, each key by its
        // name (Meilisearch matches nothing for "files" alone in attributesToSearchOn)
        $this->hideFileColumn(true, 'text');
        $paths = ReadableAttributes::forTable($table);
        $this->assertIsArray($paths);
        $this->assertNotContains('fields.text', $paths);
        $this->assertContains('files.' . FileText::ATTACHMENTS, $paths);
        $this->assertContains('files.' . FileText::COLUMN_PREFIX . 'file', $paths);
        $this->assertNotContains(FileText::ATTRIBUTE, $paths);
        $this->hideFileColumn(false, 'text');
    }

    public function testTheExcerptIsCutByCharacters(): void
    {
        // Japanese has no spaces: the crop of Meilisearch (by words) gave the whole text
        $pre = '<em>';
        $post = '</em>';
        $text = str_repeat('鳳凰堂かすてらのメモ。', 20) . $pre . '東雲商事' . $post . str_repeat('紫陽花の写真のメモ。', 20);
        $excerpt = FileText::excerpt($text, $pre, $post);
        $this->assertStringContainsString($pre . '東雲商事' . $post, $excerpt);
        $this->assertStringStartsWith('…', $excerpt);
        $this->assertStringEndsWith('…', $excerpt);
        $this->assertLessThanOrEqual(FileText::EXCERPT_BEFORE + FileText::EXCERPT_AFTER + mb_strlen($pre . '東雲商事' . $post) + 2, mb_strlen($excerpt));

        // short: as it is; a second highlight near the end of the window is not cut in two
        $this->assertSame("memo {$pre}word{$post}", FileText::excerpt("memo {$pre}word{$post}", $pre, $post));
        $near = $pre . 'a' . $post . str_repeat('x', FileText::EXCERPT_AFTER - 3) . $pre . 'bbbbbb' . $post . str_repeat('y', 50);
        $this->assertStringContainsString($pre . 'bbbbbb' . $post, FileText::excerpt($near, $pre, $post));
    }

    public function testTheExcerptOfAFileIsEscaped(): void
    {
        $pre = MeiliSearchService::highlightPre();
        $post = MeiliSearchService::highlightPost();
        $html = HeaderSuggester::toHighlightedHtml("<script>alert(1)</script> {$pre}word{$post} <img src=x onerror=y>");
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('<mark>word</mark>', $html);
        $this->assertSame("{$pre}word{$post}", MeiliSearchService::pickHighlightedSnippet(['label' => 'x', 'fields' => ['a' => 'b'], 'files' => ['__attachments' => "{$pre}word{$post}"]]));
    }

    public function testAZipBombAndAnXmlExternalEntityAreRefused(): void
    {
        // a part that unpacks far beyond its packed size
        $bomb = $this->docx(str_repeat('A', 5 * 1024 * 1024));
        $this->assertNull(TextExtractor::extract($bomb, 'bomb.docx'));

        // an external entity is never read: the words of the document only
        $secret = $this->temp('SECRET-OF-THE-SERVER');
        $xml = '<?xml version="1.0"?><!DOCTYPE w:document [<!ENTITY xxe SYSTEM "file://' . $secret . '">]>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>hello &xxe; world</w:t></w:r></w:p></w:body></w:document>';
        $docx = $this->docx($xml, false);
        $result = TextExtractor::extract($docx, 'xxe.docx');
        $this->assertNotNull($result);
        $this->assertStringContainsString('hello', $result[0]);
        $this->assertStringNotContainsString('SECRET-OF-THE-SERVER', $result[0]);
        $this->assertSame(50 * 1024 * 1024, TextExtractor::ZIP_TOTAL_MAX_BYTES);
    }

    public function testTheChildProcessHasATimeAndAMemoryLimit(): void
    {
        $command = FileTextReader::command('/tmp/a.txt', 'a.txt');
        $this->assertSame(PHP_BINARY, $command[0]);
        $this->assertContains('memory_limit=' . FileTextReader::MEMORY, $command);
        $this->assertContains('max_execution_time=' . FileTextReader::TIMEOUT, $command);
        $this->assertContains('exment:meili-extract-text', $command);
        // a real child reads a text file
        $local = $this->temp("line one\nline two");
        $result = FileTextReader::extract($local, 'note.txt');
        $this->assertNotNull($result, 'the child process ran');
        $this->assertStringContainsString('line two', $result[0]);
    }

    public function testAnAttachmentSyncsItsRecord(): void
    {
        $this->setFileText(true);
        config(['meilisearch.realtime_sync' => true]);
        Queue::fake();
        $record = CustomTable::getEloquent(self::TABLE)->getValueModel();
        $record->setValue(['text' => 'parent']);
        $record->save();
        Queue::fake();
        $document = CustomTable::getEloquent('document')->getValueModel();
        $document->parent_type = self::TABLE;
        $document->parent_id = $record->id;
        $document->setValue(['document_name' => 'memo.txt', 'file_uuid' => 'x']);
        MeiliSync::handleAttachment($document);
        Queue::assertPushed(SyncMeiliDocumentJob::class, fn ($job) => $job->tableName === self::TABLE && intval($job->valueId) === intval($record->id));
    }

    // ---- helpers

    protected function setFileText(bool $on): void
    {
        System::meili_file_text($on);
        System::clearCache();
        System::clearRequestSession();
    }

    /**
     * A record with attachments: [record, [File...]].
     *
     * @param array<string, string> $files name => content
     * @return array{0: mixed, 1: array<int, File>}
     */
    protected function recordWithFiles(array $files): array
    {
        $record = CustomTable::getEloquent(self::TABLE)->getValueModel();
        $record->setValue(['text' => 'with files']);
        $record->saveOrFail();
        $made = [];
        foreach ($files as $name => $content) {
            $file = File::put(null, self::TABLE . '/' . uniqid() . '_' . $name, $content);
            $file->filename = $name;
            $file->parent_type = self::TABLE;
            $file->parent_id = $record->id;
            $file->custom_column_id = null;
            $file->save();
            $made[] = $file;
        }
        return [$record, $made];
    }

    /** @return array<string, mixed> */
    protected function map(\Exceedone\Exment\Model\CustomValue $record): array
    {
        $table = CustomTable::getEloquent(self::TABLE);
        return (new DocumentMapper())->map($record, $table->getFreewordSearchColumns(), $table->table_name, $table->table_view_name);
    }

    protected function hideFileColumn(bool $hidden, string $columnName = 'file'): void
    {
        $table = CustomTable::getEloquent(self::TABLE);
        $column = CustomColumn::getEloquent($columnName, $table);
        $form = $table->getPriorityForm();
        $block = $form->custom_form_blocks->first();
        $formColumn = CustomFormColumn::where('custom_form_block_id', $block->id)->where('form_column_type', FormColumnType::COLUMN)->where('form_column_target_id', $column->id)->first();
        if (!$formColumn) {
            $formColumn = CustomFormColumn::create(['custom_form_block_id' => $block->id, 'form_column_type' => FormColumnType::COLUMN, 'form_column_target_id' => $column->id, 'row_no' => 1, 'column_no' => 1, 'order' => 99]);
        }
        $options = is_array($formColumn->options) ? $formColumn->options : [];
        $options['internal'] = $hidden ? '1' : '0';
        \DB::table('custom_form_columns')->where('id', $formColumn->id)->update(['options' => json_encode($options)]);
        System::clearCache();
        System::clearRequestSession();
    }

    /** @param array<string, mixed> $hit */
    protected function permittedSnippet(array $hit, CustomTable $table, string $label): ?string
    {
        $suggester = (new \ReflectionClass(HeaderSuggester::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(HeaderSuggester::class, 'permittedSnippet');
        $method->setAccessible(true);
        return $method->invoke($suggester, $hit, $table, null, $label);
    }

    protected function temp(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'exm_ft_');
        $this->assertIsString($path);
        file_put_contents($path, $content);
        $this->temps[] = $path;
        return $path;
    }

    protected function docx(string $documentXml, bool $raw = true): string
    {
        $path = tempnam(sys_get_temp_dir(), 'exm_docx_') . '.docx';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', $raw ? '<w:document><w:body><w:p><w:t>' . $documentXml . '</w:t></w:p></w:body></w:document>' : $documentXml);
        $zip->close();
        $this->temps[] = $path;
        return $path;
    }
}
