<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\PublicForm;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Two pictures put in an editor together: the two uploads write the session at the same time, and the
 * session keeps one of them only. Both are saved.
 */
class EditorPicturesTogetherTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** @var array<int, string> */
    protected $names = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Storage::fake(strval(config('admin.upload.disk')));
    }

    protected function tearDown(): void
    {
        foreach ($this->names as $name) {
            Storage::disk(Define::DISKNAME_TEMP_UPLOAD)->delete($name);
        }
        Storage::forgetDisk(strval(config('admin.upload.disk')));
        System::clearCache();
        parent::tearDown();
    }

    protected function table(): CustomTable
    {
        /** @var CustomTable $table */
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        return $table;
    }

    /** the next requests are of a browser with this session */
    protected function browser(string $letter): void
    {
        $this->flushSession();
        $this->withCookie(strval(config('session.cookie')), str_repeat($letter, 40));
    }

    protected function upload(string $address, string $name): string
    {
        $answer = $this->post($address, [
            'file' => UploadedFile::fake()->createWithContent($name, strval(base64_decode(static::PNG))),
        ])->assertOk();
        $location = strval(array_get(json_decode(strval($answer->getContent()), true), 'location'));
        $this->names[] = basename($location);
        return $location;
    }

    /**
     * Two uploads that both read the session before the other one wrote it.
     *
     * @return array{0: string, 1: string}
     */
    protected function uploadTogether(string $address): array
    {
        $first = $this->upload($address, 'first.png');
        session()->forget(basename($first));
        session()->save();
        $second = $this->upload($address, 'second.png');
        $this->assertFalse(session()->has(basename($first)), 'the session lost it');
        $this->assertTrue(session()->has(basename($second)));
        return [$first, $second];
    }

    /**
     * @param array<int, string> $locations
     */
    protected function html(array $locations): string
    {
        return implode('', array_map(function ($location) {
            return '<p><img src="' . $location . '"></p>';
        }, $locations));
    }

    /**
     * @param array<int, string> $locations
     */
    protected function saveRecord(array $locations): CustomValue
    {
        $record = $this->table()->getValueModel();
        $record->setValue(['text' => 'together', 'editor' => $this->html($locations)]);
        $record->saved_notify(false);
        $record->save();
        return $record;
    }

    protected function assertSaved(CustomValue $record): void
    {
        $html = strval(array_get($record->refresh()->value, 'editor'));
        $this->assertStringNotContainsString('tmpfiles', $html);
        $this->assertSame(2, ExmentFile::where('parent_type', $this->table()->table_name)->where('parent_id', $record->id)->count());
        // the names are kept with the attachments
        $names = $record->getDocuments()->map(function ($document) {
            return strval(array_get($document->value, 'document_name'));
        })->sort()->values()->all();
        $this->assertSame(['first.png', 'second.png'], $names);
    }

    public function testBothAreSavedInARecord(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->browser('a');
        $this->assertSaved($this->saveRecord($this->uploadTogether(admin_url('tmpimages'))));
    }

    public function testBothAreSavedByAPublicForm(): void
    {
        $custom_form = CustomForm::getDefault($this->table());
        $form = PublicForm::where('custom_form_id', $custom_form->id)->first();
        if (!$form instanceof PublicForm) {
            $this->fail('no public form in the test data');
        }
        $form->setOption('use_recaptcha', '0');
        $form->setOption('use_confirm', '0');
        $form->save();
        System::clearCache();

        $this->browser('a');
        $locations = $this->uploadTogether($form->getUrl('tmpimages'));
        foreach ($locations as $location) {
            $this->get($location)->assertOk();
        }
        preg_match_all('/<input[^>]*type="hidden"[^>]*>/', strval($this->get($form->getUrl())->assertOk()->getContent()), $inputs);
        $data = [];
        foreach ($inputs[0] as $input) {
            if (preg_match('/name="([^"]+)"/', $input, $name) && strpos($name[1], 'value[') !== 0) {
                preg_match('/value="([^"]*)"/', $input, $value);
                $data[html_entity_decode($name[1])] = html_entity_decode($value[1] ?? '');
            }
        }
        $data['value'] = ['text' => 'together', 'editor' => $this->html($locations)];
        $before = $this->table()->getValueModel()->withoutGlobalScopes()->max('id');
        $this->post($form->getUrl('create'), $data)->assertOk();
        $record = $this->table()->getValueModel()->withoutGlobalScopes()->where('id', '>', $before)->orderByDesc('id')->first();
        $this->assertInstanceOf(CustomValue::class, $record);
        $this->assertSaved($record);
    }

    public function testThePictureOfAnotherSessionIsRefused(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->browser('a');
        $locations = $this->uploadTogether(admin_url('tmpimages'));
        $this->browser('b');
        $this->get(admin_url('tmpfiles/' . make_uuid()));
        $this->assertSame(str_repeat('b', 40), session()->getId());
        foreach ($locations as $location) {
            try {
                $this->saveRecord([$location]);
                $this->fail('a picture of another session was saved');
            } catch (ValidationException $e) {
                $this->assertSame(exmtrans('common.message.editor_image_expired'), array_get($e->errors(), 'editor.0'));
            }
        }
    }

    /** the cache was cleared, or a day is over: as before, the session decides */
    public function testWithoutTheCache(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->browser('a');
        [$first, $second] = $this->uploadTogether(admin_url('tmpimages'));
        foreach ([$first, $second] as $location) {
            \Cache::forget('exment_temp_file:' . hash('sha256', str_repeat('a', 40) . '|' . basename($location)));
        }
        $this->assertStringNotContainsString('tmpfiles', strval(array_get($this->saveRecord([$second])->refresh()->value, 'editor')));
        $this->expectException(ValidationException::class);
        $this->saveRecord([$first]);
    }

    public function testTheMarkIsKeptADay(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->browser('a');
        [$first] = $this->uploadTogether(admin_url('tmpimages'));
        \Carbon\Carbon::setTestNow(now()->addHours(23));
        try {
            $this->assertSame('first.png', \Exceedone\Exment\Controllers\FileController::tempFileName(basename($first)));
            \Carbon\Carbon::setTestNow(now()->addHours(2));
            $this->assertNull(\Exceedone\Exment\Controllers\FileController::tempFileName(basename($first)));
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }
}
