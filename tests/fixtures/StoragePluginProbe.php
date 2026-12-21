<?php

namespace App\Plugins\ExmentStorageProbe;

use Exceedone\Exment\Services\Storage\NewTableStorage;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;

/**
 * A class in the namespace of the plugins, for the tests of the storage of the tables a plugin creates
 * (NewTableStorage::calledFromPlugin, ISS00064 D-7): as a plugin's setup does, it imports a template.
 */
class StoragePluginProbe
{
    public static function calledFromPlugin(): bool
    {
        return NewTableStorage::calledFromPlugin();
    }

    public static function callingPluginNamespace(): ?string
    {
        return NewTableStorage::callingPluginNamespace();
    }

    /**
     * @param array<string, mixed> $json
     */
    public static function import(array $json, ?string $mode = null): void
    {
        $importer = new TemplateImporter();
        if (!is_null($mode)) {
            $importer->setStorageMode($mode);
        }
        $importer->import($json, false, true);
    }
}
