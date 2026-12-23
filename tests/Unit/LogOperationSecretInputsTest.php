<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Middleware\LogOperation;
use Exceedone\Exment\Model\Define;
use Tests\TestCase;

/**
 * Every secret input of every page is masked in the operation log, without the lists of the config (a site keeps its
 * own config/exment.php, which may not have them or may have shortened them): the password inputs of the pages
 * (->password, ->encpassword), the text inputs and the addresses whose name says it is a secret, the system settings
 * of the type password and the hidden inputs whose name says it is a secret. A new input that is not masked makes
 * this test fail. And no value of a secret is left in the log, whatever characters it has.
 */
class LogOperationSecretInputsTest extends TestCase
{
    /**
     * not secrets: the flag "reset the password" (value "1"), the key name of a mail template, the public key of
     * reCAPTCHA, the limit of the tokens of an AI, the attribute of LDAP that is searched (a name such as "uid")
     */
    protected const NOT_SECRETS = [
        '_token', 'reset_password', 'mail_key_name', 'cost_max_output_tokens', 'recaptcha_site_key', 'ldap_search_key',
    ];

    /** the names that are secrets on one page only: a page where they are masked */
    protected const PAGE_ONLY = [
        'secret' => 'admin/api_setting/1/edit',
        'client_api_key' => 'admin/api_setting/1',
        'client_secret' => 'admin/oauth/token',
        'api_key' => 'admin/oauth/token',
        'token' => 'admin/auth/reset/abc',
    ];

    /** a page that is not a settings page: a table of the customer */
    protected const DATA_PAGE = 'admin/data/customer_table/1';

    /**
     * @return array<string, string> name (with dots for an array) => where it was found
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
                '/->(?:enc)?password\(\s*[\'"]([A-Za-z0-9_.]+)[\'"]/i',
                '/->(?:text|textarea)\(\s*[\'"]([A-Za-z0-9_.]*(?:secret|token|password|privatekey|_key(?![a-z]))[A-Za-z0-9_.]*)[\'"]/i',
                '/->url\(\s*[\'"]([A-Za-z0-9_.]*(?:webhook|secret|token)[A-Za-z0-9_.]*)[\'"]/i',
                '/->hidden\(\s*[\'"]([A-Za-z0-9_.]*(?:secret|token|password|_key)[A-Za-z0-9_.]*)[\'"]/i',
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

    /**
     * The input of a form with the value at the name (a dotted name is an array).
     *
     * @param mixed $value
     * @return array<mixed>
     */
    protected static function input(string $name, $value): array
    {
        $input = $value;
        foreach (array_reverse(explode('.', $name)) as $part) {
            $input = [$part => $input];
        }
        return $input;
    }

    /**
     * The text the operation log keeps for an input.
     *
     * @param array<mixed> $input
     */
    protected static function logged(array $input, string $path): string
    {
        if (!method_exists(LogOperation::class, 'maskInputArray')) {
            // a text of JSON, masked by hidePasswords()
            $method = new \ReflectionMethod(LogOperation::class, 'hidePasswords');
            $method->setAccessible(true);
            return strval($method->invoke(new LogOperation(), json_encode($input)));
        }
        return strval(json_encode(LogOperation::maskInputArray($input, $path)));
    }

    /** the page where the name is checked */
    protected static function pageOf(string $name): string
    {
        return static::PAGE_ONLY[explode('.', $name)[0]] ?? static::DATA_PAGE;
    }

    public function testEverySecretInputIsMasked(): void
    {
        config(['exment.operation_log.mask_columns' => [], 'exment.operation_log.mask_columns_by_uri' => []]);
        $names = static::secretInputs();
        $this->assertArrayHasKey('system_mail_password', $names, 'the inputs are found: ' . implode(', ', array_keys($names)));
        $kept = [];
        foreach ($names as $name => $where) {
            if (strpos(static::logged(static::input($name, 'plain-secret-value'), static::pageOf($name)), 'plain-secret-value') !== false) {
                $kept[] = "$name ($where)";
            }
        }
        $this->assertSame([], $kept, 'secret inputs kept in the operation log');
    }

    /** The names of one page only stay as they are on the other pages (a column of a table may have the name). */
    public function testTheNamesOfOnePageStayOnTheOtherPages(): void
    {
        config(['exment.operation_log.mask_columns' => [], 'exment.operation_log.mask_columns_by_uri' => []]);
        foreach (array_keys(static::PAGE_ONLY) as $name) {
            $this->assertStringNotContainsString('plain-value', static::logged([$name => 'plain-value'], static::PAGE_ONLY[$name]), $name);
            $this->assertStringContainsString('plain-value', static::logged([$name => 'plain-value'], static::DATA_PAGE), $name);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected static function hardValues(): array
    {
        return [
            'quotation mark' => 'Abc"SECRETPART',
            'backslash' => 'Abc\\SECRETPART',
            'backslash and quotation mark' => 'Abc\\"SECRETPART',
            'apostrophe' => "Abc'SECRETPART",
            'line break' => "Abc\nSECRETPART\r\n",
            'japanese' => 'パスワード秘密SECRETPART',
            'braces' => '{SECRETPART}',
            'end of an item' => '"}, {"SECRETPART',
            'control character' => "Abc\x01\x1fSECRETPART",
            'emoji' => "Abc\u{1F511}SECRETPART",
            'ending in a backslash' => 'SECRETPART\\',
            'long' => str_repeat('SECRETPART', 20000),
        ];
    }

    /** No part of the value is left, the JSON is still valid, the items after it are still there. */
    public function testNoPartOfAValueIsLeft(): void
    {
        foreach (static::hardValues() as $label => $value) {
            $forms = [
                'plain' => ['name' => 'before', 'password' => $value, 'after' => 'kept-after'],
                'nested' => ['value' => ['password' => $value, 'after' => 'kept-after']],
                'rows' => ['rows' => [['password' => 'x', 'after' => 'kept-after'], ['password' => $value, 'after' => 'kept-after']]],
                'secret as an array' => ['password' => [$value, ['deep' => $value]], 'after' => 'kept-after'],
                'settings page' => ['system_mail_password' => $value, 'saml_sp_privatekey' => $value, 'after' => 'kept-after'],
            ];
            foreach ($forms as $form => $input) {
                $logged = static::logged($input, 'admin/system');
                $this->assertStringNotContainsString('SECRETPART', $logged, "$label / $form");
                $this->assertIsArray(json_decode($logged, true), "$label / $form: valid JSON");
                $this->assertStringContainsString('kept-after', $logged, "$label / $form: the items after it");
                if (method_exists(LogOperation::class, 'hidePasswords')) {
                    $method = new \ReflectionMethod(LogOperation::class, 'hidePasswords');
                    $method->setAccessible(true);
                    $text = strval($method->invoke(new LogOperation(), json_encode($input)));
                    $this->assertStringNotContainsString('SECRETPART', $text, "$label / $form (hidePasswords)");
                    $this->assertStringContainsString('kept-after', $text, "$label / $form (hidePasswords)");
                }
            }
        }
    }
}
