<?php

namespace Exceedone\Exment\Services\SystemRequire;

use Exceedone\Exment\Enums\SystemRequireResult;
use Exceedone\Exment\Enums\SystemRequireCalledType;
use Illuminate\Support\Collection;

/**
 * System require check base
 */
class SystemRequireList
{
    // @phpstan-ignore-next-line
    protected $items = [];

    // @phpstan-ignore-next-line
    protected static $requireClassesCommand = [
        PhpVersion::class,
        MemorySize::class,
        MaxInputVars::class,
        FileUploadSize::class,
        TimeoutTime::class,
        FilePermission::class,
        Composer::class,
        BackupRestore::class,
    ];

    // @phpstan-ignore-next-line
    protected static $requireClassesWeb = [
        PhpVersion::class,
        MemorySize::class,
        MaxInputVars::class,
        FileUploadSize::class,
        TimeoutTime::class,
        FilePermission::class,
        Composer::class,
        BackupRestore::class,
    ];

    // @phpstan-ignore-next-line
    protected static $requireClassesInstallWeb = [
        PhpVersion::class,
        MemorySize::class,
        MaxInputVars::class,
        FileUploadSize::class,
        TimeoutTime::class,
        FilePermissionInstaller::class,
        Composer::class,
        BackupRestore::class,
    ];


    /**
     * The tuning advice (ISS00414). Shown on the tuning page, on the install screen
     * and by exment:checkrequire, apart from the requirements: it never blocks the install.
     *
     * @var array<class-string>
     */
    protected static $tuningClasses = [
        Tuning\OpcacheTuning::class,
        Tuning\PhpVersionTuning::class,
        Tuning\AppDebugTuning::class,
        Tuning\ConfigCacheTuning::class,
        Tuning\ComposerAutoloadTuning::class,
        Tuning\ExmentCacheTuning::class,
        Tuning\CacheDriverTuning::class,
        // a name of .env the configuration does not use (CACHE_STORE / CACHE_DRIVER and the like)
        Tuning\EnvNamesTuning::class,
        Tuning\QueueTuning::class,
        Tuning\DebugLogTuning::class,
        // the level of the application log (LOG_LEVEL)
        Tuning\LogLevelTuning::class,
        // the size of the logs (ISS02839)
        Tuning\LogSizeTuning::class,
        Tuning\SearchIndexTuning::class,
        Tuning\DashboardCacheTuning::class,
        // what was found slow on a server (ISS02823)
        Tuning\ScheduleTuning::class,
        Tuning\PhpFpmTuning::class,
        Tuning\RouteCacheTuning::class,
        Tuning\FilePermissionTuning::class,
        Tuning\AssetsTuning::class,
        Tuning\SlowQueryLogTuning::class,
        Tuning\IndexMissingTuning::class,
        // number columns of large tables without their numeric index column
        Tuning\NumericIndexTuning::class,
        // the data, counted every night (ISS02927)
        Tuning\TableSizeTuning::class,
        Tuning\RevisionTuning::class,
        Tuning\DeletedRowsTuning::class,
        Tuning\AttachmentTuning::class,
        Tuning\DatabaseSettingTuning::class,
        Tuning\UnindexedColumnTuning::class,
        Tuning\HeavyViewTuning::class,
    ];

    // @phpstan-ignore-next-line
    protected static function getRequireClasses(string $systemRequireCalledType)
    {
        switch ($systemRequireCalledType) {
            case SystemRequireCalledType::COMMAND:
                return static::$requireClassesCommand;
            case SystemRequireCalledType::INSTALL_WEB:
                return static::$requireClassesInstallWeb;
            case SystemRequireCalledType::WEB:
                return static::$requireClassesWeb;
            case SystemRequireCalledType::TUNING:
                return static::$tuningClasses;
        }

        return static::$requireClassesCommand;
    }


    // @phpstan-ignore-next-line
    public function setItem($item)
    {
        $this->items[] = $item;
        return $this;
    }


    // @phpstan-ignore-next-line
    public function getItems()
    {
        return $this->items;
    }


    public function hasResultWarning(): bool
    {
        return collect($this->items)->contains(function ($item) {
            return $item->checkResult() == SystemRequireResult::WARNING;
        });
    }
    public function hasResultNg(): bool
    {
        return collect($this->items)->contains(function ($item) {
            return $item->checkResult() == SystemRequireResult::NG;
        });
    }

    /**
     * Get require objects.
     *
     * @param string $systemRequireCalledType
     * @return SystemRequireList
     */
    public static function make(string $systemRequireCalledType): SystemRequireList
    {
        $result = new self();

        $classes = static::getRequireClasses($systemRequireCalledType);
        foreach ($classes as $className) {
            $obj = new $className();
            // @phpstan-ignore-next-line
            $obj->systemRequireCalledType($systemRequireCalledType);

            $result->setItem($obj);
        }

        return $result;
    }
}
