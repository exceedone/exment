<?php

namespace Exceedone\Exment\Services\FileServer\Dav;

use Exceedone\Exment\Services\FileServer\Library;
use Exceedone\Exment\Services\FileServer\Uploader;

/**
 * The body of a PUT as a local temporary file (ISS02981), for Library to keep as it keeps an upload
 * of the screens. Read as a stream (never all in memory) and stopped at the size of one file of the
 * site (exment.file_server_max_file_size, as the screens).
 */
class DavUpload
{
    /**
     * @param resource|string|null $data
     * @return string the path of the temporary file (the caller removes it)
     */
    public static function toTemp($data): string
    {
        $path = Library::tempPath('dav_');
        $out = fopen($path, 'wb');
        if ($out === false) {
            throw new \RuntimeException('could not write a temporary file');
        }
        $max = Uploader::maxFileSize();
        $size = 0;
        try {
            if (is_resource($data)) {
                while (!feof($data)) {
                    $chunk = fread($data, 1024 * 1024);
                    if ($chunk === false) {
                        break;
                    }
                    $size += strlen($chunk);
                    if ($max > 0 && $size > $max) {
                        throw DavFailure::tooLarge();
                    }
                    fwrite($out, $chunk);
                }
            } elseif (is_string($data)) {
                if ($max > 0 && strlen($data) > $max) {
                    throw DavFailure::tooLarge();
                }
                fwrite($out, $data);
            }
        } catch (\Throwable $e) {
            fclose($out);
            @unlink($path);
            throw $e;
        }
        fclose($out);
        return $path;
    }
}
