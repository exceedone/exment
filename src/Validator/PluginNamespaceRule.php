<?php

namespace Exceedone\Exment\Validator;

use Illuminate\Contracts\Validation\Rule;
use Exceedone\Exment\Storage\Disk\DiskServiceItem;

/**
 * PluginNamespaceRule.
 * Check namespace rule.
 */
class PluginNamespaceRule implements Rule
{
    /**
     * Top level folders whose PHP files are loaded by Laravel by path, not by
     * class name, so they must not declare a plugin namespace:
     *   resources - lang files and views are plain "return [...]" arrays
     *   database  - migrations and seeders are resolved by the migrator
     *   templates - Exment template definitions and their helper scripts
     *
     * Checking them would reject a correctly built plugin.
     */
    private const NON_NAMESPACED_DIRECTORIES = ['resources', 'database', 'templates'];

    // @phpstan-ignore-next-line
    protected $errors = [];

    /**
     * The PHP files that could not be read.
     *
     * @var string[]
     */
    protected $unreadable = [];

    /**
     *
     * @var DiskServiceItem
     */
    protected $tmpDiskItem;
    /**
     *
     * @var string
     */
    protected $basePath;

    public function __construct(DiskServiceItem $tmpDiskItem, string $basePath)
    {
        $this->tmpDiskItem = $tmpDiskItem;
        $this->basePath = $basePath;
    }

    /**
     * Check Validation
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @return bool
     */
    public function passes($attribute, $value)
    {
        // get all files
        $disk = $this->tmpDiskItem->disk();
        $files = $disk->allFiles($this->basePath);
        foreach ($files as $file) {
            $pathinfo = pathinfo($file);
            // check php(not contains blade.php)
            if (!isMatchString(array_get($pathinfo, 'extension'), 'php')) {
                continue;
            }
            if (strpos(array_get($pathinfo, 'basename'), 'blade.php') !== false) {
                continue;
            }

            // define namespace
            $basePath = path_ltrim($file, $this->basePath);
            $baseName = array_get($pathinfo, 'basename');
            $dirPath = path_rtrim($basePath, $baseName);

            // get namespace
            $namespaces = array_filter(explode('/', \Exment::replaceBackToSlash($dirPath)));

            $topDirectory = strtolower((string)reset($namespaces));
            if (in_array($topDirectory, self::NON_NAMESPACED_DIRECTORIES, true)) {
                continue;
            }

            array_unshift($namespaces, "App", "Plugins", pascalize($value));

            $namespace = "namespace +" . implode("\\\\", $namespaces);

            // read php file
            $phpFile = $disk->get($file);
            if (!is_string($phpFile)) {
                // not readable (a name the disk cannot reach, such as one with "\" in it):
                // said as a message, not an error page
                $this->unreadable[] = $basePath;
                continue;
            }

            if ($this->isEncodedPhpFile($phpFile)) {
                continue;
            }
            // find namespace. and not match, set errors file name.
            if (!preg_match('/' . $namespace . '/u', $phpFile)) {
                $this->errors[] = $basePath;
            }
        }

        return count($this->errors) == 0 && count($this->unreadable) == 0;
    }

    /**
     * get validation error message
     *
     * @return string
     */
    public function message()
    {
        if (count($this->unreadable) > 0) {
            return exmtrans('plugin.error.file_unreadable', ['files' => implode(exmtrans('common.separate_word'), $this->unreadable)]);
        }
        $classes = implode(exmtrans('common.separate_word'), $this->errors);
        return exmtrans('plugin.error.class_wrongnamespace', ['classes' => $classes]);
    }

    /**
     * Detect ionCube encoded PHP file.
     * @param string $content
     * @return bool
     */
    protected function isEncodedPhpFile(string $content): bool
    {
        if (strlen($content) === 0) {
            return false;
        }
        if (strpos($content, "extension_loaded('ionCube Loader')") === false) {
            return false;
        }
        if (!preg_match('/\?>\s*\r?\n([A-Za-z0-9+\/]{60,}\r?\n){3,}/s', $content)) {
            return false;
        }

        return true;
    }
}
