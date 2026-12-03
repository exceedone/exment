<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\Encryption\EncryptedValue;
use Exceedone\Exment\Services\Encryption\Secrets;
use Exceedone\Exment\Services\Notify\JsonWebhook;
use Illuminate\Support\Facades\Crypt;

/**
 * The values kept with APP_KEY directly, read and written in one place (ISS00152, stage 3a): every
 * form of before is still read (encrypt(), Crypt::encryptString, "enc:" of the webhooks); what is
 * written now is with the keys of the columns when the site has them, else "app:"; the keys
 * APP_KEY had before (APP_PREVIOUS_KEYS) are read too.
 */
class AppKeySecretsReadAndWriteTest extends UnitTestBase
{
    /** @var array<string, mixed> */
    protected $before = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['exment.data_encryption_keys', 'exment.data_key_provider', 'app.key', 'app.previous_keys'] as $key) {
            $this->before[$key] = config($key);
        }
        config(['exment.data_encryption_keys' => '', 'exment.data_key_provider' => 'env']);
        DataKeys::reset();
    }

    protected function tearDown(): void
    {
        config($this->before);
        app()->forgetInstance('encrypter');
        DataKeys::reset();
        parent::tearDown();
    }

    protected function withColumnKeys(): void
    {
        config(['exment.data_encryption_keys' => 'k1:' . base64_encode(str_repeat('k', 32))]);
        DataKeys::reset();
    }

    public function testTheFormsOfBeforeAreRead(): void
    {
        // the 2-step verification, the login settings, the plugins, the system settings: encrypt()
        $this->assertSame('secret-1', Secrets::decrypt(encrypt('secret-1')));
        $this->assertSame('secret-1', trydecrypt(encrypt('secret-1')));
        // the links and the mails: Crypt::encryptString (not serialized)
        $this->assertSame('token-2', Secrets::decrypt(Crypt::encryptString('token-2')));
        $this->assertSame('{"a":1}', Secrets::decrypt(Crypt::encryptString('{"a":1}')));
        // the webhooks: "enc:" + encrypt()
        $this->assertSame('hook-3', JsonWebhook::plainSecret('enc:' . encrypt('hook-3')));
        // not readable: null, never an exception
        $this->assertNull(Secrets::decrypt('enc:v1:k9:broken'));
        $this->assertNull(trydecrypt('app:broken'));
    }

    public function testWhatIsWrittenNow(): void
    {
        // without the keys of the columns: with APP_KEY, "app:"
        $stored = Secrets::encrypt('plain-4');
        $this->assertStringStartsWith(Secrets::APP_PREFIX, $stored);
        $this->assertSame('plain-4', trydecrypt($stored));
        $hook = JsonWebhook::encryptSecret('hook-5');
        $this->assertStringStartsWith('enc:app:', strval($hook));
        $this->assertSame('hook-5', JsonWebhook::plainSecret($hook));

        // with them: the keys of the columns, which a backup does not keep
        $this->withColumnKeys();
        $stored = Secrets::encrypt('plain-6');
        $this->assertTrue(EncryptedValue::isEncrypted($stored));
        $this->assertSame('plain-6', trydecrypt($stored));
        $this->assertSame('plain-6', Secrets::decrypt($stored));
        $hook = JsonWebhook::encryptSecret('hook-7');
        $this->assertSame('hook-7', JsonWebhook::plainSecret($hook));
        // the field of the passwords of the plugins: still the form of before in 7.3.1 (a plugin of
        // another may decrypt() it itself), read by trydecrypt and decrypt() alike
        $field = new \Exceedone\Exment\Form\Field\EncPassword('crud_auth_password', ['label']);
        $prepared = $field->prepare('field-8');
        $this->assertFalse(EncryptedValue::isEncrypted($prepared));
        $this->assertSame('field-8', decrypt($prepared));
        $this->assertSame('field-8', trydecrypt($prepared));
        // the values of before are still read beside them
        $this->assertSame('old-9', Secrets::decrypt(encrypt('old-9')));
    }

    public function testThePreviousKeysOfAppKeyAreRead(): void
    {
        $old = 'base64:' . base64_encode(str_repeat('o', 32));
        $new = 'base64:' . base64_encode(str_repeat('n', 32));
        config(['app.key' => $old, 'app.previous_keys' => []]);
        app()->forgetInstance('encrypter');
        $before = encrypt('kept-with-the-old-key');
        $beforeString = Crypt::encryptString('link-with-the-old-key');

        // APP_KEY changed, the old one in APP_PREVIOUS_KEYS (config exment.app_previous_keys)
        config(['app.key' => $new, 'app.previous_keys' => [$old]]);
        app()->forgetInstance('encrypter');
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('encrypter');
        $this->assertSame('kept-with-the-old-key', Secrets::decrypt($before));
        $this->assertSame('link-with-the-old-key', Secrets::decrypt($beforeString));
        // what is written now is with the new key
        $this->assertSame('now', Secrets::decrypt(Secrets::encrypt('now')));

        // the old key forgotten: not read any more (null)
        config(['app.previous_keys' => []]);
        app()->forgetInstance('encrypter');
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('encrypter');
        $this->assertNull(Secrets::decrypt($before));
    }
}
