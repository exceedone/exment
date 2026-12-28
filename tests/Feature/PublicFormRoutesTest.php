<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\PublicForm;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Site\AreaMap;
use Exceedone\Exment\Services\Site\PublicFormPaths;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/**
 * ISS03105: the public forms under the public prefix (the public layer ①). The old place
 * (/publicform/{key}) answers as before whatever the feature is; the new one (/forms/{key},
 * /<public>/forms/{key}) only while the feature "public_site" is used, and then the URLs shown
 * are the new ones. A visit stays on the place it came to.
 */
class PublicFormRoutesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<string, mixed> */
    protected array $configBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->configBefore = [
            'exment.public_route_prefix' => config('exment.public_route_prefix'),
            'exment.publicform_route_prefix' => config('exment.publicform_route_prefix'),
            'exment.features_locked' => config('exment.features_locked'),
        ];
        config(['exment.features_locked' => '']);
    }

    protected function tearDown(): void
    {
        $this->turn(false);
        config($this->configBefore);
        System::clearCache();
        parent::tearDown();
    }

    protected function turn(bool $on): void
    {
        Features::save([Features::PUBLIC_SITE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    /**
     * Out of a request (the place of the last request of the test is not asked).
     */
    protected function outOfARequest(): void
    {
        $this->app->instance('request', Request::create('/'));
    }

    protected function publicForm(): PublicForm
    {
        $form = CustomForm::getDefault(CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT));

        return PublicForm::query()
            ->where('custom_form_id', $form->id)
            ->where('active_flg', 1)
            ->orderBy('id')
            ->firstOrFail();
    }

    // the places ------------------------------------------------------------------------

    public function testThePlacesFollowThePrefixes(): void
    {
        config(['exment.public_route_prefix' => '', 'exment.publicform_route_prefix' => 'publicform']);
        $this->assertSame('publicform', PublicFormPaths::legacyBase());
        $this->assertSame('forms', PublicFormPaths::publicBase());
        $this->assertTrue(PublicFormPaths::hasPublicBase());
        $this->assertSame(['forms', 'publicform'], PublicFormPaths::bases());

        config(['exment.public_route_prefix' => 'p']);
        $this->assertSame('p/forms', PublicFormPaths::publicBase());
        $this->assertSame('abc', PublicFormPaths::keyOfPath('p/forms/abc/confirm'));
        $this->assertSame('abc', PublicFormPaths::keyOfPath('publicform/abc'));
        $this->assertNull(PublicFormPaths::keyOfPath('forms/abc'));
        $this->assertNull(PublicFormPaths::keyOfPath('p/forms'));
        $this->assertNull(PublicFormPaths::keyOfPath('publicformapi/abc'));
        // as the routes, the case of the letters counts
        $this->assertNull(PublicFormPaths::keyOfPath('P/Forms/abc'));
        $this->assertSame(AreaMap::PUBLIC, AreaMap::areaOfPath('p/forms/{form_key}'));
        $this->assertSame(AreaMap::PUBLIC, AreaMap::areaOfPath('publicform/{form_key}'));

        // a site that set its own word keeps it, under the public prefix
        config(['exment.publicform_route_prefix' => 'entry']);
        $this->assertSame('p/entry', PublicFormPaths::publicBase());
        config(['exment.public_route_prefix' => '']);
        $this->assertSame('entry', PublicFormPaths::publicBase());
        $this->assertFalse(PublicFormPaths::hasPublicBase());
        $this->assertSame(['entry'], PublicFormPaths::bases());
    }

    public function testBothPlacesAreRegisteredAndTheNewOneAsksTheFeature(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes());
        $legacy = $routes->first(function ($route) {
            return $route->uri() === 'publicform/{form_key}' && in_array('GET', $route->methods(), true);
        });
        $new = $routes->first(function ($route) {
            return $route->uri() === 'forms/{form_key}' && in_array('GET', $route->methods(), true);
        });
        $this->assertNotNull($legacy);
        $this->assertNotNull($new);
        $this->assertNotContains('admin.feature:' . Features::PUBLIC_SITE, $legacy->middleware());
        $this->assertSame('admin.feature:' . Features::PUBLIC_SITE, $new->middleware()[0]);
        $this->assertSame($legacy->getActionName(), $new->getActionName());
        // the embed script and the sending are at both places
        foreach (['embed.js', 'confirm', 'create', 'files/{uuid}', 'tmpimages', 'tmpfiles/{uuid}'] as $path) {
            $this->assertTrue($routes->contains(function ($route) use ($path) {
                return $route->uri() === 'forms/{form_key}/' . $path;
            }), $path);
        }
    }

    // off: as before ------------------------------------------------------------------------

    public function testOffTheNewPlaceIsNotFoundAndTheUrlsAreTheOldOnes(): void
    {
        $this->turn(false);
        $publicForm = $this->publicForm();
        $this->outOfARequest();
        $this->assertSame(asset('publicform/' . $publicForm->uuid), $publicForm->getUrl());

        $this->get(asset('publicform/' . $publicForm->uuid))->assertOk();
        $this->get(asset('forms/' . $publicForm->uuid))
            ->assertNotFound()
            ->assertHeader(Features::DENIED_HEADER, Features::PUBLIC_SITE);
        $this->post(asset('forms/' . $publicForm->uuid . '/confirm'))->assertNotFound();
        $this->get(asset('forms/' . $publicForm->uuid . '/embed.js'))->assertNotFound();
    }

    // on ------------------------------------------------------------------------------------

    public function testOnTheUrlsAreTheNewOnesAndBothPlacesAnswer(): void
    {
        $this->turn(true);
        $publicForm = $this->publicForm();
        $this->outOfARequest();
        $new = asset('forms/' . $publicForm->uuid);
        $old = asset('publicform/' . $publicForm->uuid);
        $this->assertSame($new, $publicForm->getUrl());
        $this->assertSame($new . '/confirm', $publicForm->getUrl('confirm'));

        // where the form sends to (PublicFormController::getInputContent)
        $uri = boolval($publicForm->getOption('use_confirm')) ? 'confirm' : 'create';

        // the page at the new place sends to the new place
        $html = strval($this->get($new)->assertOk()->getContent());
        $this->assertStringContainsString($new . '/' . $uri, $html);
        $this->assertStringNotContainsString($old . '/' . $uri, $html);

        // the page at the old place (a link in a mail, a form in another web site) stays there
        $html = strval($this->get($old)->assertOk()->getContent());
        $this->assertStringContainsString($old . '/' . $uri, $html);
        $this->assertStringNotContainsString($new . '/' . $uri, $html);

        $this->get($new . '/embed.js')->assertOk();
        $this->get($old . '/embed.js')->assertOk();
    }

    public function testOnTheWayBackFromTheConfirmPageStaysAtTheNewPlace(): void
    {
        $this->turn(true);
        $publicForm = $this->publicForm();
        $new = asset('forms/' . $publicForm->uuid);

        $this->withSession([Define::SYSTEM_KEY_SESSION_PUBLIC_FORM_INPUT => ['value' => ['text' => 'iss03105 text']]])
            ->post($new)
            ->assertRedirect($new)
            ->assertSessionHasInput('value.text', 'iss03105 text');

        // a confirm URL opened by GET goes back to the form, at the same place
        $this->get($new . '/confirm')->assertRedirect($new);
        $old = asset('publicform/' . $publicForm->uuid);
        $this->get($old . '/confirm')->assertRedirect($old);
    }

    /** the files of a form at both places, whichever of the two addresses is written in it */
    public function testTheFilesOfTheFormAtBothPlaces(): void
    {
        $this->turn(true);
        Storage::fake(strval(config('admin.upload.disk')));
        $publicForm = $this->publicForm();
        $png = strval(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $make = function () use ($png): ExmentFile {
            return ExmentFile::storeAs(FileType::PUBLIC_FORM, $png, 'test', 'a.png');
        };
        $places = [asset('forms/' . $publicForm->uuid), asset('publicform/' . $publicForm->uuid)];
        [$logo, $writtenNew, $writtenOld, $other] = [$make(), $make(), $make(), $make()];
        $publicForm->setOption('header_logo', $logo->path);
        $publicForm->setOption('custom_css', "a { background: url({$places[0]}/files/{$writtenNew->uuid}) } b { background: url({$places[1]}/files/{$writtenOld->uuid}) }");
        $publicForm->save();
        System::clearCache();
        foreach ($places as $place) {
            foreach ([$logo, $writtenNew, $writtenOld] as $file) {
                $this->get($place . '/files/' . $file->uuid)->assertOk();
            }
            $this->get($place . '/files/' . $other->uuid)->assertNotFound();
        }

        // a picture put in the editor at the new place: at that place, for its visitor
        $this->flushSession();
        $answer = $this->post($places[0] . '/tmpimages', ['file' => UploadedFile::fake()->createWithContent('a.png', $png)])->assertOk();
        $location = strval(array_get(json_decode(strval($answer->getContent()), true), 'location'));
        $this->assertStringStartsWith($places[0] . '/tmpfiles/', $location);
        $this->get($location)->assertOk();
        $this->flushSession();
        $this->withCookie(strval(config('session.cookie')), str_repeat('b', 40));
        $this->get($location)->assertNotFound();
        Storage::disk(Define::DISKNAME_TEMP_UPLOAD)->delete(basename($location));
        Storage::forgetDisk(strval(config('admin.upload.disk')));
    }
}
