<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Middleware\LogOperation;
use Exceedone\Exment\Model\Define;
use Tests\TestCase;

/**
 * Every secret input of every page is masked in the operation log when "keep the input in the logs" is on: the names
 * of all the password inputs of the pages (->password('...') in the sources), the system settings of the type
 * password (Define::SYSTEM_SETTING_NAME_VALUE), and the hidden inputs whose name says it is a secret. A new input that
 * is not in the list makes this test fail.
 */
class LogOperationSecretInputsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Exceedone\Exment\Services\LogManagement\LogPrivacy::$storeInput = true;
    }

    protected function tearDown(): void
    {
        \Exceedone\Exment\Services\LogManagement\LogPrivacy::$storeInput = null;
        parent::tearDown();
    }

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
            // the password inputs of the forms (->password, ->encpassword)
            if (preg_match_all('/->(?:enc)?password\(\s*[\'"]([A-Za-z0-9_]+)[\'"]/i', $source, $m)) {
                foreach ($m[1] as $name) {
                    $names[$name] = $where;
                }
            }
            // the text inputs whose name says it is a secret (a key pasted as text: the private key of SAML)
            if (preg_match_all('/->(?:text|textarea)\(\s*[\'"]([A-Za-z0-9_]*(?:secret|token|password|privatekey)[A-Za-z0-9_]*)[\'"]/i', $source, $m)) {
                foreach ($m[1] as $name) {
                    if (!in_array($name, ['cost_max_output_tokens'], true)) {
                        $names[$name] = $where;
                    }
                }
            }
            // the hidden inputs whose name says it is a secret
            if (preg_match_all('/->hidden\(\s*[\'"]([A-Za-z0-9_]*(?:secret|token|password|_key)[A-Za-z0-9_]*)[\'"]/i', $source, $m)) {
                foreach ($m[1] as $name) {
                    if ($name !== '_token') {
                        $names[$name] = $where;
                    }
                }
            }
        }
        // the system settings of the type password
        foreach (Define::SYSTEM_SETTING_NAME_VALUE as $name => $setting) {
            if (($setting['type'] ?? null) === 'password') {
                $names[strval($name)] = 'Define::SYSTEM_SETTING_NAME_VALUE';
            }
        }
        // a name made with the provider (ai_key_new_ . $provider): each provider
        foreach (array_keys($names) as $name) {
            if (str_ends_with($name, '_')) {
                $where = $names[$name];
                unset($names[$name]);
                if ($name !== 'ai_key_new_') {
                    $names[$name . '(unknown end)'] = $where;
                    continue;
                }
                foreach (\Exceedone\Exment\Services\Ai\AiProviders::PROVIDERS as $provider) {
                    $names[$name . $provider] = $where;
                }
            }
        }
        // hidden inputs found by their name that are no secrets: the flag "reset the password" (its value is "1") and
        // the key name of a mail template
        foreach (['reset_password', 'mail_key_name'] as $notSecret) {
            unset($names[$notSecret]);
        }
        ksort($names);
        return $names;
    }

    public function testEverySecretInputIsMasked(): void
    {
        // without the list of the config: a site keeps its own config/exment.php (the list of the package is not there)
        config(['exment.operation_log.mask_columns' => [], 'exment.operation_log.mask_columns_by_uri' => []]);
        $names = static::secretInputs();
        $this->assertGreaterThan(5, count($names), 'the inputs were found: ' . implode(', ', array_keys($names)));
        $this->assertArrayHasKey('meili_key_new', $names, 'the input of the settings page of the search engine is found');
        $notMasked = [];
        foreach ($names as $name => $where) {
            foreach (['admin/system', 'admin/meili_setting', 'admin/auth/setting'] as $path) {
                $masked = LogOperation::maskInputArray([$name => 'plain-secret-value'], $path);
                if (($masked[$name] ?? null) === 'plain-secret-value') {
                    $notMasked[] = "$name ($where) on $path";
                }
            }
        }
        $this->assertSame([], $notMasked, 'secret inputs kept in the operation log');
    }

    /** The key of the search engine with a site that has its own config/exment.php (no mask_columns of its own). */
    public function testTheKeyOfTheSearchEngineWithoutTheConfig(): void
    {
        config(['exment.operation_log.mask_columns' => []]);
        foreach (['meili_key', 'meili_key_new'] as $name) {
            $this->assertNotSame('k-123', LogOperation::maskInputArray([$name => 'k-123'], 'admin/meili_setting')[$name] ?? null, $name);
        }
    }
}
