<?php

namespace Exceedone\Exment\Services\Plugin;

use ExmentAdminCore\Admin\Facades\Admin;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Enums\PluginType;
use Exceedone\Exment\Storage\Disk\PluginDiskService;
use Exceedone\Exment\Validator\PluginTypeRule;
use Exceedone\Exment\Validator\PluginNamespaceRule;
use Exceedone\Exment\Validator\PluginRequirementRule;
use Exceedone\Exment\Services\Storage\PluginValueNotices;
use Exceedone\Exment\Services\TemplateImportExport;
use Exceedone\Exment\Services\ZipService;
use Exceedone\Exment\Services\PluginDistribution\ReleaseVerifier;
use Exceedone\Exment\Storage\Disk\DiskServiceItem;
use ZipArchive;
use File;
use Validator;

/**
 * Plugin Installer
 */
class PluginInstaller
{
    /**
     * Upload plugin (call from display)
     */
    // @phpstan-ignore-next-line
    public static function uploadPlugin($uploadFile)
    {
        try {
            $diskService = new PluginDiskService();
            $tmpDiskItem = $diskService->tmpDiskItem();

            // store uploaded file and get tmp path
            $tmpdir = $tmpDiskItem->dirName();
            // $tmpfolderpath = path_join($tmpdir, short_uuid());
            $tmpfolderfullpath = $tmpDiskItem->dirFullPath();
            $pluginFileBasePath = null;

            // store file
            $filename = $tmpDiskItem->disk()->put($tmpdir, $uploadFile);
            $fullpath = $tmpDiskItem->disk()->path($filename);

            // open zip file
            $zip = new ZipArchive();
            //Define variable like flag to check exitsed file config (config.json) before extract zip file
            // An empty file "opens" as a zip (deprecated in PHP 8), so it is checked first.
            $res = (@filesize($fullpath) ?: 0) > 0 ? $zip->open($fullpath) : ZipArchive::ER_NOZIP;
            if ($res !== true) {
                // Every call below - numFiles, extractTo, even close - raises a
                // ValueError on an unopened archive, so a corrupt upload used to
                // surface as a stack trace instead of a message.
                $tmpDiskItem->disk()->delete($filename);

                return back()->with('errorMess', exmtrans('plugin.error.zip_broken'));
            }

            // A zip without entries, or with data that does not match its CRC (a broken or cut
            // download): extractTo() would write the broken data without an error.
            if (ZipService::isBrokenZip($zip)) {
                $zip->close();
                $tmpDiskItem->disk()->delete($filename);

                return back()->with('errorMess', exmtrans('plugin.error.zip_broken'));
            }

            $zipEntryError = ZipService::validateZipEntries($zip);
            if ($zipEntryError !== null) {
                $zip->close();
                $tmpDiskItem->disk()->delete($filename);
                return back()->with('errorMess', $zipEntryError);
            }

            // Validate all ZIP entries for path traversal BEFORE extracting.
            // Prevents ZIP Slip: an attacker cannot write files outside $tmpfolderfullpath.
            static::validateZipEntries($zip);

            //Get folder into zip file
            //Check existed file config (config.json)
            // A plugin that ships templates contains more than one config.json
            // (its own, plus one per template folder). The plugin's own file is
            // always the shallowest, so pick that rather than whichever entry
            // the archive happens to list first.
            $statname = null;
            $configDepth = null;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = $zip->getNameIndex($i);
                if ($entryName === false) {
                    continue;
                }
                // "\" between the folders (a zip made by Compress-Archive of PowerShell 5.1)
                $entryName = ZipService::normalizeEntryName($entryName);
                if (basename($entryName) !== 'config.json') {
                    continue;
                }

                $depth = substr_count($entryName, '/');
                if (isset($configDepth) && $depth >= $configDepth) {
                    continue;
                }

                $configDepth = $depth;
                $statname = $entryName;
            }

            // a zip without config.json: no plugin to install (the answer used to be empty, a blank page)
            if (!isset($statname)) {
                $zip->close();
                $tmpDiskItem->disk()->delete($filename);

                return back()->with('errorMess', exmtrans('plugin.error.no_config'));
            }

            if (!ZipService::extractNormalized($zip, $tmpfolderfullpath)) {
                $zip->close();
                $tmpDiskItem->disk()->delete($filename);
                return back()->with('errorMess', exmtrans('error.failure_import_file'));
            }

            $config_path = path_join($tmpfolderfullpath, $statname);

            // get dirname
            $dirname = pathinfo($statname, PATHINFO_DIRNAME);

            // if dirname is '.', $pluginFileBasePath is $tmpfolderpath
            if ($dirname == '.') {
                $pluginFileBasePath = $tmpdir;
            }
            // else, $pluginFileBasePath is join $dirname
            else {
                $pluginFileBasePath = path_join($tmpdir, $dirname);
            }

            // remove zip
            if (!is_nullorempty($zip)) {
                $zip->close();
            }
            // delete zip
            $tmpDiskItem->disk()->delete($filename);

            return static::copySavePlugin($config_path, $pluginFileBasePath, $diskService);
        } catch (\Exception $ex) {
            throw $ex;
        } finally {

            // delete zip
            if (isset($diskService)) {
                $diskService->deleteTmpDirectory();
            }
        }
    }

    /**
     * Validate all entries in a ZipArchive before extraction.
     *
     * Throws RuntimeException if any entry contains a path traversal sequence ('..')
     * or is an absolute path, preventing ZIP Slip attacks.
     *
     * @param ZipArchive $zip
     * @throws \RuntimeException
     */
    protected static function validateZipEntries(ZipArchive $zip): void
    {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entryName = $zip->getNameIndex($i);
            if ($entryName === false) {
                continue;
            }
            // Reject path traversal sequences.
            if (strpos($entryName, '..') !== false) {
                throw new \RuntimeException('Invalid ZIP entry detected (path traversal): ' . $entryName);
            }
            // Reject absolute Unix paths ('/...') and Windows drive paths ('C:\...').
            if (substr($entryName, 0, 1) === '/' || (strlen($entryName) > 1 && $entryName[1] === ':')) {
                throw new \RuntimeException('Invalid ZIP entry detected (absolute path): ' . $entryName);
            }
        }
    }

    /**
     * Import the templates shipped inside a plugin.
     *
     * $keepExisting is set when the plugin is already installed. Without it a
     * plugin update overwrites every table, view, form and role the template
     * declares, silently discarding whatever the administrator changed since
     * the first install. On a first install there is nothing to keep, so the
     * template is written as shipped.
     *
     * @param string $pluginFileBasePath
     * @param PluginDiskService $diskService
     * @param array $json plugin config.json
     * @param bool $keepExisting
     * @return bool
     */
    // @phpstan-ignore-next-line
    public static function templateInstall($pluginFileBasePath, PluginDiskService $diskService, array $json, bool $keepExisting = false)
    {
        // If temlates not install, return true
        if (!boolval(array_get($json, "templates"))) {
            return true;
        }

        $tmpDiskItem = $diskService->tmpDiskItem();
        $directories = static::getTemplateDirectories($pluginFileBasePath, $diskService, $tmpDiskItem);

        // the tables of a plugin are JSON unless its config.json says "storage_column_ready": true (ISS00064 D-7), and
        // keep the JSON copy unless it also says "storage_physical_only_ready": true (PhysicalOnlyDefault)
        $importer = (new TemplateImportExport\TemplateImporter())
            ->setStorageMode(\Exceedone\Exment\Services\Storage\NewTableStorage::forPluginConfig($json))
            ->setPhysicalOnly(\Exceedone\Exment\Services\Storage\PhysicalOnlyDefault::forPluginConfig($json))
            ->setCreatorPlugin(is_nullorempty(array_get($json, 'uuid')) ? null : strval(array_get($json, 'uuid')));

        foreach ($directories as $directory) {
            if (false === $importer->uploadTemplateWithPlugin($tmpDiskItem, $directory, $keepExisting)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Run migrations shipped inside a plugin.
     *
     * Exment templates already create custom tables, so this is only for the
     * rare plugin that needs a real table of its own - typically because it
     * runs aggregate queries that a custom table's JSON value column cannot
     * serve efficiently.
     *
     * Laravel's migration repository makes this idempotent, so reinstalling
     * or updating a plugin re-runs nothing. No new trust is granted here: a
     * plugin archive already contains PHP that Exment executes, so an
     * administrator uploading one is trusting it with the database anyway.
     *
     * @param Plugin $plugin
     * @return bool false when a migration failed
     */
    public static function migrationInstall(Plugin $plugin): bool
    {
        try {
            $dir = path_join($plugin->getLocalFullPath(), 'database', 'migrations');
        } catch (\Throwable $e) {
            return true;
        }

        if (!\File::exists($dir) || empty(\File::glob(path_join($dir, '*.php')))) {
            return true;
        }

        try {
            \Artisan::call('migrate', [
                '--path' => $dir,
                '--realpath' => true,
                '--force' => true,
            ]);
            return true;
        } catch (\Throwable $e) {
            \Log::error('Plugin migration failed for ' . $plugin->plugin_name . ': ' . $e->getMessage());
            return false;
        }
    }

    /**
     * GetTemplateDirectories.
     * Support these paths.
     * (1)templates
     *        config.json
     *        lang
     * (2)templates
     *            template1
     *                config.json
     *                lang
     *            template2
     *                config.json
     *                lang
     * @param string  $pluginFileBasePath
     * @param PluginDiskService $diskService
     * @return array
     */
    // @phpstan-ignore-next-line
    protected static function getTemplateDirectories(string $pluginFileBasePath, PluginDiskService $diskService, $tmpDiskItem): array
    {
        $result = [];
        $checkFunc = function ($directory, &$result) use ($tmpDiskItem) {
            $config_path = path_join($directory, "config.json");
            if ($tmpDiskItem->disk()->exists($config_path)) {
                $result[] = $directory;
            }
        };

        // check current dir
        $checkFunc("$pluginFileBasePath/templates", $result);

        $directories = $tmpDiskItem->disk()->directories("$pluginFileBasePath/templates");
        foreach ($directories as $directory) {
            $checkFunc($directory, $result);

            // // get sub directory
            // $subDirectories = $tmpDiskItem->disk()->directories($directory);
            // foreach($subDirectories as $subDirectory){
            //     $checkFunc($subDirectory, $result);
            // }
        }

        return $result;
    }

    // @phpstan-ignore-next-line
    public static function copySavePlugin($config_path, $pluginFileBasePath, ?PluginDiskService $diskService = null)
    {
        if (!$diskService) {
            $diskService = new PluginDiskService();
        }
        $tmpDiskItem = $diskService->tmpDiskItem();

        // get config.json
        $json = json_decode_ex(File::get($config_path), true);

        //If $json nothing, then delete folder extracted, return admin/plugin with error message 'config.json wrong'
        // (a json that is not an object, such as a number or a text, is wrong too: the validator needs an array)
        if (!is_array($json) || count($json) === 0) {
            return back()->with('errorMess', exmtrans('common.message.wrongconfig'));
        } else {
            //Validate json file with fields require
            $checkRuleConfig = static::checkRuleConfigFile($json, $tmpDiskItem, $pluginFileBasePath);
            // a theme (ISS03011): its theme.json, its views and its variables before it is installed
            if ($checkRuleConfig === true && static::isTheme($json)) {
                $problems = \Exceedone\Exment\Services\Site\Theme::checkFolder(dirname($config_path));
                if (count($problems) > 0) {
                    $checkRuleConfig = implode("\r\n", $problems);
                }
            }
            if ($checkRuleConfig === true) {
                //Check if the name of the plugin has existed
                $plugineExistByName = Plugin::getPluginByName(array_get($json, 'plugin_name'));
                //Check if the uuid of the plugin has existed
                $plugineExistByUUID = Plugin::getPluginByUUID(array_get($json, 'uuid'));

                // Already installed: keep whatever the administrator changed
                // since the first install instead of resetting it.
                $isPluginUpdate = !is_null($plugineExistByName) && !is_null($plugineExistByUUID);

                $templateInstall = static::templateInstall($pluginFileBasePath, $diskService, $json, $isPluginUpdate);
                if ($templateInstall === false) {
                    return back()->with('errorMess', exmtrans('common.message.template_error'));
                }

                //If json pass validation, prepare data to do continue
                $plugin = static::prepareData($json);
                // the titles of its entry of the menu in the languages of the plugin (a plugin that is
                // installed: its files are not read for one refused below)
                if ($isPluginUpdate || (is_null($plugineExistByName) && is_null($plugineExistByUUID))) {
                    $plugin->options = PluginMenuNames::options(
                        is_array($plugin->options) ? $plugin->options : [],
                        PluginMenuNames::read(dirname($config_path), $json)
                    );
                }
                //Make path of folder where contain plugin with name is plugin's name
                $pluginFolder = $plugin->getPath();
                $diskService->initDiskService($plugin);

                //If both name and uuid existed, update data for this plugin
                if ($isPluginUpdate) {
                    // Upload to S3 first — if it fails, do NOT save to DB
                    try {
                        static::copyPluginNameFolder($plugin, $json, $pluginFolder, $pluginFileBasePath, $diskService);
                    } catch (\Throwable $e) {
                        \Log::error('PluginInstaller: upload failed for plugin [' . ($plugin->plugin_name ?? '') . ']: ', [
                            'e' => $e,
                            'trace' => $e->getTraceAsString(),
                        ]);
                        return back()->with('errorMess', exmtrans('plugin.error.upload_storage_failed'));
                    }
                    $plugin->saveOrFail();
                    // the files are there now (the row was saved after them)
                    \Exceedone\Exment\Services\Features::forgetPluginsCache();
                    static::applyMenuNames($plugin);
                    if (false === static::migrationInstall($plugin)) {
                        return back()->with('errorMess', exmtrans('plugin.error.migration_error'));
                    }
                    admin_toastr(exmtrans('common.message.success_execute'));
                    // SQL of the plugin on the JSON of a table that keeps its values in typed columns only: told, not stopped
                    PluginValueNotices::warn($plugin, dirname($config_path));
                    return back();
                }
                //If both name and uuid does not existed, save new record to database, change name folder with plugin name then return success
                elseif (is_null($plugineExistByName) && is_null($plugineExistByUUID)) {
                    // Upload to S3 first — if it fails, do NOT save to DB
                    try {
                        static::copyPluginNameFolder($plugin, $json, $pluginFolder, $pluginFileBasePath, $diskService);
                    } catch (\Throwable $e) {
                        \Log::error('PluginInstaller: upload failed for plugin [' . ($plugin->plugin_name ?? '') . ']: ', [
                            'e' => $e,
                            'trace' => $e->getTraceAsString(),
                        ]);
                        return back()->with('errorMess', exmtrans('plugin.error.upload_storage_failed'));
                    }
                    $plugin->save();
                    // the files are there now (the row was saved after them)
                    \Exceedone\Exment\Services\Features::forgetPluginsCache();
                    static::applyMenuNames($plugin);
                    if (false === static::migrationInstall($plugin)) {
                        return back()->with('errorMess', exmtrans('plugin.error.migration_error'));
                    }
                    admin_toastr(exmtrans('common.message.success_execute'));
                    // SQL of the plugin on the JSON of a table that keeps its values in typed columns only: told, not stopped
                    PluginValueNotices::warn($plugin, dirname($config_path));
                    return back();
                }

                //If name has existed but uuid does not existed, then delete folder and return error with message
                elseif (!is_null($plugineExistByName) && is_null($plugineExistByUUID)) {
                    return back()->with('errorMess', exmtrans('plugin.error.samename_plugin'));
                }
                //If uuid has existed but name does not existed, then delete folder and return error with message
                elseif (is_null($plugineExistByName) && !is_null($plugineExistByUUID)) {
                    return back()->with('errorMess', exmtrans('plugin.error.wrongname_plugin'));
                }
                //rename folder without Uppercase, space, tab, ...
                else {
                    return back();
                }
            } else {
                return back()->with('errorMess', $checkRuleConfig);
            }
        }
    }

    /**
     * The entries the plugin made in the menu whose title is still the plugin's get its titles in
     * the other languages (PluginMenuNames). Never stops the install.
     */
    protected static function applyMenuNames(Plugin $plugin): void
    {
        try {
            PluginMenuNames::applyMenus($plugin);
        } catch (\Throwable $e) {
            \Log::warning('PluginInstaller: the names of the menu of [' . strval($plugin->plugin_name) . '] were not given: ' . $e->getMessage());
        }
    }

    /**
     * Whether config.json is of a plugin of the type theme.
     *
     * @param mixed $json
     */
    public static function isTheme($json): bool
    {
        $types = array_get(is_array($json) ? $json : [], 'plugin_type');
        $types = is_array($types) ? $types : explode(',', strval($types));
        return in_array('theme', array_map(function ($type) {
            return strtolower(trim(strval($type)));
        }, $types), true);
    }

    /**
     * Function validate config.json file with field required
     *
     * @param array $json
     * @param DiskServiceItem $tmpDiskItem
     * @return bool|string
     */
    // @phpstan-ignore-next-line
    protected static function checkRuleConfigFile($json, DiskServiceItem $tmpDiskItem, string $pluginFileBasePath)
    {
        // a plugin for a newer Exment: said before anything else (its type may be one this Exment does not know)
        $requiresError = static::exmentRequiresError($json);
        if (isset($requiresError)) {
            return $requiresError;
        }

        $rules = [
            'plugin_name' => ['required', new PluginNamespaceRule($tmpDiskItem, $pluginFileBasePath)],
            'plugin_type' => new PluginTypeRule(),
            'plugin_view_name' => 'required',
            'uuid' => 'required',
            'requirement' => new PluginRequirementRule(),
        ];

        //If pass validation return true, else return false
        $validator = Validator::make($json, $rules);
        if ($validator->passes()) {
            return true;
        } else {
            $messages = collect($validator->errors()->messages());
            $message = $messages->map(function ($message) {
                return $message[0];
            });
            return implode("\r\n", $message->values()->toArray());
        }
    }

    /**
     * The message when config.json asks for a version of Exment that this site does not have
     * ("exment_requires": ">=8.0.0", a Composer constraint as the plugin market uses it).
     * Before, the key was not read: such a plugin was refused for a type this Exment does not know,
     * or was installed and failed later. A release of the market is checked before by its signed
     * record (ReleaseVerifier::fits()), with the same reading of the version of this Exment.
     *
     * Not checked (null): no "exment_requires", a constraint that cannot be read, or a version of
     * this Exment that is not a release (a development checkout, "dev-..."; the branch of a release
     * candidate, "dev-rc/8.0.0-rc16", is read as its release: ReleaseVerifier::releaseVersion()).
     *
     * @param array<string, mixed> $json config.json
     * @param string|null $exmentVersion null: the version of this Exment
     * @return string|null the message, or null when the plugin may be installed
     */
    public static function exmentRequiresError(array $json, ?string $exmentVersion = null): ?string
    {
        $requires = array_get($json, 'exment_requires');
        if (!is_string($requires) || trim($requires) === '') {
            return null;
        }
        $requires = trim($requires);

        $exmentVersion = $exmentVersion ?? \Exment::version(false);
        $version = ReleaseVerifier::releaseVersion(is_string($exmentVersion) ? $exmentVersion : null);
        if (!isset($version)) {
            return null;
        }

        try {
            if (\Composer\Semver\Semver::satisfies($version, $requires)) {
                return null;
            }
        } catch (\Throwable $e) {
            return null;
        }

        return exmtrans('plugin.error.exment_requires', [
            'requires' => $requires,
            'version' => $version,
        ]);
    }

    /**
     * Function prepare data to do continue
     *
     * @param array $json
     * @return Plugin plugin object
     */
    // @phpstan-ignore-next-line
    protected static function prepareData($json)
    {
        // find or new $plugin
        $plugin = Plugin::firstOrNew(['plugin_name' => array_get($json, 'plugin_name'), 'uuid' => array_get($json, 'uuid')]);

        $plugin_type = array_get($json, 'plugin_type');
        $plugin->plugin_types = $plugin_type;

        foreach (['plugin_name', 'author', 'version', 'uuid', 'plugin_view_name', 'description'] as $key) {
            $plugin->{$key} = array_get($json, $key);
        }
        // A new plugin starts on (a batch starts off). An update keeps what the administrator
        // chose: a plugin turned off must not turn itself on again (ISS00418).
        if (!$plugin->exists) {
            $plugin->active_flg = PluginType::getEnum($plugin_type) != PluginType::BATCH;
        }
        // an application sets its own (ScreenExtensions plugin.installing)
        \Exceedone\Exment\Services\ScreenExtensions::call('plugin.installing', $plugin, $json);

        // set options
        $options = array_get($plugin, 'options', []);
        // set if exists
        foreach (['target_tables', 'export_types', 'event_triggers'] as $key) {
            if (array_key_value_exists($key, $json)) {
                $jsonval = array_get($json, $key);
                $options[$key] = stringToArray($jsonval);
            }
        }

        foreach (['all_user_enabled', 'label', 'icon', 'button_class', 'document_type', 'batch_hour', 'batch_cron', 'cdns', 'uri', 'export_description', 'command_only'] as $key) {
            if (array_key_value_exists($key, $json)) {
                $options[$key] = array_get($json, $key);
            }
        }

        // whether the tables the plugin creates may follow the storage of the site (NewTableStorage::forCallingPlugin),
        // and whether it works on a table without the JSON copy of its single-valued columns (PhysicalOnlyPlugins);
        // a key the new version no longer gives goes (null: the saving of the options would put it back)
        foreach ([\Exceedone\Exment\Services\Storage\NewTableStorage::PLUGIN_READY_KEY, \Exceedone\Exment\Services\Storage\NewTableStorage::PLUGIN_MODE_KEY,
            \Exceedone\Exment\Services\Storage\PhysicalOnlyPlugins::READY_KEY] as $key) {
            $options[$key] = array_key_exists($key, $json) ? array_get($json, $key) : null;
        }

        // if page and 'uri' is empty, set snake_case plugin_name
        if ($plugin->isPluginTypeUri() && !array_has($options, 'uri')) {
            $options['uri'] = snake_case(array_get($json, 'plugin_name'));
        }

        // the name and the description in the other languages config.json gives
        $options = static::localeOptions($json, is_array($options) ? $options : []);

        $plugin->options = $options;

        return $plugin;
    }

    /**
     * The name and the description of a plugin in each language config.json gives them
     * (plugin_view_name_en, description_vi, plugin_view_name_zh_CN...), as the options keep them:
     * name_locale_<locale> and description_locale_<locale> (NameLocales; Plugin shows them in the
     * language of the page). The ones of a version before that this one no longer gives go (null:
     * the saving of the options would put a key left out back).
     *
     * @param array<string, mixed> $json config.json
     * @param array<string, mixed> $options the options of the plugin
     * @return array<string, mixed>
     */
    public static function localeOptions(array $json, array $options): array
    {
        $namePrefix = \Exceedone\Exment\Services\NameLocales::PREFIX;
        $descriptionPrefix = \Exceedone\Exment\Services\NameLocales::fieldKey('description', '');
        foreach (array_keys($options) as $key) {
            if (str_starts_with(strval($key), $namePrefix) || str_starts_with(strval($key), $descriptionPrefix)) {
                $options[$key] = null;
            }
        }
        foreach ($json as $key => $value) {
            if (!is_string($value) || trim($value) === ''
                || preg_match('/\A(plugin_view_name|description)_([a-z]{2,3}(?:_[A-Za-z]{2,4})?)\z/', strval($key), $m) !== 1) {
                continue;
            }
            $options[$m[1] === 'plugin_view_name'
                ? \Exceedone\Exment\Services\NameLocales::key($m[2])
                : \Exceedone\Exment\Services\NameLocales::fieldKey('description', $m[2])] = $value;
        }
        return $options;
    }

    /**
     * Copy tmp folder to app folder
     *
     * @param Plugin $plugin
     * @param array $json
     * @param string $pluginFolderPath
     * @param string $pluginFileBasepath
     * @return void
     */
    // @phpstan-ignore-next-line
    protected static function copyPluginNameFolder($plugin, $json, $pluginFolderPath, $pluginFileBasepath, $diskService)
    {
        // get all files
        $files = $diskService->tmpDiskItem()->disk()->allFiles($pluginFileBasepath);

        $filelist = collect($files)->mapWithKeys(function ($file) use ($pluginFolderPath, $pluginFileBasepath) {
            // get moved file name
            $movedFileName = str_replace($pluginFileBasepath, '', $file);
            $movedFileName = str_replace(\Exment::replaceBackToSlash($pluginFileBasepath), '', $movedFileName);
            // @phpstan-ignore-next-line
            $movedFileName = trim($movedFileName, '/');
            $movedFileName = trim($movedFileName, '\\');

            return [$file => path_join($pluginFolderPath, $movedFileName)];
        })->filter();

        $diskService->upload($filelist->toArray());
    }
}
