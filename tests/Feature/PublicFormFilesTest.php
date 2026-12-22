<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\PublicForm;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Storage;

/**
 * The files at the address of a public form: the ones of that form, whoever runs it.
 */
class PublicFormFilesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** @var PublicForm */
    protected $form;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Storage::fake(strval(config('admin.upload.disk')));
        $custom_form = CustomForm::getDefault(CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST));
        $form = PublicForm::where('custom_form_id', $custom_form->id)->first();
        if (!$form instanceof PublicForm) {
            $this->fail('no public form in the test data');
        }
        // run by a system administrator, who may read everything
        $form->proxy_user_id = LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_ADMIN)->value('base_user_id');
        $form->save();
        $this->form = $form;
    }

    protected function tearDown(): void
    {
        Storage::forgetDisk(strval(config('admin.upload.disk')));
        System::clearCache();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $attributes
     */
    protected function file(string $type, array $attributes = [], string $name = 'a.png'): ExmentFile
    {
        $file = ExmentFile::storeAs($type, base64_decode(static::PNG), 'test', $name);
        foreach ($attributes as $key => $value) {
            $file->setAttribute($key, $value);
        }
        $file->save();
        return $file;
    }

    protected function statusOf(ExmentFile $file, ?PublicForm $form = null): int
    {
        System::clearRequestSession();
        return $this->get(($form ?? $this->form)->getUrl('files', $file->uuid))->getStatusCode();
    }

    protected function formColumn(CustomForm $form, string $name = 'image'): CustomFormColumn
    {
        $column = new CustomFormColumn();
        $column->custom_form_block_id = CustomFormBlock::where('custom_form_id', $form->id)->min('id');
        $column->form_column_type = FormColumnType::OTHER;
        $column->form_column_target_id = 5; // an image
        $column->options = ['test' => $name];
        $column->order = 100;
        $column->save();
        return $column;
    }

    public function testTheLogoOfTheForm(): void
    {
        $logo = $this->file(FileType::PUBLIC_FORM);
        $this->assertSame(404, $this->statusOf($logo));
        $this->form->setOption('header_logo', $logo->path)->save();
        $this->assertSame(200, $this->statusOf($logo));
        // the address the page has
        $url = strval(ExmentFile::getUrl($logo, ['asPublicForm' => true, 'publicFormKey' => $this->form->uuid]));
        $this->get($url)->assertOk();
        $this->assertStringContainsString($url, strval($this->get($this->form->getUrl())->getContent()));

        // an old logo, after another one was set
        $this->form->setOption('header_logo', $this->file(FileType::PUBLIC_FORM)->path)->save();
        $this->assertSame(404, $this->statusOf($logo));
    }

    public function testAnImageOfTheCustomForm(): void
    {
        $own = $this->file(FileType::CUSTOM_FORM_COLUMN, ['custom_form_column_id' => $this->formColumn($this->form->custom_form)->id]);
        $this->assertSame(200, $this->statusOf($own));

        $other = CustomForm::whereNotIn('id', PublicForm::query()->pluck('custom_form_id'))->firstOrFail();
        $foreign = $this->file(FileType::CUSTOM_FORM_COLUMN, ['custom_form_column_id' => $this->formColumn($other)->id]);
        $this->assertSame(404, $this->statusOf($foreign));
    }

    /** an address written by hand in an HTML item or in the custom CSS */
    public function testAnAddressWrittenInTheSettings(): void
    {
        $row = ['parent_type' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'parent_id' => 1];
        $css = $this->file(FileType::CUSTOM_VALUE_DOCUMENT, $row);
        $html = $this->file(FileType::CUSTOM_VALUE_COLUMN, $row);
        $this->assertSame(404, $this->statusOf($css));
        $this->assertSame(404, $this->statusOf($html));

        $this->form->setOption('custom_css', 'body { background: url(' . $this->form->getUrl('files', $css->uuid) . '); }')->save();
        $column = $this->formColumn($this->form->custom_form, 'html');
        $column->options = ['html' => '<img src="' . $this->form->getUrl('files', $html->uuid) . '">'];
        $column->save();
        $this->assertSame(200, $this->statusOf($css));
        $this->assertSame(200, $this->statusOf($html));

        // however it is written
        $key = $this->form->uuid;
        foreach ([
            'https://www.example.com/publicform/%s/files/%s', 'https://www.example.com/exment/%s/files/%s?x=1#y', '/public/forms/%s/files/%s.png',
            '//cdn.example.com/publicform/%s/files/%s', '%s/files/%s',
        ] as $address) {
            $file = $this->file(FileType::CUSTOM_VALUE_DOCUMENT, $row);
            $written = sprintf($address, $key, $file->uuid);
            foreach ([$written, strtoupper($written), rawurlencode($written), str_replace('/', '\\/', $written), str_replace('/', '&#x2F;', $written)] as $text) {
                $this->form->setOption('custom_css', "a { background: url('$text') }")->save();
                $this->assertTrue($this->form->ownsFile($file), $text);
                $column->options = ['html' => "<img src=\"$text\">"];
                $column->save();
                $this->form->setOption('custom_css', null)->save();
                $this->assertTrue($this->form->ownsFile($file), 'item: ' . $text);
                $column->options = ['html' => ''];
                $column->save();
                $this->assertFalse($this->form->ownsFile($file));
            }
        }
        // under the page of the form
        foreach (['files/%s', './files/%s'] as $address) {
            $file = $this->file(FileType::CUSTOM_VALUE_DOCUMENT, $row);
            $this->form->setOption('complete_text', '<img src="' . sprintf($address, $file->uuid) . '">')->save();
            $this->assertTrue($this->form->ownsFile($file), $address);
        }

        // the address of the admin pages, or of a form that is not there: not one of this form
        $other = $this->file(FileType::CUSTOM_VALUE_DOCUMENT, $row);
        $this->form->setOption('custom_css', 'a { background: url(' . admin_url('files/' . $other->uuid) . ') } b { background: url(/publicform/' . make_uuid() . '/files/' . $other->uuid . ') }')->save();
        $this->assertSame(404, $this->statusOf($other));
    }

    protected function anotherForm(): PublicForm
    {
        $form = new PublicForm();
        $form->custom_form_id = CustomForm::whereNotIn('id', PublicForm::query()->pluck('custom_form_id'))->min('id');
        $form->public_form_view_name = 'another';
        $form->active_flg = true;
        $form->proxy_user_id = $this->form->proxy_user_id;
        $form->save();
        return $form;
    }

    /** a copied form: its texts have the key of the first one, and the first one has the address no more */
    public function testAnAddressWrittenInAnotherForm(): void
    {
        $row = ['parent_type' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'parent_id' => 1];
        $css = $this->file(FileType::CUSTOM_VALUE_DOCUMENT, $row);
        $html = $this->file(FileType::CUSTOM_VALUE_DOCUMENT, $row);
        $copy = $this->anotherForm();
        $this->assertSame(404, $this->statusOf($css));
        $this->assertSame(404, $this->statusOf($html));

        $copy->setOption('custom_css', 'a { background: url(' . strtoupper($this->form->getUrl('files', $css->uuid)) . ') }')->save();
        $column = $this->formColumn($copy->custom_form, 'html');
        $column->options = ['html' => '<img src="' . $this->form->getUrl('files', $html->uuid) . '">'];
        $column->save();
        $this->assertSame(200, $this->statusOf($css));
        $this->assertSame(200, $this->statusOf($html));
        // at the address that is written, not at another one
        $this->assertSame(404, $this->statusOf($css, $copy));
        $this->assertFalse($this->form->ownsFile($css));

        // the first form switched off: closed, as before
        $this->form->active_flg = false;
        $this->form->save();
        $this->assertNull(PublicForm::fileOfForm($this->form->uuid, $css->uuid));
        $this->form->active_flg = true;
        $this->form->save();
        $this->assertNotNull(PublicForm::fileOfForm($this->form->uuid, $css->uuid));

        // the copy switched off, or out of its period: its texts count for nothing
        $copy->active_flg = false;
        $copy->save();
        $this->assertSame(404, $this->statusOf($css));
        $this->assertSame(404, $this->statusOf($html));
        $copy->active_flg = true;
        $copy->setOption('validity_period_end', '2020-01-01 00:00:00')->save();
        $this->assertSame(404, $this->statusOf($css));
        $copy->setOption('validity_period_end', null)->save();
        $this->assertSame(200, $this->statusOf($css));

        // the copy deleted: written nowhere
        $copy->delete();
        $this->assertSame(404, $this->statusOf($css));
        $this->assertSame(404, $this->statusOf($html));
        // the first form deleted
        $key = $this->form->uuid;
        $this->form->delete();
        $this->assertNull(PublicForm::fileOfForm($key, $css->uuid));
    }

    /** a custom form no public form uses: its texts and images count for nothing */
    public function testAFormThatIsNotPublicCountsForNothing(): void
    {
        $custom_form = CustomForm::whereNotIn('id', PublicForm::query()->pluck('custom_form_id'))->firstOrFail();
        $file = $this->file(FileType::CUSTOM_VALUE_DOCUMENT);
        $column = $this->formColumn($custom_form, 'html');
        $column->options = ['html' => '<img src="' . $this->form->getUrl('files', $file->uuid) . '">'];
        $column->save();
        $image = $this->file(FileType::CUSTOM_FORM_COLUMN, ['custom_form_column_id' => $column->id]);
        $this->assertSame(404, $this->statusOf($file));
        $this->assertSame(404, $this->statusOf($image));

        // used by a public form now
        $another = $this->anotherForm();
        $another->custom_form_id = $custom_form->id;
        $another->save();
        $this->assertSame(200, $this->statusOf($file));
        $this->assertSame(200, $this->statusOf($image));
    }

    /** a column of the table with an item in the form (made when there is none) */
    protected function columnOfForm(CustomForm $form, CustomTable $table, ?CustomFormBlock $block = null): CustomColumn
    {
        $column = CustomColumn::where('custom_table_id', $table->id)->where('column_type', ColumnType::EDITOR)->first()
            ?? CustomColumn::where('custom_table_id', $table->id)->where('column_type', ColumnType::TEXT)->firstOrFail();
        $block_id = $block->id ?? CustomFormBlock::where('custom_form_id', $form->id)->where('form_block_type', FormBlockType::DEFAULT)->min('id');
        $item = CustomFormColumn::where('custom_form_block_id', $block_id)->where('form_column_type', FormColumnType::COLUMN)
            ->where('form_column_target_id', $column->id)->first();
        if (!isset($item)) {
            $item = new CustomFormColumn();
            $item->custom_form_block_id = $block_id;
            $item->form_column_type = FormColumnType::COLUMN;
            $item->form_column_target_id = $column->id;
            $item->order = 101;
            $item->save();
        }
        return $column;
    }

    /** the help and the default value of a column: written in the column, not in the item of the form */
    public function testAnAddressWrittenInAColumn(): void
    {
        $row = ['parent_type' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'parent_id' => 1];
        $form = $this->form->custom_form;
        $column = $this->columnOfForm($form, $form->custom_table);
        $files = [];
        foreach (['help', 'default', 'placeholder'] as $key) {
            $files[$key] = $this->file(FileType::CUSTOM_VALUE_DOCUMENT, $row);
            $this->assertSame(404, $this->statusOf($files[$key]), $key);
            $column->setOption($key, '<p><img src="' . $this->form->getUrl('files', $files[$key]->uuid) . '"></p>');
        }
        $column->save();
        System::clearCache();
        foreach ($files as $key => $file) {
            $this->assertSame(200, $this->statusOf($file), $key);
            $this->assertTrue($this->form->ownsFile($file), $key);
        }
        // the page has them, and the browser gets them
        $page = html_entity_decode(strval($this->get($this->form->getUrl())->assertOk()->getContent()));
        foreach (['help', 'default'] as $key) {
            $this->assertStringContainsString($this->form->getUrl('files', $files[$key]->uuid), $page, $key);
        }

        // a column of the same table with no item in the form
        CustomFormColumn::where('form_column_type', FormColumnType::COLUMN)->where('form_column_target_id', $column->id)->delete();
        $this->assertSame(404, $this->statusOf($files['help']));
    }

    /** the same for the columns of the child tables of the form */
    public function testAnAddressWrittenInAColumnOfAChildTable(): void
    {
        $child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $block = new CustomFormBlock();
        $block->custom_form_id = $this->form->custom_form_id;
        $block->form_block_type = FormBlockType::ONE_TO_MANY;
        $block->form_block_target_table_id = $child->id;
        $block->available = true;
        $block->save();
        $file = $this->file(FileType::CUSTOM_VALUE_DOCUMENT);
        $column = $this->columnOfForm($this->form->custom_form, $child, $block);
        $this->assertSame(404, $this->statusOf($file));
        $column->setOption('help', '<img src="' . $this->form->getUrl('files', $file->uuid) . '">')->save();
        $this->assertSame(200, $this->statusOf($file));
    }

    /** a column of another open form, with the key of this one */
    public function testAnAddressWrittenInAColumnOfAnotherForm(): void
    {
        $another = $this->anotherForm();
        $form = $another->custom_form;
        $file = $this->file(FileType::CUSTOM_VALUE_DOCUMENT);
        $column = $this->columnOfForm($form, $form->custom_table);
        CustomFormColumn::where('form_column_type', FormColumnType::COLUMN)->where('form_column_target_id', $column->id)
            ->whereNotIn('custom_form_block_id', CustomFormBlock::where('custom_form_id', $form->id)->pluck('id'))->delete();
        $column->setOption('help', '<img src="' . $this->form->getUrl('files', $file->uuid) . '">')->save();
        $this->assertFalse($this->form->ownsFile($file));
        $this->assertSame(200, $this->statusOf($file));
        // at the address that is written, not at another one
        $this->assertSame(404, $this->statusOf($file, $another));

        $another->active_flg = false;
        $another->save();
        $this->assertSame(404, $this->statusOf($file));
    }

    /** every text of the settings, and the help of an item (not of its column) */
    public function testEveryTextThatIsShown(): void
    {
        foreach (['confirm_text', 'complete_text', 'error_text', 'custom_css', 'custom_js'] as $key) {
            $file = $this->file(FileType::CUSTOM_VALUE_DOCUMENT);
            $this->assertSame(404, $this->statusOf($file), $key);
            $this->form->setOption($key, 'x <img src="' . $this->form->getUrl('files', $file->uuid) . '"> y')->save();
            $this->assertSame(200, $this->statusOf($file), $key);
            $this->form->setOption($key, null)->save();
            $this->assertSame(404, $this->statusOf($file), $key);
        }

        $file = $this->file(FileType::CUSTOM_VALUE_DOCUMENT);
        $form = $this->form->custom_form;
        $column = $this->columnOfForm($form, $form->custom_table);
        $item = CustomFormColumn::whereIn('custom_form_block_id', CustomFormBlock::where('custom_form_id', $form->id)->pluck('id'))
            ->where('form_column_type', FormColumnType::COLUMN)->where('form_column_target_id', $column->id)->firstOrFail();
        $item->options = array_merge((array) $item->options, ['help' => '<img src="' . $this->form->getUrl('files', $file->uuid) . '">']);
        $item->save();
        $this->assertSame(200, $this->statusOf($file));
    }

    /** an image item in the block of a child table */
    public function testAnImageInTheBlockOfAChildTable(): void
    {
        $block = new CustomFormBlock();
        $block->custom_form_id = $this->form->custom_form_id;
        $block->form_block_type = FormBlockType::ONE_TO_MANY;
        $block->form_block_target_table_id = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL)->id;
        $block->available = true;
        $block->save();
        $column = $this->formColumn($this->form->custom_form);
        $column->custom_form_block_id = $block->id;
        $column->save();
        $image = $this->file(FileType::CUSTOM_FORM_COLUMN, ['custom_form_column_id' => $column->id]);
        $this->assertTrue($this->form->ownsFile($image));
        $this->assertSame(200, $this->statusOf($image));
    }

    /** two public forms of one custom form: its items have the key of the first one on both pages */
    public function testTwoPublicFormsOfOneCustomForm(): void
    {
        $second = $this->anotherForm();
        $second->custom_form_id = $this->form->custom_form_id;
        $second->save();
        $file = $this->file(FileType::CUSTOM_VALUE_DOCUMENT);
        $column = $this->formColumn($this->form->custom_form, 'html');
        $column->form_column_target_id = 3; // an HTML item
        $column->options = ['html' => '<img src="' . $this->form->getUrl('files', $file->uuid) . '">'];
        $column->save();
        System::clearCache();

        $address = $this->form->getUrl('files', $file->uuid);
        foreach ([$this->form, $second] as $form) {
            $this->assertStringContainsString($address, html_entity_decode(strval($this->get($form->getUrl())->assertOk()->getContent())));
        }
        $this->get($address)->assertOk();
        // the form of the key in the address decides: closed, as before
        $this->form->active_flg = false;
        $this->form->save();
        $this->assertNull(PublicForm::fileOfForm($this->form->uuid, $file->uuid));
    }

    /** written in the form is not enough: the user who runs it must be able to read the file */
    public function testTheRightsOfTheUserOfTheFormCountToo(): void
    {
        $file = $this->file(FileType::CUSTOM_VALUE_DOCUMENT, ['parent_type' => TestDefine::TESTDATA_TABLE_NO_PERMISSION, 'parent_id' => 1]);
        $this->form->proxy_user_id = LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_USER2)->value('base_user_id');
        $this->form->setOption('complete_text', '<img src="' . $this->form->getUrl('files', $file->uuid) . '">');
        $this->form->save();
        $this->assertNotNull(PublicForm::fileOfForm($this->form->uuid, $file->uuid), 'it is written in the form');
        $response = $this->get($this->form->getUrl('files', $file->uuid));
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('', strval($response->getContent()));
    }

    /** a uuid that is not an address, and what a visitor sends, are not written in the form */
    public function testWhatIsNotAnAddressOfTheForm(): void
    {
        $file = $this->file(FileType::CUSTOM_VALUE_DOCUMENT);
        foreach (['%s', 'see %s', 'files?id=%s', 'file/%s', 'myfiles/%s', '/files/%s', 'tmpfiles/%s'] as $text) {
            $this->form->setOption('complete_text', sprintf($text, $file->uuid))->save();
            $this->assertSame(404, $this->statusOf($file), $text);
        }
        $this->form->setOption('complete_text', null)->save();

        $address = $this->form->getUrl('files', $file->uuid);
        $this->get($this->form->getUrl() . '?' . http_build_query(['value' => ['editor' => '<img src="' . $address . '">'], 'value_editor' => $address]));
        $this->assertSame(404, $this->get($address)->getStatusCode());
        $this->assertSame(404, $this->get($address . '?' . http_build_query(['value' => ['editor' => $address]]))->getStatusCode());
        $this->withSession(['_old_input' => ['value' => ['editor' => '<img src="' . $address . '">']]]);
        $this->assertSame(404, $this->get($address)->getStatusCode());
    }

    /** a uuid no file has: no form is searched; an image of the form itself: no other form either */
    public function testTheOtherFormsAreSearchedOnlyWhenNeeded(): void
    {
        $image = $this->file(FileType::CUSTOM_FORM_COLUMN, ['custom_form_column_id' => $this->formColumn($this->form->custom_form)->id]);
        $queries = [];
        \DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $this->assertNull(PublicForm::fileOfForm($this->form, make_uuid()));
        $this->assertSame([], preg_grep('/custom_form_columns|custom_form_blocks| like /', $queries));
        $this->assertNotNull(PublicForm::fileOfForm($this->form, $image->uuid));
        $this->assertSame([], preg_grep('/ like /', $queries));
    }

    /** every other file is as one that is not there, though the user of the form may read it */
    public function testTheOtherFilesAreNotGiven(): void
    {
        $row = ['parent_type' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'parent_id' => 1];
        $files = [
            'attachment' => $this->file(FileType::CUSTOM_VALUE_DOCUMENT, $row),
            'file column' => $this->file(FileType::CUSTOM_VALUE_COLUMN, $row),
            'of the table of the form' => $this->file(FileType::CUSTOM_VALUE_COLUMN, ['parent_type' => TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST, 'parent_id' => 1]),
            'not yet of a record' => $this->file(FileType::CUSTOM_VALUE_DOCUMENT),
            'avatar' => $this->file(FileType::AVATAR),
            'image of the system' => $this->file(FileType::SYSTEM),
            'logo of another form' => $this->file(FileType::PUBLIC_FORM),
            'without a type' => $this->file(''),
        ];
        if (defined(FileType::class . '::DOCUMENT_ISSUER')) {
            $files['stamp'] = $this->file(strval(constant(FileType::class . '::DOCUMENT_ISSUER')));
        }
        foreach ($files as $name => $file) {
            $this->assertSame(404, $this->statusOf($file), $name);
            $this->assertSame(404, $this->get($this->form->getUrl('files', $file->uuid . '.png'))->getStatusCode(), $name);
            $this->assertSame('', strval($this->get($this->form->getUrl('files', $file->uuid))->getContent()), $name);
        }
        // the same as one that is not there
        $this->get($this->form->getUrl('files', make_uuid()))->assertNotFound();
        // nothing else is possible at the address
        $this->assertContains($this->delete($this->form->getUrl('files', $files['avatar']->uuid))->getStatusCode(), [404, 405]);
        $this->assertDatabaseHas('files', ['uuid' => $files['avatar']->uuid]);
    }

    /** a form that is not open gives no file, as it shows no page */
    public function testAFormThatIsNotOpenGivesNoFile(): void
    {
        $logo = $this->file(FileType::PUBLIC_FORM);
        $this->form->setOption('header_logo', $logo->path)->save();
        $this->assertNotNull(PublicForm::fileOfForm($this->form->uuid, $logo->uuid));
        $this->assertNotNull(PublicForm::fileOfForm($this->form, $logo));
        $this->assertNotNull(PublicForm::fileOfForm($this->form->uuid, $logo->uuid . '.png'));
        foreach ([null, '', make_uuid(), 'x'] as $key) {
            $this->assertNull(PublicForm::fileOfForm($key, $logo->uuid));
            $this->assertNull(PublicForm::fileOfForm($this->form, $key));
        }

        $this->form->setOption('validity_period_end', '2020-01-01 00:00:00')->save();
        $this->assertNull(PublicForm::fileOfForm($this->form->uuid, $logo->uuid));
        $this->form->setOption('validity_period_end', null)->save();
        $this->form->active_flg = false;
        $this->form->save();
        $this->assertNull(PublicForm::fileOfForm($this->form->uuid, $logo->uuid));
        // the texts of a copied form may have the key of the first one: it answers as long as it is open
        $this->assertNotSame('image/png', $this->get($this->form->getUrl('files', $logo->uuid))->headers->get('Content-Type'));
    }

    /** refused: a line for the administrators, with the key of the form and not the whole uuid */
    public function testARefusedFileIsLogged(): void
    {
        $lines = [];
        \Log::listen(function ($message) use (&$lines) {
            $lines[] = $message->message;
        });
        $file = $this->file(FileType::CUSTOM_VALUE_DOCUMENT);
        $this->assertSame(404, $this->statusOf($file));
        $line = implode("\n", preg_grep('/not of the form/', $lines) ?: []);
        $this->assertStringContainsString(strval($this->form->uuid), $line);
        $this->assertStringContainsString(substr(strval($file->uuid), 0, 8), $line);
        $this->assertStringNotContainsString(strval($file->uuid), $line);
        // not one line for each request
        for ($i = 0; $i < 30; $i++) {
            PublicForm::fileOfForm($this->form, $file);
        }
        $this->assertLessThanOrEqual(10, count(preg_grep('/not of the form/', $lines) ?: []));
        // a uuid no file has: no line
        $lines = [];
        PublicForm::fileOfForm($this->form, make_uuid());
        $this->assertSame([], preg_grep('/not of the form/', $lines));
    }

    /** every image a page of the form has: read as the browser reads it */
    public function testTheImagesOfThePagesAreShown(): void
    {
        $logo = $this->file(FileType::PUBLIC_FORM);
        $image = $this->file(FileType::CUSTOM_FORM_COLUMN, ['custom_form_column_id' => $this->formColumn($this->form->custom_form)->id]);
        $html = $this->file(FileType::CUSTOM_VALUE_DOCUMENT);
        $column = $this->formColumn($this->form->custom_form, 'html');
        $column->form_column_target_id = 3; // an HTML item
        $column->options = ['html' => '<p><img src="' . $this->form->getUrl('files', $html->uuid) . '"></p>'];
        $column->save();
        $this->form->setOption('header_logo', $logo->path)->setOption('use_header', '1')->setOption('use_confirm', '1')->save();
        System::clearCache();

        $page = html_entity_decode(strval($this->get($this->form->getUrl())->assertOk()->getContent()));
        preg_match_all('~src="([^"]*/files/([0-9a-f-]{36}))"~', $page, $found);
        $this->assertEqualsCanonicalizing([$logo->uuid, $image->uuid, $html->uuid], array_values(array_unique($found[2])));
        foreach ($found[1] as $url) {
            $this->assertSame('image/png', $this->get($url)->assertOk()->headers->get('Content-Type'));
        }

        // the preview, for the editor: from the admin pages, also when the form is switched off
        $this->form->active_flg = false;
        $this->form->save();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $page = html_entity_decode(strval($this->post(admin_url('formpublic/' . TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST . "/{$this->form->id}/preview"), [
            'custom_form_id' => $this->form->custom_form_id,
            'public_form_view_name' => 'preview',
            'basic_setting' => ['validity_period_start' => null],
            'design_setting' => ['use_header' => '1'],
        ])->assertOk()->getContent()));
        $this->assertStringContainsString('src="' . admin_url('files/' . $image->uuid) . '"', $page);
        $this->get(admin_url('files/' . $image->uuid))->assertOk();
    }

    /** the preview of the settings: the images at the address of the admin pages */
    public function testThePreviewHasTheAddressesOfTheAdminPages(): void
    {
        $logo = $this->file(FileType::PUBLIC_FORM);
        $this->assertSame($this->form->getUrl('files', $logo->uuid), ExmentFile::getUrl($logo, $this->form->fileUrlOptions()));
        $this->form->isPreview = true;
        $this->assertSame(admin_url('files/' . $logo->uuid), ExmentFile::getUrl($logo, $this->form->fileUrlOptions()));
    }
}
