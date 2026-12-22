<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\FileController;
use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\SignedUrlStorage;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Storage;

/**
 * The avatar of a user on a storage that signs urls (S3): the picture itself is sent and kept by the
 * browser a day, as from a local disk (the redirect was kept ten minutes). Who may see it is decided as before.
 */
class AvatarOfCloudStorageTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** @var string */
    protected $root = '';

    /** @var SignedUrlStorage */
    protected $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'exment_signed_' . bin2hex(random_bytes(6));
        $this->storage = new SignedUrlStorage($this->root);
        Storage::set(strval(config('admin.upload.disk')), $this->storage->disk());
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
    }

    protected function tearDown(): void
    {
        Storage::forgetDisk(strval(config('admin.upload.disk')));
        \File::deleteDirectory($this->root);
        System::clearCache();
        parent::tearDown();
    }

    protected function putFile(string $fileType, string $dir, string $name, ?string $content = null): ExmentFile
    {
        $file = ExmentFile::storeAs($fileType, $content ?? strval(base64_decode(static::PNG)), $dir, $name);
        $this->storage->asked = [];
        return $file;
    }

    public function testThePictureIsSentAndKeptADay(): void
    {
        $avatar = $this->putFile(FileType::AVATAR, 'avatar', 'me.png');
        $sent = $this->get(admin_url("files/{$avatar->uuid}"))->assertOk();

        $this->assertSame(base64_decode(static::PNG), $sent->getContent());
        $this->assertSame('image/png', $sent->headers->get('Content-Type'));
        $this->assertSame("attachment; filename*=UTF-8''me.png", $sent->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $sent->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('max-age=' . FileController::AVATAR_CACHE_SECONDS, strval($sent->headers->get('Cache-Control')));
        $this->assertStringContainsString('private', strval($sent->headers->get('Cache-Control')));
        $this->assertSame([], $this->storage->signed, 'no signed url is given out');
        $this->assertSame(['type', 'size', 'read'], $this->storage->asked);

        // the next day: not changed, the picture is not read
        $this->storage->asked = [];
        $this->get(admin_url("files/{$avatar->uuid}"), ['If-None-Match' => strval($sent->headers->get('ETag'))])->assertStatus(304);
        $this->assertSame([], $this->storage->asked);

        // in a page: the type is known from the name
        $this->get(admin_url("files/{$avatar->uuid}"), ['Sec-Fetch-Dest' => 'image'])->assertOk();
        $this->assertSame(['size', 'read'], $this->storage->asked);
    }

    public function testALargePictureIsRedirectedAsBefore(): void
    {
        $avatar = $this->putFile(FileType::AVATAR, 'avatar', 'me.png', str_repeat('x', FileController::AVATAR_SEND_MAX_BYTES + 1));
        $this->storage->types[$avatar->path] = 'image/png';
        $answer = $this->get(admin_url("files/{$avatar->uuid}"))->assertRedirect();
        $this->assertStringContainsString('max-age=' . FileController::redirectCacheSeconds(), strval($answer->headers->get('Cache-Control')));
        $this->assertNotContains('read', $this->storage->asked);
    }

    /** the picture saved again in the personal settings, or deleted there: another address, or none; the old one is 404 here */
    public function testAChangedOrDeletedPicture(): void
    {
        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $old = $this->putFile(FileType::AVATAR, 'avatar', 'me.png');
        $user->avatar = $old->path;
        $user->save();
        $address = $user->display_avatar;
        $this->assertStringEndsWith('files/' . $old->uuid, $address);
        $etag = strval($this->get($address)->assertOk()->headers->get('ETag'));

        $new = $this->putFile(FileType::AVATAR, 'avatar', 'me.png');
        $user->avatar = $new->path;
        $user->save();
        $this->assertNotSame($address, $user->display_avatar);
        $this->get($user->display_avatar)->assertOk();

        $this->be($user);
        $this->put(admin_url('auth/setting/filedelete'), ['delete_flg' => 'avatar']);
        $user = LoginUser::query()->where('id', $user->id)->firstOrFail();
        $this->assertNull($user->avatar);
        $this->assertStringNotContainsString('files/', $user->display_avatar, 'the initials');
        $this->get(admin_url("files/{$new->uuid}"), ['If-None-Match' => $etag])->assertNotFound();
    }

    /**
     * The same browser: the next person who signs in sees the avatars as any user, and nobody gets
     * an address that works without a sign-in. The copy is of this browser only (private).
     */
    public function testAnotherPersonOnTheSameBrowser(): void
    {
        $avatar = $this->putFile(FileType::AVATAR, 'avatar', 'me.png');
        $file = $this->putFile(FileType::CUSTOM_VALUE_DOCUMENT, 'documents', 'a.png');
        $sent = $this->get(admin_url("files/{$avatar->uuid}"))->assertOk();
        $this->assertTrue($sent->baseResponse->headers->hasCacheControlDirective('private'));
        $this->assertFalse($sent->baseResponse->headers->hasCacheControlDirective('public'));
        $this->assertNull($sent->headers->get('Location'));

        auth()->guard('admin')->logout();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2));
        $this->get(admin_url("files/{$avatar->uuid}"))->assertOk();
        // another file is not kept longer than before
        $this->assertStringContainsString('max-age=' . FileController::redirectCacheSeconds(), strval($this->get(admin_url("files/{$file->uuid}"))->headers->get('Cache-Control')));
        $this->assertLessThanOrEqual(600, FileController::redirectCacheSeconds());
    }

    /** an account switched off: its user is refused at once; the others still see its avatar */
    public function testAnAccountSwitchedOff(): void
    {
        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $avatar = $this->putFile(FileType::AVATAR, 'avatar', 'me.png');
        $user->avatar = $avatar->path;
        $user->save();
        $etag = strval($this->get(admin_url("files/{$avatar->uuid}"))->assertOk()->headers->get('ETag'));

        \Exceedone\Exment\Services\AccountSuspensions::suspend($user, 'test');
        System::clearRequestSession();
        $this->be(LoginUser::query()->where('id', $user->id)->firstOrFail());
        $refused = $this->get(admin_url("files/{$avatar->uuid}"), ['If-None-Match' => $etag, 'X-Requested-With' => 'XMLHttpRequest']);
        $this->assertNotContains($refused->getStatusCode(), [200, 304]);

        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2));
        $this->get(admin_url("files/{$avatar->uuid}"))->assertOk();
    }

    /** signed out: refused, also with the ETag */
    public function testSignedOutIsRefused(): void
    {
        $avatar = $this->putFile(FileType::AVATAR, 'avatar', 'me.png');
        $etag = strval($this->get(admin_url("files/{$avatar->uuid}"))->assertOk()->headers->get('ETag'));
        auth()->guard('admin')->logout();
        $this->storage->asked = [];

        foreach ([[], ['If-None-Match' => $etag]] as $headers) {
            $answer = $this->get(admin_url("files/{$avatar->uuid}"), $headers);
            $this->assertNotSame(200, $answer->getStatusCode());
            $this->assertNotSame(304, $answer->getStatusCode());
        }
        $this->assertSame([], $this->storage->asked);
    }

    /** what may have a script in it (svg, html) is never sent from the address of the site */
    public function testAnotherTypeIsRedirectedAsBefore(): void
    {
        foreach (['image/svg+xml', 'text/html'] as $i => $type) {
            $avatar = $this->putFile(FileType::AVATAR, 'avatar', "me{$i}.png", '<svg/>');
            $this->storage->types[$avatar->path] = $type;
            $answer = $this->get(admin_url("files/{$avatar->uuid}"))->assertRedirect();
            $this->assertStringContainsString('max-age=' . FileController::redirectCacheSeconds(), strval($answer->headers->get('Cache-Control')));
            $this->assertStringStartsWith('attachment;', strval(array_get($this->storage->signed, $i . '.ResponseContentDisposition')));
        }
        $this->assertNotContains('read', $this->storage->asked);
    }

    public function testAnAvatarThatIsNotThereIs404(): void
    {
        $avatar = $this->putFile(FileType::AVATAR, 'avatar', 'me.png');
        unlink($this->root . '/' . $avatar->path);
        $this->get(admin_url("files/{$avatar->uuid}"))->assertNotFound();
    }

    /** the other files, and an avatar column of a record, are redirected as before */
    public function testTheOtherFilesAreRedirectedAsBefore(): void
    {
        $file = $this->putFile(FileType::CUSTOM_VALUE_DOCUMENT, 'documents', 'a.png');
        $answer = $this->get(admin_url("files/{$file->uuid}"))->assertRedirect();
        $this->assertStringContainsString('max-age=' . FileController::redirectCacheSeconds(), strval($answer->headers->get('Cache-Control')));
        $this->assertNull($answer->headers->get('ETag'));
        $this->assertNotContains('read', $this->storage->asked);
    }
}
