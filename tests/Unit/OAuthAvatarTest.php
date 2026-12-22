<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Auth\ProviderAvatar;
use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Model\File;
use Exceedone\Exment\Model\LoginSetting;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\Login\LoginService;
use Exceedone\Exment\Services\Login\OAuth\OAuthService;
use Exceedone\Exment\Services\Login\OAuth\OAuthUser;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestTrait;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Storage;
use Laravel\Socialite\Two\User as SocialiteUser;
use Psr\Http\Message\StreamInterface;

/**
 * The avatar of a user who signs in with OAuth (ISS02869): from a provider that reads it
 * itself (Auth\ProviderAvatar, as a program file for microsoft/graph), or from the avatar
 * URL of the profile, fetched only from an address Exment may reach.
 */
class OAuthAvatarTest extends UnitTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    /** a 1x1 PNG */
    protected const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** @var mixed the requests the mock client got (Guzzle's history) */
    protected $history = [];

    /** @var mixed the token a provider was asked with */
    protected $askedToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Storage::fake(config('admin.upload.disk', 'admin'));
        LoginService::$avatarHttpClient = null;
        $this->history = [];
    }

    protected function tearDown(): void
    {
        LoginService::$avatarHttpClient = null;
        parent::tearDown();
    }

    /**
     * A new user signing in with OAuth (made at the login: sso_jit), with an avatar URL or none.
     */
    /**
     * @param array<string, string> $options more options of the login setting
     */
    protected function oauthUser(?string $avatar, string $code, array $options = []): OAuthUser
    {
        LoginSetting::create([
            'login_view_name' => 'avatar test',
            'login_type' => 'oauth',
            'active_flg' => 1,
            'options' => array_merge(['oauth_provider_type' => 'google', 'mapping_user_column' => 'email', 'sso_jit' => '1', 'update_user_info' => '1'], $options),
        ]);
        $provider_user = (new SocialiteUser())->map(['id' => $code, 'name' => 'avatar ' . $code, 'email' => $code . '@avatar.foobar.test', 'avatar' => $avatar]);
        $provider_user->setToken('token-' . $code);
        return OAuthUser::with('google', $provider_user, true);
    }

    /**
     * @return array<int, mixed>
     */
    protected function requests(): array
    {
        return is_array($this->history) ? array_values($this->history) : [];
    }

    protected function mockClient(Response ...$responses): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler(array_values($responses)));
        $stack->push(Middleware::history($history));
        $this->history = &$history;
        LoginService::$avatarHttpClient = new Client(['handler' => $stack]);
    }

    /**
     * A provider that reads the avatar itself.
     */
    protected function provider(?string $contents): ProviderAvatar
    {
        $onToken = function ($token) {
            $this->askedToken = $token;
        };
        return new class ($contents, $onToken) implements ProviderAvatar {
            /** @var string|null */
            protected $contents;
            /** @var \Closure */
            protected $onToken;

            public function __construct(?string $contents, \Closure $onToken)
            {
                $this->contents = $contents;
                $this->onToken = $onToken;
            }

            public function getAvatar($token = null): ?string
            {
                ($this->onToken)($token);
                return $this->contents;
            }
        };
    }

    public function testTheProviderOfTheLoginGivesTheAvatar(): void
    {
        $user = $this->oauthUser(null, 'avatar_provider');
        $provider = $this->provider(base64_decode(static::PNG));
        $login_user = LoginService::executeLogin(request(), $user, $provider);
        $this->assertInstanceOf(LoginUser::class, $login_user);
        // the provider was asked, with the token of the login (it was given null before)
        $this->assertSame('token-avatar_provider', $this->askedToken);
        $this->assertNotNull($login_user->avatar);
        $this->assertTrue(Storage::disk(config('admin.upload.disk', 'admin'))->exists($login_user->avatar));
    }

    /**
     * The browsers keep an avatar a day, so another picture has another address; the same picture
     * keeps its file. The file of the picture before is left.
     */
    public function testAnotherPictureHasAnotherAddress(): void
    {
        $disk = Storage::disk(config('admin.upload.disk', 'admin'));
        $user = $this->oauthUser(null, 'avatar_changed');
        $first = LoginService::executeLogin(request(), $user, $this->provider(base64_decode(static::PNG)));
        $path = strval($first->avatar);
        $address = File::getUrl($path);
        $this->assertStringContainsString('files/', strval($address));

        // the same picture: the same file, no other row
        $rows = File::where('file_type', FileType::AVATAR)->count();
        $same = LoginService::executeLogin(request(), $user, $this->provider(base64_decode(static::PNG)));
        $this->assertSame($path, $same->avatar);
        $this->assertSame($address, File::getUrl(strval($same->avatar)));
        $this->assertSame($rows, File::where('file_type', FileType::AVATAR)->count());

        // another picture
        $other = strval(base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'));
        $changed = LoginService::executeLogin(request(), $user, $this->provider($other));
        $this->assertNotSame($path, $changed->avatar);
        $this->assertNotSame($address, File::getUrl(strval($changed->avatar)));
        $this->assertSame($other, $disk->get(strval($changed->avatar)));
        $this->assertTrue($disk->exists($path));
        $this->assertSame(base64_decode(static::PNG), $disk->get($path), 'not written over');
        $this->assertSame($rows + 1, File::where('file_type', FileType::AVATAR)->count());

        // a picture saved by the user in the personal settings: replaced at the next login (the login
        // updates the user), as before, and its file is left
        $own = File::storeAs(FileType::AVATAR, base64_decode(static::PNG), 'avatar', 'own.png');
        $changed->avatar = $own->path;
        $changed->save();
        $back = LoginService::executeLogin(request(), $user, $this->provider($other));
        $this->assertNotSame($own->path, $back->avatar);
        $this->assertTrue($disk->exists($own->path));
    }

    /**
     * An avatar taken before the hash was kept: one new file at the first login, none after.
     */
    public function testAnAvatarFromBeforeIsTakenOnceMore(): void
    {
        $user = $this->oauthUser(null, 'avatar_before');
        $login_user = LoginService::executeLogin(request(), $user, $this->provider(base64_decode(static::PNG)));
        $file = File::getData(strval($login_user->avatar));
        $this->assertNotNull($file);
        $file->options = [];
        $file->save();

        $rows = File::where('file_type', FileType::AVATAR)->count();
        $first = strval(LoginService::executeLogin(request(), $user, $this->provider(base64_decode(static::PNG)))->avatar);
        $this->assertSame($rows + 1, File::where('file_type', FileType::AVATAR)->count());
        $this->assertSame($first, strval(LoginService::executeLogin(request(), $user, $this->provider(base64_decode(static::PNG)))->avatar));
        $this->assertSame($rows + 1, File::where('file_type', FileType::AVATAR)->count());
    }

    /**
     * A login that does not update the user leaves the picture saved in the personal settings, as before.
     */
    public function testALoginThatDoesNotUpdateTheUserLeavesThePicture(): void
    {
        $user = $this->oauthUser(null, 'avatar_own', ['update_user_info' => '0']);
        $login_user = LoginService::executeLogin(request(), $user, $this->provider(base64_decode(static::PNG)));
        $own = File::storeAs(FileType::AVATAR, base64_decode(static::PNG), 'avatar', 'own.png');
        $login_user->avatar = $own->path;
        $login_user->save();
        $this->assertSame($own->path, LoginService::executeLogin(request(), $user, $this->provider(base64_decode(static::PNG)))->avatar);
    }

    /**
     * The setting of the login turned off (#1593): the provider is not asked, no avatar.
     * Not set at all (a setting saved before it): taken, as before.
     */
    public function testTheSettingTurnsTheAvatarOff(): void
    {
        $user = $this->oauthUser(null, 'avatar_off', ['get_avatar' => '0']);
        $login_user = LoginService::executeLogin(request(), $user, $this->provider(base64_decode(static::PNG)));
        $this->assertInstanceOf(LoginUser::class, $login_user);
        $this->assertNull($this->askedToken);
        $this->assertNull($login_user->avatar);

        $this->assertTrue(LoginService::takesAvatar(new LoginSetting(['options' => []])));
        $this->assertTrue(LoginService::takesAvatar(new LoginSetting(['options' => ['get_avatar' => '1']])));
        $this->assertFalse(LoginService::takesAvatar(new LoginSetting(['options' => ['get_avatar' => '0']])));
    }

    public function testWhatIsNotAnImageIsNotTaken(): void
    {
        $user = $this->oauthUser(null, 'avatar_not_image');
        $login_user = LoginService::executeLogin(request(), $user, $this->provider('<html>not an image</html>'));
        $this->assertNull($login_user->avatar);
    }

    public function testTheAvatarUrlOfTheProfile(): void
    {
        config(['exment.notify_webhook_allow_hosts' => 'avatar.example.test']);
        $this->mockClient(new Response(200, ['Content-Type' => 'image/png'], base64_decode(static::PNG)));
        $user = $this->oauthUser('https://avatar.example.test/photo.png', 'avatar_url');
        $login_user = LoginService::executeLogin(request(), $user);
        $this->assertCount(1, $this->requests());
        $this->assertSame('https://avatar.example.test/photo.png', strval($this->requests()[0]['request']->getUri()));
        $this->assertNotNull($login_user->avatar);
    }

    /**
     * A picture of more than 8 KB, in parts as a network gives them: it is saved whole, and the
     * same picture at the next logins makes no new file, however the parts come.
     */
    public function testALargePictureInPartsIsSavedWhole(): void
    {
        config(['exment.notify_webhook_allow_hosts' => 'avatar.example.test']);
        $picture = base64_decode(static::PNG) . random_bytes(20000);
        $first = null;
        foreach ([8192, 1400, 700, 100000] as $size) {
            $this->mockClient(new Response(200, ['Content-Type' => 'image/png', 'Content-Length' => strval(strlen($picture))], $this->inParts($picture, $size)));
            $user = $this->oauthUser('https://avatar.example.test/photo.png', 'avatar_parts');
            $avatar = LoginService::executeLogin(request(), $user)->avatar;
            $this->assertNotNull($avatar);
            $this->assertSame($picture, Storage::disk(config('admin.upload.disk', 'admin'))->get($avatar));
            $first = $first ?? $avatar;
            $this->assertSame($first, $avatar, 'the same picture keeps its file');
        }
    }

    public function testAPictureThatDidNotComeWholeIsNotTaken(): void
    {
        config(['exment.notify_webhook_allow_hosts' => 'avatar.example.test']);
        $picture = base64_decode(static::PNG) . random_bytes(20000);
        $url = 'https://avatar.example.test/photo.png';
        // the connection ended early
        $this->mockClient(new Response(200, ['Content-Length' => strval(strlen($picture) + 1)], $this->inParts($picture, 8192)));
        $this->assertNull(LoginService::downloadAvatar($url));
        // nothing more comes, and not the end
        $this->mockClient(new Response(200, [], $this->inParts($picture, 8192, false)));
        $this->assertNull(LoginService::downloadAvatar($url));
        // larger than AVATAR_MAX_BYTES, also without its length
        $large = base64_decode(static::PNG) . str_repeat('x', LoginService::AVATAR_MAX_BYTES);
        $this->mockClient(new Response(200, [], $this->inParts($large, 65536)));
        $this->assertNull(LoginService::downloadAvatar($url));
    }

    /**
     * A stream that gives at most $size bytes in one read(), as a network.
     *
     * @param bool $ends false: the end never comes, read() gives nothing more
     */
    protected function inParts(string $contents, int $size, bool $ends = true): StreamInterface
    {
        $stream = Utils::streamFor($contents);
        return FnStream::decorate($stream, [
            'read' => function ($length) use ($stream, $size) {
                return $stream->read(min($length, $size));
            },
            'eof' => function () use ($stream, $ends) {
                return $ends && $stream->eof();
            },
        ]);
    }

    public function testAPrivateAddressIsNotFetched(): void
    {
        $this->mockClient(new Response(200, [], base64_decode(static::PNG)));
        foreach (['http://127.0.0.1/photo.png', 'http://169.254.169.254/latest/meta-data', 'http://10.0.0.5/photo.png', 'file:///etc/passwd'] as $i => $url) {
            $this->assertNull(LoginService::downloadAvatar($url), $url);
        }
        $this->assertCount(0, $this->requests(), 'nothing was asked');

        $user = $this->oauthUser('http://127.0.0.1/photo.png', 'avatar_private');
        $login_user = LoginService::executeLogin(request(), $user);
        $this->assertNull($login_user->avatar);
        $this->assertCount(0, $this->requests());
    }

    public function testAFailedFetchDoesNotStopTheLogin(): void
    {
        config(['exment.notify_webhook_allow_hosts' => 'avatar.example.test']);
        // the mock has nothing to answer: the client throws
        $this->mockClient();
        $user = $this->oauthUser('https://avatar.example.test/photo.png', 'avatar_fail');
        $login_user = LoginService::executeLogin(request(), $user);
        $this->assertInstanceOf(LoginUser::class, $login_user);
        $this->assertNull($login_user->avatar);
    }

    public function testAProviderThatDoesNotReadTheAvatarIsNotGiven(): void
    {
        $setting = LoginSetting::create([
            'login_view_name' => 'google avatar',
            'login_type' => 'oauth',
            'active_flg' => 1,
            'options' => ['oauth_provider_type' => 'google', 'oauth_client_id' => 'x', 'oauth_client_secret' => 'y', 'mapping_user_column' => 'email'],
        ]);
        $this->assertNull(OAuthService::avatarProvider($setting));
        $this->assertNull(OAuthService::avatarProvider(null));
    }
}
