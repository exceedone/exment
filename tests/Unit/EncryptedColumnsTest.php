<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Enums\SystemRequireResult;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Encryption\ColumnConverter;
use Exceedone\Exment\Services\Encryption\DataKeyCheck;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\Encryption\EncryptedValue;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\SystemRequire\Security\DataKeyBackupSecurity;
use Exceedone\Exment\Services\SystemRequire\Security\DataKeyReadSecurity;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Validator\EncryptedColumnRule;
use Illuminate\Foundation\Testing\DatabaseTransactions;

/**
 * The encrypted columns, stage 1 (ISS00148): the keys, the values, saving and reading a row,
 * and converting the values already there.
 */
class EncryptedColumnsTest extends UnitTestBase
{
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_EDIT;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->keys('k1:' . base64_encode(str_repeat('a', 32)));
    }

    protected function tearDown(): void
    {
        $this->keys('');
        System::clearCache();
        parent::tearDown();
    }

    protected function keys(string $keys): void
    {
        config(['exment.data_encryption_keys' => $keys]);
        DataKeys::reset();
    }

    protected function table(): CustomTable
    {
        /** @var CustomTable $table */
        $table = CustomTable::getEloquent(static::TABLE);
        return $table;
    }

    protected function column(bool $encrypted = true): CustomColumn
    {
        /** @var CustomColumn $column */
        $column = CustomColumn::getEloquent('text', $this->table());
        $column->setOption('encrypted', $encrypted ? '1' : '0');
        $column->save();
        System::clearCache();
        /** @var CustomColumn $column */
        $column = CustomColumn::getEloquent('text', $this->table());
        return $column;
    }

    protected function raw(int $id): ?string
    {
        $json = \DB::table(getDBTableName($this->table()))->where('id', $id)->value('value');
        return array_get(json_decode(strval($json), true) ?: [], 'text');
    }

    protected function record(string $text): CustomValue
    {
        $record = $this->table()->getValueModel();
        $record->setValue('text', $text);
        $record->save();
        return $record;
    }

    public function testTheKeys(): void
    {
        $this->keys('k2:' . base64_encode(str_repeat('b', 32)) . ', bad, k3:short, K4:' . base64_encode(str_repeat('c', 32)) . ',k1:' . base64_encode(str_repeat('a', 32)));
        // the first one encrypts; one not of 32 bytes or with a bad id is not a key
        $this->assertSame(['k2', 'k1'], array_keys(DataKeys::all()));
        $this->assertSame('k2', DataKeys::currentId());

        $new = DataKeys::generate();
        $this->assertSame('k3', $new['id']);
        $this->assertSame(32, strlen((string) base64_decode(substr($new['pair'], 3), true)));

        $this->keys('');
        $this->assertFalse(DataKeys::hasKey());
        $this->expectException(\RuntimeException::class);
        EncryptedValue::encrypt('x');
    }

    public function testAValue(): void
    {
        $encrypted = EncryptedValue::encrypt('090-1234-5678');
        $this->assertStringStartsWith('enc:v1:k1:', $encrypted);
        $this->assertNotSame($encrypted, EncryptedValue::encrypt('090-1234-5678'), 'a new IV each time');
        $this->assertSame('090-1234-5678', EncryptedValue::decrypt($encrypted));
        $this->assertSame('k1', EncryptedValue::keyId($encrypted));
        $this->assertNull(EncryptedValue::keyId('plain'));

        // changed, or of a key that is not here: not read
        $this->assertNull(EncryptedValue::decrypt($encrypted . 'x'));
        $this->assertNull(EncryptedValue::decrypt(str_replace('enc:v1:k1:', 'enc:v1:k9:', $encrypted)));

        $this->assertSame('****5678', EncryptedValue::mask('090-1234-5678'));
        $this->assertSame('****78', EncryptedValue::mask('090-1234-5678', 2));
        $this->assertSame('****', EncryptedValue::mask('090-1234-5678', 0));
        $this->assertSame('****', EncryptedValue::mask('12345678'), 'not longer than twice the shown: hidden whole');
        $this->assertSame('****えお', EncryptedValue::mask('あいうえお', 2));
        $this->assertSame('', EncryptedValue::mask(''));
    }

    public function testTheFeatureIsOffByDefault(): void
    {
        // "by default": no row of the feature saved (the database of the machine may have one;
        // the transaction of the test puts it back)
        $settings = \Exceedone\Exment\Services\Features::settings();
        unset($settings[EncryptedColumns::FEATURE]);
        \Exceedone\Exment\Model\System::features($settings);
        \Exceedone\Exment\Model\System::clearCache();
        \Exceedone\Exment\Model\System::clearRequestSession();
        \Exceedone\Exment\Services\Features::reset();
        $this->assertArrayHasKey(EncryptedColumns::FEATURE, Features::core());
        $this->assertFalse(Features::enabled(EncryptedColumns::FEATURE));
    }

    public function testARowIsSavedEncryptedAndReadPlain(): void
    {
        $this->column();
        $record = $this->record('Yamada Taro');

        $raw = (string) $this->raw($record->id);
        $this->assertStringStartsWith(EncryptedValue::PREFIX, $raw, 'the database has the encrypted value');
        $this->assertStringNotContainsString('Yamada', (string) \DB::table(getDBTableName($this->table()))->where('id', $record->id)->value('value'));

        /** @var CustomValue $fresh */
        $fresh = $this->table()->getValueModel($record->id);
        $this->assertSame('Yamada Taro', $fresh->getValue('text'));
        $this->assertSame('Yamada Taro', array_get($fresh->value, 'text'));

        // saved again unchanged: the same encrypted text, no revision of it
        $revisions = \DB::table('revisions')->where('revisionable_id', $record->id)->where('revisionable_type', ColumnConverter::morphClass($this->table()))->count();
        $fresh->setValue('text', 'Yamada Taro');
        $fresh->save();
        $this->assertSame($raw, $this->raw($record->id));
        $this->assertSame($revisions, \DB::table('revisions')->where('revisionable_id', $record->id)->where('revisionable_type', ColumnConverter::morphClass($this->table()))->count());

        // changed: encrypted again, and the revision keeps encrypted values only
        $fresh->setValue('text', 'Suzuki Hanako');
        $fresh->save();
        $this->assertStringStartsWith(EncryptedValue::PREFIX, (string) $this->raw($record->id));
        $this->assertNotSame($raw, $this->raw($record->id));
        $revision = \DB::table('revisions')->where('revisionable_id', $record->id)->where('revisionable_type', ColumnConverter::morphClass($this->table()))->orderByDesc('id')->first();
        if (isset($revision)) {
            $this->assertStringNotContainsString('Suzuki', strval($revision->new_value));
            $this->assertStringNotContainsString('Yamada', strval($revision->old_value));
        }
    }

    public function testTheValuesThereAreConvertedAndBack(): void
    {
        $record = $this->record('Sato Jiro');
        $this->assertSame('Sato Jiro', $this->raw($record->id), 'not encrypted yet');

        $column = $this->column();
        $result = ColumnConverter::all($this->table(), $column->column_name, true, 2);
        $this->assertGreaterThanOrEqual(1, $result['converted']);
        $this->assertStringStartsWith(EncryptedValue::PREFIX, (string) $this->raw($record->id));
        // once more: nothing to do
        $this->assertSame(0, ColumnConverter::all($this->table(), $column->column_name, true)['converted']);

        $column = $this->column(false);
        ColumnConverter::all($this->table(), $column->column_name, false);
        $this->assertSame('Sato Jiro', $this->raw($record->id), 'decrypted again');
    }

    public function testARotationAndAMissingKey(): void
    {
        $this->column();
        $record = $this->record('Ito Saburo');
        $this->assertSame('k1', EncryptedValue::keyId($this->raw($record->id)));

        // a new key first: the old values are encrypted again with it
        $this->keys('k2:' . base64_encode(str_repeat('b', 32)) . ',k1:' . base64_encode(str_repeat('a', 32)));
        ColumnConverter::all($this->table(), 'text', true);
        $this->assertSame('k2', EncryptedValue::keyId($this->raw($record->id)));

        // its key gone: left as it is, and read as the encrypted text (saving keeps it)
        $this->keys('k3:' . base64_encode(str_repeat('c', 32)));
        $raw = $this->raw($record->id);
        $result = ColumnConverter::all($this->table(), 'text', false);
        $this->assertGreaterThanOrEqual(1, $result['unreadable']);
        $this->assertSame($raw, $this->raw($record->id));
        System::clearCache();
        /** @var CustomValue $fresh */
        $fresh = $this->table()->getValueModel($record->id);
        $this->assertSame($raw, $fresh->getValue('text'));
    }

    public function testTheOptionNeedsAKeyAndNoIndex(): void
    {
        request()->merge(['column_type' => 'text', 'options' => ['index_enabled' => '0', 'encrypted_key_backup' => '1']]);
        $rule = new EncryptedColumnRule();
        $this->assertTrue($rule->passes('options.encrypted', '1'));
        $this->assertTrue($rule->passes('options.encrypted', '0'));

        request()->merge(['options' => ['index_enabled' => '1', 'encrypted_key_backup' => '1']]);
        $this->assertFalse($rule->passes('options.encrypted', '1'));

        request()->merge(['options' => ['index_enabled' => '0', 'encrypted_key_backup' => '1']]);
        $this->keys('');
        $this->assertFalse($rule->passes('options.encrypted', '1'));

        // a type that is not encrypted: not checked (not kept)
        request()->merge(['column_type' => 'integer']);
        $this->assertTrue($rule->passes('options.encrypted', '1'));
    }

    public function testTheFirstTimeACopyOfTheKeyIsSaidToBeKeptApart(): void
    {
        // not said: refused, with the reason
        request()->merge(['column_type' => 'text', 'options' => ['index_enabled' => '0']]);
        $rule = new EncryptedColumnRule(false);
        $this->assertFalse($rule->passes('options.encrypted', '1'));
        $this->assertSame(strval(exmtrans('custom_column.help.encrypted_need_backup')), $rule->message());

        // said: saved
        request()->merge(['options' => ['index_enabled' => '0', 'encrypted_key_backup' => '1']]);
        $this->assertTrue((new EncryptedColumnRule(false))->passes('options.encrypted', '1'));

        // a column encrypted before: not asked again; turned off: not asked
        request()->merge(['options' => ['index_enabled' => '0']]);
        $this->assertTrue((new EncryptedColumnRule(true))->passes('options.encrypted', '1'));
        $this->assertTrue((new EncryptedColumnRule(false))->passes('options.encrypted', '0'));
    }

    public function testACopyOfTheKeysLockedWithAPassphrase(): void
    {
        $keys = ['k2' => random_bytes(32), 'k1' => random_bytes(32)];
        $copy = \Exceedone\Exment\Services\Encryption\DataKeyBackup::lock($keys, 'a long passphrase 1', 100000);
        // the keys are not in the copy as they are
        foreach ($keys as $raw) {
            $this->assertStringNotContainsString(base64_encode($raw), $copy);
        }
        $this->assertSame(['k2', 'k1'], json_decode($copy, true)['ids']);

        $this->assertSame($keys, \Exceedone\Exment\Services\Encryption\DataKeyBackup::unlock($copy, 'a long passphrase 1'));
        $this->assertSame('DATA_ENCRYPTION_KEYS="k2:' . base64_encode($keys['k2']) . ',k1:' . base64_encode($keys['k1']) . '"', \Exceedone\Exment\Services\Encryption\DataKeyBackup::setting($keys));

        foreach (['a wrong passphrase' => 'a long passphrase 2', 'a changed copy' => null] as $what => $passphrase) {
            $text = $passphrase === null ? str_replace('"data": "', '"data": "AA', $copy) : $copy;
            try {
                \Exceedone\Exment\Services\Encryption\DataKeyBackup::unlock($text, $passphrase ?? 'a long passphrase 1');
                $this->fail($what . ' is read');
            } catch (\RuntimeException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
        $this->expectException(\RuntimeException::class);
        \Exceedone\Exment\Services\Encryption\DataKeyBackup::lock($keys, 'too short');
    }

    public function testTheCommandWritesAndReadsACopy(): void
    {
        $this->keys('k1:' . base64_encode(random_bytes(32)));
        $dir = sys_get_temp_dir() . '/exment-key-copy-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        $file = $dir . '/keys.json';
        putenv('EXMENT_TEST_KEY_PASSPHRASE=a long passphrase for the test');
        try {
            $this->assertSame(0, \Artisan::call('exment:data-key', ['action' => 'export', '--file' => $file, '--passphrase-env' => 'EXMENT_TEST_KEY_PASSPHRASE']));
            $this->assertFileExists($file);
            $this->assertStringNotContainsString(config('exment.data_encryption_keys'), strval(file_get_contents($file)));
            $this->assertNotNull(System::data_key_backup_at());
            if (DIRECTORY_SEPARATOR === '/') {
                $this->assertSame(0600, fileperms($file) & 0777, 'readable by its owner only');
            }
            // the ids of the keys copied are kept (never a key)
            $this->assertSame(['k1'], System::data_key_backup_ids());
            $this->assertStringNotContainsString(substr(strval(config('exment.data_encryption_keys')), 3), strval(\DB::table('systems')->where('system_name', 'data_key_backup_ids')->value('system_value')));
            // a file there already is not written over
            $this->assertSame(1, \Artisan::call('exment:data-key', ['action' => 'export', '--file' => $file, '--passphrase-env' => 'EXMENT_TEST_KEY_PASSPHRASE']));

            $this->assertSame(0, \Artisan::call('exment:data-key', ['action' => 'import', '--file' => $file, '--passphrase-env' => 'EXMENT_TEST_KEY_PASSPHRASE', '--check' => true]));
            $this->assertSame(0, \Artisan::call('exment:data-key', ['action' => 'import', '--file' => $file, '--passphrase-env' => 'EXMENT_TEST_KEY_PASSPHRASE']));
            $this->assertStringContainsString('DATA_ENCRYPTION_KEYS="' . config('exment.data_encryption_keys') . '"', \Artisan::output());

            // a new key: the copy does not have it
            $this->keys('k2:' . base64_encode(random_bytes(32)) . ',' . config('exment.data_encryption_keys'));
            $this->assertSame(1, \Artisan::call('exment:data-key', ['action' => 'import', '--file' => $file, '--passphrase-env' => 'EXMENT_TEST_KEY_PASSPHRASE', '--check' => true]));
        } finally {
            putenv('EXMENT_TEST_KEY_PASSPHRASE');
            System::data_key_backup_at(null);
            System::data_key_backup_ids(null);
            \File::deleteDirectory($dir);
        }
    }

    public function testTheCheckOfTheKeys(): void
    {
        $this->column();
        $record = $this->record('Kato Shiro');
        $raw = (string) $this->raw($record->id);

        // the key is here: the values of k1 are counted and read
        $result = DataKeyCheck::run();
        $this->assertGreaterThanOrEqual(1, $result['counts']['k1'] ?? 0);
        $this->assertGreaterThanOrEqual(1, $result['sampled']);
        $this->assertArrayNotHasKey('k1', $result['missing']);
        $this->assertArrayNotHasKey('k1', $result['failed']);

        // the key gone: the values of k1 have no key, told by the command, the security check and the dashboard
        $this->keys('k2:' . base64_encode(str_repeat('b', 32)));
        $result = DataKeyCheck::run();
        $this->assertGreaterThanOrEqual(1, $result['missing']['k1'] ?? 0);
        $this->assertTrue(DataKeyCheck::hasProblem($result));
        $this->assertSame(1, \Artisan::call('exment:data-key', ['action' => 'check']));
        $this->assertStringContainsString('MISSING', \Artisan::output());
        $this->assertSame(SystemRequireResult::NG, (new DataKeyReadSecurity())->checkResult());
        $this->assertStringContainsString('k1', strval((new DataKeyReadSecurity())->getMessage()));

        // only ids and numbers are kept: never a key or a value
        $last = DataKeyCheck::last();
        $this->assertTrue(DataKeyCheck::hasProblem($last));
        $stored = strval(\DB::table('systems')->where('system_name', 'data_key_check')->value('system_value'));
        $this->assertStringContainsString('k1', $stored);
        $this->assertStringNotContainsString(base64_encode(str_repeat('a', 32)), $stored);
        $this->assertStringNotContainsString(base64_encode(str_repeat('b', 32)), $stored);
        $this->assertStringNotContainsString('Kato', $stored);
        $this->assertStringNotContainsString(substr($raw, strlen(EncryptedValue::PREFIX . 'k1:')), $stored);

        // a key of the same id that is not the one: the values tried are not read
        $this->keys('k1:' . base64_encode(str_repeat('z', 32)));
        $result = DataKeyCheck::run(2);
        $this->assertArrayNotHasKey('k1', $result['missing']);
        $this->assertGreaterThanOrEqual(1, $result['failed']['k1'] ?? 0);
        $this->assertLessThanOrEqual(2, $result['failed']['k1'] ?? 0, 'only the samples are decrypted');
        $this->assertSame(SystemRequireResult::NG, (new DataKeyReadSecurity())->checkResult());

        // the key back: nothing to tell
        $this->keys('k1:' . base64_encode(str_repeat('a', 32)));
        $result = DataKeyCheck::run();
        $this->assertArrayNotHasKey('k1', $result['missing']);
        $this->assertArrayNotHasKey('k1', $result['failed']);
        System::data_key_check(null);
    }

    public function testACopyMadeBeforeANewKeyIsTold(): void
    {
        $this->column();
        System::data_key_backup_at(date('Y-m-d H:i:s'));
        System::data_key_backup_ids(['k1']);
        try {
            $this->assertSame([], DataKeyBackupSecurity::notInCopy());
            $this->assertSame(SystemRequireResult::OK, (new DataKeyBackupSecurity())->checkResult());

            $this->keys('k2:' . base64_encode(str_repeat('b', 32)) . ',k1:' . base64_encode(str_repeat('a', 32)));
            $this->assertSame(['k2'], DataKeyBackupSecurity::notInCopy());
            $item = new DataKeyBackupSecurity();
            $this->assertSame(SystemRequireResult::WARNING, $item->checkResult());
            $this->assertStringContainsString('k2', strval($item->getMessage()));
        } finally {
            System::data_key_backup_at(null);
            System::data_key_backup_ids(null);
        }
    }

    /** @var string the output of the last generatedId() (Artisan::output() is read once) */
    protected $generateOutput = '';

    /**
     * The id of the key "exment:data-key generate" makes, from its output.
     */
    protected function generatedId(): string
    {
        $this->assertSame(0, \Artisan::call('exment:data-key', ['action' => 'generate']));
        $output = $this->generateOutput = \Artisan::output();
        $this->assertSame(1, preg_match('/DATA_ENCRYPTION_KEYS="([a-z0-9]+):/', $output, $match), $output);
        return strval($match[1] ?? '');
    }

    public function testANewKeyIsNotGivenTheIdOfStoredValues(): void
    {
        System::data_key_backup_ids(null);

        // nothing stored, no key: k1
        $this->keys('');
        $this->assertSame([], DataKeyCheck::usedIds());
        $this->assertSame('k1', $this->generatedId());

        // values of k1 stored, the key not in the setting (lost): k2, and the copy is told
        $this->keys('k1:' . base64_encode(str_repeat('a', 32)));
        $this->column();
        $record = $this->record('Saito Goro');
        $this->assertStringStartsWith(EncryptedValue::PREFIX . 'k1:', (string) $this->raw($record->id));
        $this->keys('');
        $this->assertSame(['k1'], DataKeyCheck::usedIds());
        $this->assertSame('k2', $this->generatedId());
        $output = $this->generateOutput;
        $this->assertStringContainsString('k1', $output);
        $this->assertStringContainsString('exment:data-key import', $output);

        // keys k1 and k2, values of a lost k3 stored: k4
        $this->keys('k3:' . base64_encode(str_repeat('c', 32)));
        $other = $this->record('Ito Rokuro');
        $this->assertStringStartsWith(EncryptedValue::PREFIX . 'k3:', (string) $this->raw($other->id));
        $this->keys('k2:' . base64_encode(str_repeat('b', 32)) . ',k1:' . base64_encode(str_repeat('a', 32)));
        $this->assertSame(['k1', 'k3'], DataKeyCheck::usedIds());
        $this->assertSame('k4', $this->generatedId());
        $this->assertStringContainsString('k3', $this->generateOutput);

        // an id kept in the copy of the keys is not given again either
        System::data_key_backup_ids(['k1', 'k2', 'k7']);
        try {
            $this->assertSame('k8', $this->generatedId());
        } finally {
            System::data_key_backup_ids(null);
        }
    }

    public function testTheKeyServiceIsRecommendedInEveryLanguage(): void
    {
        foreach (['de', 'en', 'es', 'ja', 'ko', 'vi', 'zh_CN'] as $locale) {
            $words = trans('exment::exment.security_check.item', [], $locale);
            $this->assertIsArray($words, $locale);
            $this->assertStringContainsString('AWS KMS', $words['data_key_backup']['explain'], $locale);
            foreach (['label', 'explain', 'warning', 'missing', 'failed', 'notice_subject', 'notice'] as $key) {
                $this->assertNotEmpty($words['data_key_read'][$key] ?? null, $locale . ' ' . $key);
            }
            $this->assertStringContainsString(':keys', $words['data_key_backup']['warning_new_key'], $locale);
        }
    }

    public function testABackupDoesNotKeepTheKeys(): void
    {
        $backup = (string) file_get_contents(exment_package_path('src/Services/BackupRestore/Backup.php'));
        // the env a backup keeps: EXMENT_* and these
        $this->assertStringContainsString("'keys' => ['APP_KEY', 'APP_LOCALE', 'APP_TIMEZONE'],", $backup);
        $this->assertStringNotContainsString("'DATA_ENCRYPTION_KEYS'", $backup);
        $this->assertStringStartsNotWith('EXMENT_', 'DATA_ENCRYPTION_KEYS');
        $this->assertStringContainsString("env('DATA_ENCRYPTION_KEYS'", (string) file_get_contents(exment_package_path('config/exment.php')));
    }
}
