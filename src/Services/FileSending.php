<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Model\File;

/**
 * The files whose content is always sent from here (by PHP), never by an address of the storage: an
 * application on Exment registers a rule for them. Every way that gives out a file asks
 * fromHere(): FileController::downloadFile() (the pages, the API, the public forms) and
 * FileController::signedUrl().
 *
 *   FileSending::fromHereWhen('my_files', function (File $file) {
 *       return $file->parent_type === 'my_table';
 *   });
 */
class FileSending
{
    /**
     * @var array<string, callable> function (File $file): bool
     */
    protected static $rules = [];

    /**
     * Add a rule: true for a file that is sent from here only. The same name replaces the rule.
     */
    public static function fromHereWhen(string $name, callable $rule): void
    {
        static::$rules[$name] = $rule;
    }

    /**
     * For the tests: the rule of a name (null: all). The rules go away in no other way: no reset of
     * another registry touches them.
     */
    public static function forget(?string $name = null): void
    {
        if (is_null($name)) {
            static::$rules = [];
            return;
        }
        unset(static::$rules[$name]);
    }

    /**
     * Whether a file is sent from here only. A rule that fails counts as true: rather sent from here
     * than an address given out by mistake.
     */
    public static function fromHere(File $file): bool
    {
        foreach (static::$rules as $name => $rule) {
            try {
                if (call_user_func($rule, $file)) {
                    return true;
                }
            } catch (\Throwable $e) {
                // no name and no address of the file in the log
                \Log::error("[Exment] the rule '$name' of the files sent from here failed (" . get_class($e) . '): the file is sent from here.');
                return true;
            }
        }
        return false;
    }
}
