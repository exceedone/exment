<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\FileServer\TextExtractor;
use Exceedone\Exment\Services\Meili\FileTextReader;
use Illuminate\Console\Command;

/**
 * The text of one file, for the full-text search of the files of the records (ISS00051). Run by
 * FileTextReader in a child process with a time and a memory limit, so a file made to take a long
 * time or much memory stops this process only, never the worker. Not for people: hidden.
 *
 * Prints one line of JSON: {"ok": true, "text": "...", "method": "office"} or {"ok": false}.
 */
class MeiliExtractTextCommand extends Command
{
    protected $signature = 'exment:meili-extract-text {path : a local file} {name : its file name (the extension decides how it is read)}';

    protected $description = 'The text of one file for the full-text search (used by the queue; not for people)';

    protected $hidden = true;

    public function handle(): int
    {
        $path = strval($this->argument('path'));
        $name = strval($this->argument('name'));
        // the name comes with a fixed beginning (FileTextReader::command()): never an option of artisan
        if (str_starts_with($name, FileTextReader::NAME_PREFIX)) {
            $name = substr($name, strlen(FileTextReader::NAME_PREFIX));
        }
        if (!is_file($path)) {
            $this->line(strval(json_encode(['ok' => false])));
            return 1;
        }
        $result = TextExtractor::extract($path, $name);
        if ($result === null) {
            $this->line(strval(json_encode(['ok' => false])));
            return 0;
        }
        $this->line(strval(json_encode(['ok' => true, 'text' => $result[0], 'method' => $result[1]], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)));
        return 0;
    }
}
