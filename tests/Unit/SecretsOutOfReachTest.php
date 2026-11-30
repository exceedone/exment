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
        foreach (['EXMENT_API', 'EXMENT_API_KEY_MAX_DAYS', 'EXMENT_SETUP_TOKEN_SHA256', 'EXMENT_SHIPPED_APP_KEY_SHA256', 'EXMENT_LOG_FORWARD_DRIVER', 'APP_LOCALE', 'APP_TIMEZONE'] as $name) {
            $this->assertTrue(Backup::envKept($name, false), $name);
        }
        // APP_KEY: kept only while the secrets of the settings are kept with it
        $this->assertTrue(Backup::envKept('APP_KEY', false));
        $this->assertFalse(Backup::envKept('APP_KEY', true));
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

    public function testThePasswordIsNotOnTheCommandLine(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('sh');
        }
        $password = 'p@ss "w\\rd" $(x)';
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
        $this->assertStringContainsString("[client]\npassword=\"p@ss \\\"w\\\\rd\\\" $(x)\"", $text);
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
