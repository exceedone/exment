<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Model\File as ExmentFile;
use ZipArchive;

/**
 * Zip Service, set password
 */
class ZipService
{
    /**
     * Create Password zip.
     * encrypt is ZipCrypto
     *
     * @param array<int, string> $files
     * @param string $zipFullPath
     * @param string $tmpFolderPath
     * @param string $password
     * @param string|null $disk
     * @return void
     */
    public static function createPasswordZip($files, $zipFullPath, $tmpFolderPath, $password, ?string $disk = null)
    {
        \Exment::makeDirectory($tmpFolderPath);
        foreach ($files as $file) {
            $tmpfile = pathinfo($file)['basename'];
            if (empty($tmpfile) || $tmpfile == '.' || $tmpfile == '..') {
                continue;
            }

            // get file info from database
            $dbFile = ExmentFile::where('local_filename', $tmpfile)->first();
            if (isset($dbFile)) {
                $tmpfile = $dbFile->filename;
            }

            // If has $disk, copy using disk
            if (!is_nullorempty($disk)) {
                $f = \Storage::disk($disk)->get($file);
                \File::put(path_join($tmpFolderPath, $tmpfile), $f);
            } else {
                \File::copy($file, path_join($tmpFolderPath, $tmpfile));
            }
        }

        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            static::execPasswordZipWin($zipFullPath, $tmpFolderPath, $password);
        } else {
            static::execPasswordZipLinux($zipFullPath, $tmpFolderPath, $password);
        }

        if (\File::exists($tmpFolderPath)) {
            \File::deleteDirectory($tmpFolderPath);
        }
    }

    /**
     * @param string $zipFullPath
     * @param string $tmpFolderPath
     * @param string $password
     * @return void
     * @throws \Exception
     */
    protected static function execPasswordZipWin($zipFullPath, $tmpFolderPath, $password)
    {
        if ($tmpFolderPath == '/' || $tmpFolderPath == '') {
            throw new \Exception();
        }

        // the password goes into the command line as it is, so only letters and digits
        // (make_password(16, ['mark' => false]) makes such a password)
        if (!preg_match('/\A[A-Za-z0-9]+\z/', (string)$password)) {
            throw new \Exception('The password of a zip file has only letters and digits.');
        }

        $output = [];
        $dir7zip = path_join(config('exment.7zip_dir'), '7z.exe');
        exec('"' . $dir7zip . '" a -p' . $password . ' "' . $zipFullPath . '" "' . $tmpFolderPath . '/*"', $output);
    }

    /**
     * @param string $zipFullPath
     * @param string $tmpFolderPath
     * @param string $password
     * @return void
     * @throws \Exception
     */
    protected static function execPasswordZipLinux($zipFullPath, $tmpFolderPath, $password)
    {
        if ($tmpFolderPath == '/' || $tmpFolderPath == '') {
            throw new \Exception();
        }

        $output = [];
        // escapeshellarg() wraps each argument in single quotes, preventing shell
        // metacharacter expansion even when paths contain spaces or special chars
        // (an install path carrying a space used to cut the command in half).
        $cmd = sprintf(
            '(cd %s && zip -e --password=%s %s ./*)',
            escapeshellarg($tmpFolderPath),
            escapeshellarg($password),
            escapeshellarg($zipFullPath)
        );

        exec($cmd, $output, $returnVar);
        if ($returnVar !== 0) {
            // the mail would go out with a missing attachment otherwise, and nothing
            // anywhere would say why. do not throw: that would stop the whole notify run.
            \Log::warning('Exment: password zip failed. exit code: ' . $returnVar);
        }
    }

    /**
     * Check every entry name of an opened zip before extracting it.
     *
     * ZipArchive::extractTo() already forces each entry back inside the target directory,
     * so this is a second line of defence. It matters most for the code that reuses the
     * raw entry name as a path AFTER extraction, where no such normalization happens.
     *
     * The rejected name goes to the log only, never into the returned message: some of
     * the views that print this message still render with {!! !!}, so an attacker
     * controlled entry name must not travel with it.
     *
     * @param ZipArchive $zip opened archive
     * @return string|null error message, or null when every entry is safe
     */
    public static function validateZipEntries(ZipArchive $zip): ?string
    {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entryName = $zip->getNameIndex($i);
            if ($entryName === false) {
                continue;
            }

            if (strpos($entryName, "\0") !== false || static::isUnsafeZipEntryName($entryName)) {
                // drop control characters so one entry name cannot forge extra log lines
                $loggedName = strval(preg_replace('/[[:cntrl:]]/', '', $entryName));
                \Log::warning('Exment: rejected zip entry: ' . $loggedName);

                return strval(exmtrans('error.invalid_zip_entry'));
            }
        }

        return null;
    }

    /**
     * Does this zip entry name point anywhere but below the extract directory?
     *
     * @param string $entryName
     * @return bool
     */
    public static function isUnsafeZipEntryName(string $entryName): bool
    {
        // windows drive letter: "C:" , "C:/" , "C:\"
        if (preg_match('/^[a-zA-Z]:[\/\\\\]?/', $entryName)) {
            return true;
        }

        // absolute path
        if (strpos($entryName, '/') === 0 || strpos($entryName, '\\') === 0) {
            return true;
        }

        $normalized = str_replace('\\', '/', $entryName);

        // UNC path: "\\host\share"
        if (strpos($normalized, '//') === 0) {
            return true;
        }

        // ".." as a whole segment. "my..file.txt" is a normal name and stays allowed.
        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '..') {
                return true;
            }
        }

        return false;
    }

    /**
     * The name of a zip entry with "/" between its folders. Some tools on Windows
     * (Compress-Archive of PowerShell 5.1) write "\" instead, which the zip format does
     * not allow; on Linux such a name would become one file with "\" in its name.
     *
     * @param string $entryName
     * @return string
     */
    public static function normalizeEntryName(string $entryName): string
    {
        return str_replace('\\', '/', $entryName);
    }

    /**
     * Is this opened zip broken? It has no entry, or the data of an entry does not match the
     * CRC the zip keeps for it (ZipArchive::extractTo() writes such data without an error).
     * Every entry is read once, in parts.
     *
     * @param ZipArchive $zip opened archive
     * @return bool
     */
    public static function isBrokenZip(ZipArchive $zip): bool
    {
        if ($zip->numFiles < 1) {
            return true;
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                return true;
            }
            // a folder has no data
            if (substr($stat['name'], -1) === '/' && intval($stat['size']) === 0) {
                continue;
            }

            try {
                $in = $zip->getStream($stat['name']);
                if ($in === false) {
                    return true;
                }
                $hash = hash_init('crc32b');
                $size = 0;
                while (!feof($in)) {
                    // a CRC error is also a warning of the read
                    $part = @fread($in, 65536);
                    if ($part === false) {
                        break;
                    }
                    $size += strlen($part);
                    hash_update($hash, $part);
                }
                fclose($in);
            } catch (\Throwable $ex) {
                return true;
            }

            if ($size !== intval($stat['size']) || hexdec(hash_final($hash)) !== (intval($stat['crc']) & 0xFFFFFFFF)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does any entry of this opened zip use "\" between its folders?
     *
     * @param ZipArchive $zip opened archive
     * @return bool
     */
    public static function hasBackslashEntries(ZipArchive $zip): bool
    {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entryName = $zip->getNameIndex($i);
            if ($entryName !== false && strpos($entryName, '\\') !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Extract an opened zip into $dir, with "\" in the entry names read as "/"
     * (see normalizeEntryName()). A zip without such names is extracted by
     * ZipArchive::extractTo() as before. Check the entries with validateZipEntries() first.
     *
     * @param ZipArchive $zip opened archive
     * @param string $dir the folder to extract into
     * @return bool false when an entry could not be written
     */
    public static function extractNormalized(ZipArchive $zip, string $dir): bool
    {
        if (!static::hasBackslashEntries($zip)) {
            return $zip->extractTo($dir);
        }

        $dir = rtrim($dir, '/\\');
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entryName = $zip->getNameIndex($i);
            if ($entryName === false) {
                continue;
            }
            $normalized = static::normalizeEntryName($entryName);
            if ($normalized === '' || strpos($normalized, "\0") !== false || static::isUnsafeZipEntryName($normalized)) {
                return false;
            }

            $target = $dir . '/' . rtrim($normalized, '/');
            // a folder
            if (substr($normalized, -1) === '/') {
                if (!is_dir($target) && !@mkdir($target, 0777, true) && !is_dir($target)) {
                    return false;
                }
                continue;
            }

            $parent = dirname($target);
            if (!is_dir($parent) && !@mkdir($parent, 0777, true) && !is_dir($parent)) {
                return false;
            }
            $in = $zip->getStream($entryName);
            if ($in === false) {
                return false;
            }
            $out = @fopen($target, 'wb');
            if ($out === false) {
                fclose($in);
                return false;
            }
            $copied = stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
            if ($copied === false) {
                return false;
            }
        }

        return true;
    }
}
