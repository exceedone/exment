<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Database\MySqlConnection;
use Exceedone\Exment\Services\BackupRestore\Backup;

/**
 * The secrets of the server out of reach (ISS00152): the password of the database not on the
 * command line of mysql / mysqldump (a file of the user only, taken away after), and the secrets
 * of .env not in a backup.
 */
class SecretsOutOfReachTest extends UnitTestBase
{
    public function testTheSecretsOfEnvAreNotInABackup(): void
    {
        foreach (['EXMENT_LOG_INTEGRITY_KEYS', 'EXMENT_SOMETHING_SECRET', 'EXMENT_SMTP_PASSWORD', 'EXMENT_X_TOKEN', 'EXMENT_SSO_PRIVATE_KEY', 'EXMENT_AWS_CREDENTIALS'] as $name) {
            $this->assertFalse(Backup::envKept($name, false), $name);
        }
        foreach (['EXMENT_OPENAI_API_KEY', 'EXMENT_S3_SECRET_KEY', 'EXMENT_AWS_ACCESS_KEY', 'EXMENT_JWT_SIGNING_KEY'] as $name) {
            $this->assertFalse(Backup::envKept($name, false), $name);
        }
        // the name of a key is not a key
        foreach (['EXMENT_API', 'EXMENT_API_KEY_MAX_DAYS', 'EXMENT_SETUP_TOKEN_SHA256', 'EXMENT_SHIPPED_APP_KEY_SHA256', 'EXMENT_LOG_FORWARD_DRIVER', 'EXMENT_DATA_KEY_VAULT_KEY', 'EXMENT_DATA_KEY_AWS_KMS_KEY', 'APP_LOCALE', 'APP_TIMEZONE'] as $name) {
            $this->assertTrue(Backup::envKept($name, false), $name);
        }
        // APP_KEY stays, the keys of the columns or not: values are still encrypted with it directly
        $this->assertTrue(Backup::envKept('APP_KEY', false));
        $this->assertTrue(Backup::envKept('APP_KEY', true));
        // its fingerprint, not the key
        $fingerprint = Backup::appKeyFingerprint('base64:abc');
        $this->assertSame(12, strlen(strval($fingerprint)));
        $this->assertStringNotContainsString('abc', strval($fingerprint));
        $this->assertNotSame($fingerprint, Backup::appKeyFingerprint('base64:abd'));
        $this->assertNull(Backup::appKeyFingerprint(''));
    }

    /**
     * The help of the targets of a backup says what the zip holds: APP_KEY goes in it (a restore
     * needs it, see above), the keys of the encrypted columns do not.
     */
    public function testTheHelpOfTheBackupSaysTheZipHoldsAppKey(): void
    {
        foreach (['ja', 'en', 'de', 'es', 'ko', 'vi', 'zh_CN'] as $lang) {
            $lines = require dirname(__DIR__, 2) . "/resources/lang/{$lang}/exment.php";
            $this->assertIsArray($lines, $lang);
            $help = strval($lines['backup']['help']['backup_target'] ?? '');
            $this->assertStringContainsString('APP_KEY', $help, $lang);
            $this->assertStringContainsString('DATA_ENCRYPTION_KEYS', $help, $lang);
        }
        $lines = require dirname(__DIR__, 2) . '/resources/lang/ja/exment.php';
        $this->assertIsArray($lines);
        $help = strval($lines['backup']['help']['backup_target'] ?? '');
        $this->assertStringContainsString('この zip には、アプリの鍵（APP_KEY）が入ります', $help);
        $this->assertStringNotContainsString('鍵・パスワード・トークンなどの秘密情報は zip に含まれません', $help);
        // what the code puts in the zip: APP_KEY, not DATA_ENCRYPTION_KEYS (never matched)
        $this->assertTrue(Backup::envKept('APP_KEY', true));
        $source = strval(file_get_contents(dirname(__DIR__, 2) . '/src/Services/BackupRestore/Backup.php'));
        $this->assertStringContainsString("'keys' => ['APP_KEY', 'APP_LOCALE', 'APP_TIMEZONE']", $source);
        $this->assertStringNotContainsString("'DATA_ENCRYPTION_KEYS'", $source);
    }

    public function testTheRestoreNamesTheSecretsThisServerDoesNotHave(): void
    {
        $env = "APP_KEY=base64:x\nexport EXMENT_SMTP_PASSWORD=\"set\"\nEXMENT_EMPTY_TOKEN=\n# EXMENT_COMMENTED_KEY=x\n";
        $names = "EXMENT_LOG_INTEGRITY_KEYS\nEXMENT_SMTP_PASSWORD\nEXMENT_EMPTY_TOKEN\nEXMENT_COMMENTED_KEY\nAPP_KEY\nnot a name\n";
        $this->assertSame(['EXMENT_LOG_INTEGRITY_KEYS', 'EXMENT_EMPTY_TOKEN', 'EXMENT_COMMENTED_KEY'], \Exceedone\Exment\Services\BackupRestore\Restore::missingNames($names, $env));
        // set in the environment of the process: not missing
        putenv('EXMENT_LOG_INTEGRITY_KEYS=k1:x');
        try {
            $this->assertNotContains('EXMENT_LOG_INTEGRITY_KEYS', \Exceedone\Exment\Services\BackupRestore\Restore::missingNames($names, $env));
        } finally {
            putenv('EXMENT_LOG_INTEGRITY_KEYS');
        }
    }

    public function testARestoreTellsAnotherAppKey(): void
    {
        $restore = \Exceedone\Exment\Services\BackupRestore\Restore::class;
        $versions = ['exment' => '7.3.1', 'app_key' => Backup::appKeyFingerprint('base64:old')];
        $this->assertFalse($restore::appKeyDiffersFrom($versions, "APP_NAME=x\nAPP_KEY=base64:old\n", 'base64:config'));
        $this->assertFalse($restore::appKeyDiffersFrom($versions, "APP_KEY=\"base64:old\"\n", ''));
        $this->assertTrue($restore::appKeyDiffersFrom($versions, "APP_KEY=base64:new\n", ''));
        // .env without it: the config's
        $this->assertTrue($restore::appKeyDiffersFrom($versions, "APP_NAME=x\n", 'base64:new'));
        $this->assertFalse($restore::appKeyDiffersFrom($versions, "APP_NAME=x\n", 'base64:old'));
        // a backup made before the fingerprint: nothing to say
        $this->assertFalse($restore::appKeyDiffersFrom(['exment' => '7.3.0'], "APP_KEY=base64:new\n", ''));
        $this->assertFalse($restore::appKeyDiffersFrom(null, '', ''));
    }

    public function testThePasswordIsNotOnTheCommandLine(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('sh');
        }
        $password = "p@ss \"w\\rd\" $(x)\nnext";
        config(['database.connections.mysql.password' => $password]);
        $restore = new \ReflectionMethod(MySqlConnection::class, 'restoreClientCommand');
        $restore->setAccessible(true);
        [$command] = $restore->invoke(null);
        $this->assertStringNotContainsString('--password', $command);
        $this->assertStringNotContainsString('p@ss', $command);
        $this->assertStringContainsString(MySqlConnection::DEFAULTS_ARGUMENT, $command);

        // what a program is given: the file (as its first option) with the password, not the password
        $out = tempnam(sys_get_temp_dir(), 'exment-test-');
        $script = 'for a; do case "$a" in --defaults-extra-file=*) f="${a#--defaults-extra-file=}"; echo "FILE:$f"; ls -l "$f" | cut -c1-10; cat "$f";; esac; done; echo "ARGS:$*"';
        $exec = new \ReflectionMethod(MySqlConnection::class, 'execClient');
        $exec->setAccessible(true);
        $errors = null;
        $code = $exec->invokeArgs(null, ['sh -c ' . escapeshellarg($script) . ' sh ' . MySqlConnection::DEFAULTS_ARGUMENT . ' -h host', '> ' . escapeshellarg($out), &$errors, $password]);
        $text = strval(file_get_contents($out));
        @unlink($out);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('-rw-------', $text);
        // the break of the password escaped too: the file holds it on one line
        $this->assertStringContainsString("[client]\npassword=\"p@ss \\\"w\\\\rd\\\" $(x)\\nnext\"", $text);
        preg_match('/^ARGS:(.*)$/m', $text, $args);
        $this->assertStringNotContainsString('p@ss', $args[1] ?? 'p@ss');
        // the file taken away after
        preg_match('/^FILE:(.*)$/m', $text, $file);
        $this->assertNotEmpty($file[1] ?? '');
        $this->assertFileDoesNotExist($file[1]);

        // no password: no file
        $out = tempnam(sys_get_temp_dir(), 'exment-test-');
        $exec->invokeArgs(null, ['sh -c ' . escapeshellarg($script) . ' sh ' . MySqlConnection::DEFAULTS_ARGUMENT, '> ' . escapeshellarg($out), &$errors, '']);
        $text = strval(file_get_contents($out));
        @unlink($out);
        $this->assertStringNotContainsString('FILE:', $text);
    }
}
