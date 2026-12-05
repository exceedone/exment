<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\DesignDocument;
use Illuminate\Console\Command;

/**
 * The design document of the site as Markdown (ISS02953), from the server:
 *
 *   php artisan exment:design-doc [--tables=customer,deal] [--sections=tables,views] [--output=path]
 *
 * Without --output it is written to the standard output. Secrets are masked as on the page; the
 * operation log keeps that it was made (CLI). It works whether the feature is on or not: who runs
 * a command on the server is already an administrator of it.
 */
class DesignDocumentCommand extends Command
{
    use CommandTrait;

    protected $signature = 'exment:design-doc {--tables= : table names, separated by commas (default: all)} {--sections= : the parts, separated by commas (default: all)} {--output= : a file to write (default: the standard output)} {--format=md : md (Markdown) or xlsx (Excel; needs --output)}';

    protected $description = 'Write the design document of the site (tables, forms, views, workflows, notices, role groups, menu, plugins, features) as Markdown; secrets are masked.';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        $tables = $this->listOption('tables');
        $sections = $this->listOption('sections');
        if ($sections !== null) {
            $unknown = array_diff($sections, DesignDocument::SECTIONS);
            if ($unknown) {
                $this->error('unknown sections: ' . implode(', ', $unknown) . ' (use: ' . implode(', ', DesignDocument::SECTIONS) . ')');
                return 1;
            }
        }
        $output = $this->option('output');
        $output = is_string($output) ? $output : '';
        $format = $this->option('format');
        $format = is_string($format) && $format !== '' ? $format : 'md';
        if (!in_array($format, ['md', 'xlsx'], true)) {
            $this->error('unknown format: ' . $format . ' (use: md, xlsx)');
            return 1;
        }
        if ($format === 'xlsx') {
            if ($output === '') {
                $this->error('--format=xlsx needs --output');
                return 1;
            }
            \Exceedone\Exment\Services\DesignDocumentSheets::xlsx($tables, $sections, 'CLI', $output);
            DesignDocument::log($tables, $sections, null, 'xlsx');
            $this->info('written: ' . $output);
            return 0;
        }
        $markdown = DesignDocument::markdown($tables, $sections, 'CLI');
        DesignDocument::log($tables, $sections, null);
        if ($output === '') {
            $this->getOutput()->write($markdown);
            return 0;
        }
        if (@file_put_contents($output, $markdown) === false) {
            $this->error('cannot write ' . $output);
            return 1;
        }
        $this->info('written: ' . $output);
        return 0;
    }

    /**
     * @return string[]|null
     */
    protected function listOption(string $name): ?array
    {
        $value = $this->option($name);
        $value = is_string($value) ? trim($value) : '';
        if ($value === '') {
            return null;
        }
        return array_values(array_filter(array_map('trim', explode(',', $value)), fn ($v) => $v !== ''));
    }
}
