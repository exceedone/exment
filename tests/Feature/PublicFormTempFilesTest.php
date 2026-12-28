<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\PublicForm;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * A picture a visitor puts in the editor of a public form: seen by that visitor until the form is
 * sent, and by nobody else.
 */
class PublicFormTempFilesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** @var PublicForm */
    protected $form;

    /** @var array<int, string> */
    protected $names = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $custom_form = CustomForm::getDefault(CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST));
        $form = PublicForm::where('custom_form_id', $custom_form->id)->first();
        if (!$form instanceof PublicForm) {
            $this->fail('no public form in the test data');
        }
        $form->setOption('use_recaptcha', '0');
        $form->setOption('use_confirm', '1');
        $form->save();
        $this->form = $form;
        System::clearCache();
    }

    protected function tearDown(): void
    {
        foreach ($this->names as $name) {
            Storage::disk(Define::DISKNAME_TEMP_UPLOAD)->delete($name);
        }
        System::clearCache();
        parent::tearDown();
    }

    /** the next requests are of a browser with this session */
    protected function browser(string $letter): void
    {
        $this->flushSession();
        $this->withCookie(strval(config('session.cookie')), str_repeat($letter, 40));
    }

    /** a picture put in the editor: its address */
    protected function putPicture(string $base): string
    {
        $answer = $this->post(rtrim($base, '/') . '/tmpimages', [
            'file' => UploadedFile::fake()->createWithContent('a.png', strval(base64_decode(static::PNG))),
        ])->assertOk();
        $location = strval(array_get(json_decode(strval($answer->getContent()), true), 'location'));
        $this->names[] = basename($location);
        return $location;
    }

    public function testTheVisitorSeesItThroughTheWholeForm(): void
    {
        $this->browser('a');
        $location = $this->putInForm();
        $this->get($location)->assertOk();

        preg_match_all('/<input[^>]*type="hidden"[^>]*>/', strval($this->get($this->form->getUrl())->assertOk()->getContent()), $inputs);
        $data = [];
        foreach ($inputs[0] as $input) {
            if (preg_match('/name="([^"]+)"/', $input, $name) && strpos($name[1], 'value[') !== 0) {
                preg_match('/value="([^"]*)"/', $input, $value);
                $data[html_entity_decode($name[1])] = html_entity_decode($value[1] ?? '');
            }
        }
        $data['value'] = ['text' => 'a', 'editor' => '<p><img src="' . $location . '"></p>'];

        // an input error
        $wrong = $data;
        $wrong['value']['email'] = 'not an address';
        $this->post($this->form->getUrl('confirm'), $wrong)->assertRedirect();
        $this->get($location)->assertOk();
        // the confirmation page has it
        $page = html_entity_decode(strval($this->post($this->form->getUrl('confirm'), $data)->assertOk()->getContent()));
        $this->assertStringContainsString($location, $page);
        $this->get($location)->assertOk();
        // back to the form
        $this->post($this->form->getUrl(), [])->assertRedirect();
        $this->assertStringContainsString($location, html_entity_decode(strval($this->get($this->form->getUrl())->assertOk()->getContent())));
        $this->get($location)->assertOk();
    }

    public function testNobodyElseSeesIt(): void
    {
        $this->browser('a');
        $location = $this->putInForm();
        $missing = $this->form->getUrl('tmpfiles', make_uuid());

        $this->browser('b');
        $refused = $this->get($location);
        $this->assertSame(404, $refused->getStatusCode());
        $this->assertTrue(Storage::disk(Define::DISKNAME_TEMP_UPLOAD)->exists(basename($location)), 'it is there');
        // the same as one that is not there
        $this->assertSame(404, $this->get($missing)->getStatusCode());
        $this->get($this->form->getUrl('tmpfiles', '_token'))->assertNotFound();
        $this->get($this->form->getUrl('tmpfiles', '.gitignore'))->assertNotFound();

        // the first visitor still does
        $this->browser('a');
        $this->get($location)->assertOk();
    }

    /** the headers for a browser and a proxy */
    public function testNobodyKeepsACopy(): void
    {
        $this->browser('a');
        $answer = $this->get($this->putInForm())->assertOk();
        $cache = strval($answer->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $cache);
        $this->assertStringContainsString('private', $cache);
        $this->assertStringNotContainsString('public', $cache);
        $this->assertNull($answer->headers->get('Last-Modified'));
        $this->assertNull($answer->headers->get('ETag'));
    }

    /** two pictures at the same time, or two tabs: the session written last has not the uuid of the other */
    public function testAPictureTheSessionLostIsStillOfItsVisitor(): void
    {
        $this->browser('a');
        $location = $this->putInForm();
        session()->forget(basename($location));
        session()->save();
        $this->assertFalse(session()->has(basename($location)));
        $this->browser('a');
        $this->get($location)->assertOk();
        $this->browser('b');
        $this->assertSame(404, $this->get($location)->getStatusCode());
        // without the cache: the session alone
        $this->browser('a');
        $second = $this->putInForm();
        \Cache::forget('exment_temp_file:' . hash('sha256', str_repeat('a', 40) . '|' . basename($second)));
        $this->get($second)->assertOk();
    }

    /** the editor of a record of a signed-in user has another address: nothing changes there */
    public function testTheEditorOfARecordIsAsBefore(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->browser('a');
        $location = $this->putPicture(admin_url(''));
        $this->assertStringStartsWith(admin_url('tmpfiles') . '/', $location);
        $this->get($location)->assertOk();
        // a login makes a new session id
        $this->browser('b');
        $this->get($location)->assertOk();
    }

    protected function putInForm(): string
    {
        $location = $this->putPicture($this->form->getUrl());
        $this->assertStringStartsWith($this->form->getUrl('tmpfiles') . '/', $location);
        return $location;
    }
}
