<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Middleware\LogOperation;
use Exceedone\Exment\Model\Define;
use Tests\TestCase;

/**
 * Every secret input of every page is masked in the operation log, without the list of the config (a site keeps its
 * own config/exment.php, which may not have it or may have shortened it): the password inputs of the pages
 * (->password, ->encpassword), the text inputs whose name says it is a secret (the private key of SAML), the system
 * settings of the type password and the hidden inputs whose name says it is a secret. A new input that is not masked
 * makes this test fail.
 */
class LogOperationSecretInputsTest extends TestCase
{
    /** not secrets: the flag "reset the password" (value "1"), the key name of a mail template, the public key of reCAPTCHA */
    protected const NOT_SECRETS = ['_token', 'reset_password', 'mail_key_name', 'cost_max_output_tokens', 'recaptcha_site_key'];

    /**
     * @return array<string, string> name => where it was found
     */
    protected static function secretInputs(): array
    {
        $names = [];
        $root = dirname(__DIR__, 2);
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            $where = substr($file->getPathname(), strlen($root) + 1);
            foreach ([
                '/->(?:enc)?password\(\s*[\'"]([A-Za-z0-9_]+)[\'"]/i',
                '/->(?:text|textarea)\(\s*[\'"]([A-Za-z0-9_]*(?:secret|token|password|privatekey)[A-Za-z0-9_]*)[\'"]/i',
                '/->hidden\(\s*[\'"]([A-Za-z0-9_]*(?:secret|token|password|_key)[A-Za-z0-9_]*)[\'"]/i',
            ] as $pattern) {
                if (preg_match_all($pattern, $source, $m)) {
                    foreach ($m[1] as $name) {
                        $names[$name] = $where;
                    }
                }
            }
        }
        foreach (Define::SYSTEM_SETTING_NAME_VALUE as $name => $setting) {
            if (is_array($setting) && ($setting['type'] ?? null) === 'password') {
                $names[strval($name)] = 'Define::SYSTEM_SETTING_NAME_VALUE';
            }
        }
        foreach (array_keys($names) as $name) {
            if (in_array($name, static::NOT_SECRETS, true) || substr($name, -1) === '_') {
                unset($names[$name]);
            }
        }
        ksort($names);
        return $names;
    }

    /** Whether the operation log keeps the value of the input as it is. */
    protected static function kept(string $name): bool
    {
        $value = 'plain-secret-value';
        if (method_exists(LogOperation::class, 'maskInputArray')) {
            return (LogOperation::maskInputArray([$name => $value], 'admin/system')[$name] ?? null) === $value;
        }
        $method = new \ReflectionMethod(LogOperation::class, 'hidePasswords');
        $method->setAccessible(true);
        return strpos(strval($method->invoke(new LogOperation(), json_encode([$name => $value]))), $value) !== false;
    }

    public function testEverySecretInputIsMasked(): void
    {
        config(['exment.operation_log.mask_columns' => [], 'exment.operation_log.mask_columns_by_uri' => []]);
        $names = static::secretInputs();
        $this->assertArrayHasKey('system_mail_password', $names, 'the inputs are found: ' . implode(', ', array_keys($names)));
        $kept = [];
        foreach ($names as $name => $where) {
            if (static::kept($name)) {
                $kept[] = "$name ($where)";
            }
        }
        $this->assertSame([], $kept, 'secret inputs kept in the operation log');
    }
}
