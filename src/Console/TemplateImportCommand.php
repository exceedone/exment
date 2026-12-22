<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Services\TemplateImportExport\TemplatePlugins;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;

/**
 * Import a template zip from the console. The plugins it carries are installed as on
 * the import page (TemplatePlugins): only while the feature "template_plugins" is on
 * and plugin uploads are allowed, and only with --with-plugins (signed official ones too).
 */
class TemplateImportCommand extends Command
{
    use CommandTrait;

    protected $signature = 'exment:template-import
        {file : The template zip}
        {--with-plugins : Install the plugins the template carries too, signed or not (PHP that runs on this site: unsigned ones only from a template you trust)}';

    protected $description = 'Import a template zip (and the plugins it carries, as the rules of the feature "Plugins in templates" say)';

    public function __construct()
    {
        parent::__construct();

        $this->initExmentCommand();
    }

    public function handle(): int
    {
        $path = strval($this->argument('file'));
        if (!is_file($path) || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'zip') {
            $this->error('The file is not a zip: ' . $path);
            return self::FAILURE;
        }

        if (!is_null($wait = \Exceedone\Exment\Services\Storage\AlterWaitNotice::templateMessage())) {
            $this->warn($wait);
        }
        $importer = (new TemplateImporter())->withPlugins(boolval($this->option('with-plugins')), true);
        try {
            $importer->uploadTemplate(new UploadedFile($path, basename($path), 'application/zip', null, true));
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
        $this->info('The template was imported.');
        // the tables created as JSON because they cannot have typed columns (NewTableStorage, M3)
        foreach (\Exceedone\Exment\Services\Storage\NewTableStorage::takeNotes() as $note) {
            $this->warn($note);
        }

        [$installed, $leftOut] = TemplatePlugins::messages($importer->pluginResults());
        foreach ($installed as $message) {
            $this->info($message);
        }
        foreach ($leftOut as $message) {
            $this->warn($message);
        }
        foreach (TemplatePlugins::missingTablesMessages($importer->pluginMissingTables()) as $message) {
            $this->warn($message);
        }
        return self::SUCCESS;
    }
}
