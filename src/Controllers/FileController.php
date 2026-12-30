<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Validator\ImageRule;
use Exceedone\Exment\Enums\ErrorCode;
use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Enums\DashboardBoxType;
use Exceedone\Exment\Enums\DashboardBoxSystemPage;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\DashboardBox;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\File;
use Exceedone\Exment\Model\PublicForm;
use Exceedone\Exment\Services\SharedFiles;
use Exceedone\Exment\Services\FileSending;
use Exceedone\Exment\Services\FileTiming;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\Request;
use League\Flysystem\Local\LocalFilesystemAdapter;

class FileController extends AdminControllerBase
{
    /**
     * Download file (call as web)
     */
    // @phpstan-ignore-next-line
    public function download(Request $request, $uuid)
    {
        return static::downloadFile($uuid);
    }

    /**
     * Download file (call as publicform)
     */
    // @phpstan-ignore-next-line
    public function downloadPublicForm(Request $request, $publicFormUuid, $uuid)
    {
        // the files of this form only: another one is as one that is not there
        $file = PublicForm::fileOfForm($publicFormUuid, $uuid);
        if (!isset($file)) {
            return response('', 404);
        }

        return static::downloadFile($file->uuid);
    }

    /**
     * Download file (call as web)
     */
    // @phpstan-ignore-next-line
    public function downloadTable(Request $request, $tableKey, $uuid)
    {
        return static::downloadFile(url_join($tableKey, $uuid));
    }

    /**
     * Delete file (call as web)
     */
    // @phpstan-ignore-next-line
    public function delete(Request $request, $uuid)
    {
        return static::deleteFile($uuid);
    }

    /**
     * Delete file (call as web)
     */
    // @phpstan-ignore-next-line
    public function deleteTable(Request $request, $tableKey, $uuid)
    {
        return static::deleteFile(url_join($tableKey, $uuid));
    }



    /**
     * Download file (call as Api)
     */
    // @phpstan-ignore-next-line
    public function downloadApi(Request $request, $uuid)
    {
        return static::downloadFile(
            $uuid,
            [
            'asBase64' => boolval($request->get('base64', false)),
            'asApi' => true,
        ]
        );
    }

    /**
     * Download file (call as Api)
     */
    // @phpstan-ignore-next-line
    public function downloadTableApi(Request $request, $tableKey, $uuid)
    {
        return static::downloadFile(
            url_join($tableKey, $uuid),
            [
            'asBase64' => boolval($request->get('base64', false)),
            'asApi' => true,
        ]
        );
    }

    /**
     * Delete file (call as Api)
     */
    // @phpstan-ignore-next-line
    public function deleteApi(Request $request, $uuid)
    {
        return static::deleteFile(
            $uuid,
            [
                'asApi' => true,
            ]
        );
    }

    /**
     * Delete file (call as Api)
     */
    // @phpstan-ignore-next-line
    public function deleteTableApi(Request $request, $tableKey, $uuid)
    {
        return static::deleteFile(
            url_join($tableKey, $uuid),
            [
                'asApi' => true,
            ]
        );
    }


    /**
     * Download favicon image
     */
    // @phpstan-ignore-next-line
    public function downloadFavicon()
    {
        return static::downloadFileByKey('site_favicon');
    }

    /**
     * Download Login image
     */
    // @phpstan-ignore-next-line
    public function downloadLoginBackground()
    {
        return static::downloadFileByKey('login_page_image');
    }

    /**
     * Download Login Header
     */
    // @phpstan-ignore-next-line
    public function downloadLoginHeader()
    {
        return static::downloadFileByKey('site_logo');
    }

    /**
     * Download File
     *
     * @param string $key
     * @return mixed
     */
    public static function downloadFileByKey(string $key)
    {
        $record = System::where('system_name', $key)->first();

        // no file set (or the setting was cleared): nothing to send
        if (!isset($record) || is_nullorempty($record->system_value)) {
            return response('', 404);
        }

        return static::downloadFile($record->system_value);
    }


    /**
     * Download file
     */
    // @phpstan-ignore-next-line
    public static function downloadFile($uuid, $options = [])
    {
        $options = array_merge(
            [
                'asApi' => false,
                'asBase64' => false,
            ],
            $options
        );

        $uuid = [$uuid, pathinfo($uuid, PATHINFO_FILENAME)];

        // the time of each step, in the Server-Timing header of the answer (the browser's
        // developer tools): which step makes a download slow on a site (a cloud storage)
        $timing = new FileTiming();
        $data = File::getData($uuid);
        $timing->mark('fdb');
        if (!$data) {
            if ($options['asApi']) {
                return abortJson(404, ErrorCode::DATA_NOT_FOUND());
            }
            return response('', 404);
        }

        $accessResponse = static::authorizeFileView($data, $options);
        $timing->mark('fauth');
        if ($accessResponse !== true) {
            return $accessResponse;
        }

        // a file that is sent from here only (FileSending): no signed url, and kept by nobody
        $fromHere = FileSending::fromHere($data);

        // The browser keeps the file a while, and after that asks whether it changed: the answer
        // "not changed" (304) needs no read of the storage. With S3 each sending read it three
        // or four times (2.7 s on a SaaS tenant, for every avatar on every page).
        $browserCache = !$fromHere && !$options['asApi'] && !$options['asBase64'];
        if ($browserCache) {
            $cacheHeaders = static::browserCacheHeaders($data);
            if (in_array($cacheHeaders['ETag'], request()->getETags(), true)) {
                return $timing->send(response('', 304, $cacheHeaders));
            }
        }

        $path = $data->path;
        $disk = null;
        $type = null;
        try {
            $disk = Storage::disk(config('admin.upload.disk'));
            $timing->mark('fdisk');
            if (!$fromHere && static::signsUrls($disk)) {
                $type = static::typeToSign($disk, $data, $browserCache && static::isPictureOfPage());
                $exists = isset($type);
            } else {
                $exists = $disk->exists($path);
            }
            $timing->mark('fexists');
        } catch (\Exception $e) {
            \Log::warning('FileController::downloadFile - storage check failed: ' . $e->getMessage(), ['path' => $path]);
            $exists = false;
        }

        // making the disk failed: $exists is false (Laravel 13: Storage::disk() is never null)
        if (!$exists) {
            if ($options['asApi']) {
                return abortJson(404, ErrorCode::DATA_NOT_FOUND());
            }
            return response('', 404);
        }

        $type = $type ?? $disk->mimeType($path);
        $timing->mark('ftype');
        // get page name
        $name = rawurlencode($data->filename);

        if ($options['asBase64']) {
            $response = response([
                'type' => $type,
                'name' => $data->filename,
                'base64' => base64_encode($disk->get($path)),
            ]);
            return $fromHere ? static::keptByNobody($response) : $response;
        }

        // attachment, else (a setting) inline only with a type that has no script in it
        [$disposition, $type] = static::dispositionAndType($name, $type);

        if ($fromHere) {
            $response = static::keptByNobody(static::streamFromHere($disk, $path, $type, $name, $disposition));
            $timing->mark('fsend');

            return $timing->send($response);
        }

        $response = $browserCache && static::sendsAvatarHere($disk, $data, $type)
            ? static::avatarResponse($disk, $path, strval($type), $name, $disposition)
            : static::responseStream($disk, $path, $type, $name, $disposition);
        $timing->mark('fsend');
        if ($browserCache && $response->headers->hasCacheControlDirective('no-store')) {
            // a controller that extends this one said that nobody keeps it
        } elseif ($browserCache && $response->getStatusCode() === 200) {
            $response->headers->add($cacheHeaders);
        } elseif ($browserCache && $response->isRedirection()) {
            // a redirect to a signed url of the storage (S3): kept by the browser for less time
            // than the url lives, and without an ETag (a 304 would keep a url that ran out).
            // Before, every page asked again, and each asking read the storage twice.
            $response->headers->set('Cache-Control', 'private, max-age=' . static::redirectCacheSeconds());
            // the redirect of a picture of a page is not used for a link to the same file: the
            // storage was not asked whether the file is there (typeToSign())
            $response->setVary('Sec-Fetch-Dest', false);
        }

        return $timing->send($response);
    }

    /**
     * The signed url of a file: its address in the storage for a few minutes
     * (exment.file_download_temporary_url_minutes), with its type, its name and whether it is shown
     * or downloaded as in a download from here. Null when the disk does not sign urls (a local
     * disk) or the file is not there: use the address of the file here (File::getUrl()) then.
     *
     * The rights are NOT checked here: call it only for a file the user may view
     * (authorizeFileView()), and do not keep the url longer than redirectCacheSeconds(). Null also
     * for a file that is sent from here only (FileSending).
     *
     * @param File $file
     * @param bool $pictureOfPage for an <img>: the storage is not asked first for a picture with a
     *   known extension (one request to it for each file otherwise). A picture that is not there is
     *   then a broken image, so give the page the address here to fall back on.
     */
    public static function signedUrl(File $file, bool $pictureOfPage = false): ?string
    {
        if (FileSending::fromHere($file)) {
            return null;
        }
        try {
            $disk = Storage::disk(config('admin.upload.disk'));
            if (!static::signsUrls($disk)) {
                return null;
            }
            $type = static::typeToSign($disk, $file, $pictureOfPage);
            if (!isset($type)) {
                return null;
            }
            $name = rawurlencode($file->filename);
            [$disposition, $type] = static::dispositionAndType($name, $type);
            return static::makeSignedUrl($disk, $file->path, strval($type), $name, $disposition);
        } catch (\Exception $e) {
            \Log::warning('FileController::signedUrl - ' . $e->getMessage(), ['uuid' => $file->uuid]);
            return null;
        }
    }

    /**
     * @param \Illuminate\Filesystem\FilesystemAdapter $disk
     * @param string $type mime type
     * @param string $name url encoded file name
     * @param string $disposition "inline" or "attachment"
     */
    protected static function makeSignedUrl($disk, string $path, string $type, string $name, string $disposition): string
    {
        return $disk->temporaryUrl(
            $path,
            now()->addMinutes(intval(config('exment.file_download_temporary_url_minutes', 15))),
            // the storage keeps the file under its own key, so tell it the name to send
            [
                'ResponseContentType' => $type,
                'ResponseContentDisposition' => "$disposition; filename*=UTF-8''$name",
            ]
        );
    }

    /**
     * Whether a disk sends its files by signed urls of the storage (S3).
     *
     * @param \Illuminate\Filesystem\FilesystemAdapter $disk
     */
    protected static function signsUrls($disk): bool
    {
        return !($disk->getAdapter() instanceof LocalFilesystemAdapter) && $disk->providesTemporaryUrls();
    }

    /** The pictures whose type is known from the extension: images that cannot have a script in them (not svg). */
    protected const PICTURE_TYPES = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'bmp' => 'image/bmp',
    ];

    /**
     * The type of a file in a storage that signs urls; null when the file is not there. The type
     * tells both, in one request to the storage (it was asked twice, each time a request over the
     * network). For a picture of a page it is not asked at all.
     *
     * @param \Illuminate\Filesystem\FilesystemAdapter $disk
     * @param File $file
     */
    protected static function typeToSign($disk, $file, bool $pictureOfPage): ?string
    {
        $extension = strtolower(pathinfo(strval($file->path), PATHINFO_EXTENSION));
        if ($pictureOfPage && isset(static::PICTURE_TYPES[$extension])) {
            return static::PICTURE_TYPES[$extension];
        }
        $type = $disk->mimeType($file->path);
        if (is_string($type) && $type !== '') {
            return $type;
        }
        // no type: not there, or there without one
        return $disk->exists($file->path) ? 'application/octet-stream' : null;
    }

    /**
     * Whether the browser asks for a picture inside a page (<img>). It says so itself
     * (Sec-Fetch-Dest, on https). Nothing of the answer is shown but the picture; a link that is
     * opened, a download, a script and a browser that does not say are not this, so a file that is
     * not there answers them 404 from here, never a page of the storage.
     */
    protected static function isPictureOfPage(): bool
    {
        return strtolower(strval(request()->headers->get('Sec-Fetch-Dest'))) === 'image'
            && strval(request()->query('stream')) !== '1';
    }

    /**
     * How long the browser keeps a redirect to a signed url: a minute less than the url lives,
     * and no longer than a file.
     */
    public static function redirectCacheSeconds(): int
    {
        $lives = intval(config('exment.file_download_temporary_url_minutes', 15)) * 60;
        return max(0, min(static::BROWSER_CACHE_SECONDS, $lives - 60));
    }

    /**
     * How long the browser keeps a file before it asks again whether it changed. Private: only
     * that user's browser, never a shared proxy (the file is behind the user's rights).
     */
    public const BROWSER_CACHE_SECONDS = 600;

    /**
     * How long the browser keeps a user's avatar: a day. The avatars are on many pages (the
     * menu, the comments, the members of a project) and each asking again is a request of its
     * own. A new picture is a new file (a new address), so it shows at once: one saved in the
     * personal settings, and one taken from the login's provider (LoginService::getAvatar()).
     * Private too, and an asking after that still checks the login.
     */
    public const AVATAR_CACHE_SECONDS = 86400;

    /** The largest avatar sent from here when the storage signs urls (a larger one is redirected). */
    public const AVATAR_SEND_MAX_BYTES = 2097152;

    /**
     * Whether a file is the avatar of a user (it has no record: any signed-in user may see it).
     *
     * @param File $data
     */
    protected static function isUserAvatar($data): bool
    {
        return (string) $data->file_type === FileType::AVATAR && is_nullorempty($data->parent_id);
    }

    /**
     * Whether an avatar is sent from here, not by a redirect to a signed url of the storage: the url
     * lives some minutes, so the browser asked for each avatar again every ten minutes, and each
     * asking starts the application. The picture itself is kept a day, as on a local disk. Only a
     * small picture of a type that cannot have a script in it; another (an svg) stays on the address
     * of the storage, as before.
     *
     * @param \Illuminate\Filesystem\FilesystemAdapter $disk
     * @param File $data
     * @param string|false $type
     */
    protected static function sendsAvatarHere($disk, $data, $type): bool
    {
        if (!static::isUserAvatar($data) || !static::signsUrls($disk) || !in_array(strtolower(strval($type)), static::PICTURE_TYPES, true)) {
            return false;
        }
        try {
            return $disk->size($data->path) <= static::AVATAR_SEND_MAX_BYTES;
        } catch (\Throwable $e) {
            // not there: avatarResponse() answers 404
            return true;
        }
    }

    /**
     * @param \Illuminate\Filesystem\FilesystemAdapter $disk
     * @return \Symfony\Component\HttpFoundation\Response
     */
    protected static function avatarResponse($disk, string $path, string $type, string $name, string $disposition)
    {
        try {
            $content = $disk->get($path);
        } catch (\Throwable $e) {
            $content = null;
        }
        if (!is_string($content)) {
            return response('', 404);
        }

        return response($content, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => "$disposition; filename*=UTF-8''$name",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Cache-Control and ETag of a file. The ETag changes with the file's row (a file put again
     * under the same uuid moves updated_at and the path), and with how it is sent: "v2" is the
     * rule of dispositionAndType(), and "inline" the setting now.
     *
     * @param File $data
     * @return array<string, string>
     */
    public static function browserCacheHeaders($data): array
    {
        $seconds = static::isUserAvatar($data) ? static::AVATAR_CACHE_SECONDS : static::BROWSER_CACHE_SECONDS;

        return [
            'Cache-Control' => 'private, max-age=' . $seconds,
            'ETag' => '"' . md5(strval($data->uuid) . '|' . strval($data->path) . '|' . strval($data->updated_at) . '|v2' . (static::isDispositionInline(strval($data->filename)) ? '|inline' : '')) . '"',
        ];
    }

    /**
     * Download temporary upload file
     */
    // @phpstan-ignore-next-line
    public static function downloadTemp($uuid, $options = [])
    {
        $filename = pathinfo($uuid, PATHINFO_FILENAME);

        $exists = Storage::disk(Define::DISKNAME_TEMP_UPLOAD)->exists($uuid);

        if (!$exists) {
            abort(404);
        }

        $disk = Storage::disk(Define::DISKNAME_TEMP_UPLOAD);
        $type = $disk->mimeType($uuid);
        // get page name
        $name = rawurlencode($filename);

        // Disposition is attachment because inline is SVG XSS.
        return static::responseStream($disk, $uuid, $type, $name, 'attachment');
    }

    /**
     * Whether a file of a disk that signs urls is sent by php instead (?stream=1): a page that
     * reads the file with JavaScript (fetch), e.g. the preview of an attachment. The storage is
     * another site, and it does not let a page of this site read it (CORS), so the redirect
     * fails there. Only up to exment.file_stream_max_bytes (a preview is small); a larger file
     * goes to the storage as before.
     *
     * @param \Illuminate\Filesystem\FilesystemAdapter $disk
     */
    protected static function sendsThroughHere($disk, string $path): bool
    {
        if (strval(request()->query('stream')) !== '1') {
            return false;
        }
        $max = intval(config('exment.file_stream_max_bytes', 20 * 1024 * 1024));
        try {
            return $max > 0 && intval($disk->size($path)) <= $max;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Create response sending the file without reading it into memory.
     *
     * Reading the whole file into a string needs as much memory as the file size, so a large
     * file breaks the memory_limit of php.ini.
     *
     * A file of a local disk is sent as a BinaryFileResponse, which handles the "Range" header,
     * so a download cut in the middle is resumed instead of started again. It is also the
     * response the web server can take over through X-Sendfile / X-Accel-Redirect, once
     * BinaryFileResponse::trustXSendfileTypeHeader() is called by the application.
     *
     * A file of a disk able to sign urls is fetched by the client from the storage itself, so
     * php does not spend a worker on sending the bytes.
     *
     * @param \Illuminate\Filesystem\FilesystemAdapter $disk
     * @param string $path path of the file in the disk
     * @param string|false $type mime type
     * @param string $name url encoded file name
     * @param string $disposition "inline" or "attachment"
     * @return \Symfony\Component\HttpFoundation\Response
     */
    protected static function responseStream($disk, string $path, $type, string $name, string $disposition)
    {
        $headers = [
            'Content-Type' => $type ?: 'application/octet-stream',
            'Content-Disposition' => "$disposition; filename*=UTF-8''$name",
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($disk->getAdapter() instanceof LocalFilesystemAdapter) {
            // not "public", the default of a file: it is behind the rights of the user
            return response()->file($disk->path($path), $headers)->setPrivate();
        }

        if ($disk->providesTemporaryUrls() && !static::sendsThroughHere($disk, $path)) {
            return redirect()->away(static::makeSignedUrl($disk, $path, $headers['Content-Type'], $name, $disposition));
        }

        return static::streamFromHere($disk, $path, $type, $name, $disposition);
    }

    /**
     * Nobody keeps the answer: no copy in the browser, nothing to ask again with.
     *
     * @template T of \Symfony\Component\HttpFoundation\Response
     * @param T $response
     * @return T
     */
    protected static function keptByNobody($response)
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->remove('ETag');
        $response->headers->remove('Last-Modified');

        return $response;
    }

    /**
     * Send a file by PHP, whatever its size and its disk, without reading it into memory.
     *
     * @param \Illuminate\Filesystem\FilesystemAdapter $disk
     * @param string|false $type mime type
     * @param string $name url encoded file name
     * @param string $disposition "inline" or "attachment"
     * @return \Symfony\Component\HttpFoundation\Response
     */
    protected static function streamFromHere($disk, string $path, $type, string $name, string $disposition)
    {
        $headers = [
            'Content-Type' => $type ?: 'application/octet-stream',
            'Content-Disposition' => "$disposition; filename*=UTF-8''$name",
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($disk->getAdapter() instanceof LocalFilesystemAdapter) {
            // not "public", the default of a file: it is behind the rights of the user
            return response()->file($disk->path($path), $headers)->setPrivate();
        }

        // let the browser show the progress, and allow the download to be resumed
        if ($size = $disk->size($path)) {
            $headers['Content-Length'] = $size;
        }

        $stream = $disk->readStream($path);
        if (!is_resource($stream)) {
            return response('', 404);
        }

        return response()->stream(function () use ($stream) {
            // any output buffer would keep the whole file in memory again
            while (ob_get_level()) {
                ob_end_clean();
            }

            fpassthru($stream);

            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, $headers);
    }

    /**
     * Delete file and document info
     */
    // @phpstan-ignore-next-line
    public static function deleteFile($uuid, $options = [])
    {
        $options = array_merge(
            [
                'removeDocumentInfo' => true,
                'removeFileInfo' => true,
                'asApi' => false,
            ],
            $options
        );
        $data = File::getData($uuid);
        if (!$data) {
            if ($options['asApi']) {
                return abortJson(404, ErrorCode::DATA_NOT_FOUND());
            }
            abort(404);
        }

        // if not has delete setting, abort 403
        if (!$options['asApi'] && boolval(config('exment.file_delete_useronly', false)) && $data->created_user_id != \Exment::getUserId()) {
            abort(403);
        }

        // A file with no record (an avatar, a system image, a file uploaded but
        // not saved yet) has no record permission to ask: only the user who
        // uploaded it, or an administrator, deletes it.
        if (is_nullorempty($data->parent_id) || is_nullorempty($data->parent_type)) {
            $login_user = \Exment::user();
            if (!$login_user || (!$login_user->isAdministrator() && !isMatchString($data->created_user_id, \Exment::getUserId()))) {
                if ($options['asApi']) {
                    return abortJson(403, ErrorCode::PERMISSION_DENY());
                }
                abort(403);
            }
        }

        // if has parent_id, check permission
        $checkParentPermission = static::checkParentPermission($data, $options);
        if ($checkParentPermission !== true) {
            return $checkParentPermission;
        }

        // the rows and the value of the record together; the file goes once they are committed
        return \ExmentDB::transaction(function () use ($uuid, $data, $options) {
            return static::deleteFileRows($uuid, $data, $options);
        });
    }

    /**
     * Delete the rows of a file, take it out of the column of its record (api), and delete the file.
     *
     * @param string $uuid
     * @param File $data
     * @param array<string, mixed> $options
     * @return mixed
     */
    protected static function deleteFileRows($uuid, $data, array $options)
    {
        $path = $data->path;

        // a file of a column another record shows too: it stays for that record, this one lets it go
        $owner = clone $data;
        $shared = ColumnType::isAttachment(CustomColumn::getEloquent($data->custom_column_id))
            && SharedFiles::keep($data, $path, CustomTable::getEloquent($data->parent_type), $data->parent_id);
        if ($shared) {
            $data = $owner;
            $options['removeDocumentInfo'] = $options['removeFileInfo'] = false;
        }

        if (!$shared) {
            File::deletePathsAfterCommit([$path]);
        }

        // if has document, remove document info
        if (boolval($options['removeDocumentInfo'])) {
            File::deleteDocumentModel($uuid, false);
        }

        // delete file info
        if (boolval($options['removeFileInfo'])) {
            File::getData($uuid)?->delete();
        }

        if ($options['asApi'] || $shared) {
            $custom_table = CustomTable::getEloquent($options['tableKey'] ?? $data->parent_type);
            if ($custom_table) {
                $custom_column = CustomColumn::getEloquent($data->custom_column_id);
            }
            if (isset($custom_column)) {
                $custom_value = $custom_table->getValueModel()->find($data->parent_id);
            }
            if (isset($custom_value) && isset($custom_column)) {
                // @phpstan-ignore-next-line
                $current_val = $custom_value->getValue($custom_column->column_name);
                if($custom_column->column_type == ColumnType::IMAGE || $custom_column->column_type == ColumnType::FILE) {
                    if($current_val instanceof \Illuminate\Support\Collection) {
                        $current_val = $current_val->toArray();
                    }
                    if (is_array($current_val)) {
                        $removeTarget = url_join($data->parent_type, $data->local_filename);
                        $current_val = array_values(array_filter($current_val, function ($value) use ($removeTarget) {
                            return $value != $removeTarget;
                        }));
                    } else {
                        $current_val = '';
                    }
                }
                if($custom_column->column_type == ColumnType::EDITOR) {
                    preg_match_all('/\<img(.*?)data-exment-file-uuid="(?<file_uuid>.*?)"(.*?)\>/u', $current_val, $matches);
                    if (!is_nullorempty($matches)) {
                        for ($index = 0; $index < count($matches[0]); $index++) {
                            $file_uuid = array_get($matches, 'file_uuid')[$index];
                            if (!is_nullorempty($file_uuid) && $file_uuid == $data->uuid) {
                                $current_val = str_replace($matches[0][$index], '', $current_val);
                            }
                        }
                    }
                }
                // @phpstan-ignore-next-line
                $custom_value->setValue($custom_column->column_name, $current_val);
                // @phpstan-ignore-next-line
                $custom_value->save();
            }
        }
        if ($options['asApi']) {
            return response(null, 204);
        }

        return response([
            'status'  => true,
            'message' => trans('admin.delete_succeeded'),
        ]);
    }

    /**
     *  Delete temporary files that are one day old
     */
    // @phpstan-ignore-next-line
    protected function removeTempFiles()
    {
        $disk = Storage::disk(Define::DISKNAME_TEMP_UPLOAD);

        // get all temporary files
        $filenames = $disk->files();

        // get file infos
        $files = collect($filenames)->map(function ($filename) use ($disk) {
            return [
                'name' => $filename,
                'lastModified' => $disk->lastModified($filename),
            ];
        })->sortBy('lastModified');

        $contents = null;

        // remove file
        foreach ($files->values()->all() as $file) {
            $past = time() - array_get($file, 'lastModified');
            if ($past < 24 * 60 * 60) {
                break;
            }
            if (!$this->usedInDashboardEditor($file, $contents)) {
                $disk->delete(array_get($file, 'name'));
            }
        }
    }

    /**
     *  check if used in dashboard editor
     */
    // @phpstan-ignore-next-line
    protected function usedInDashboardEditor($file, &$contents)
    {
        if (is_null($contents)) {
            $contents = DashboardBox::where('dashboard_box_type', DashboardBoxType::SYSTEM)
                ->where('options->target_system_id', DashboardBoxSystemPage::EDITOR)
                ->get()
                ->map(function($rec) {
                    return $rec->getOption('content');
                });
        }

        $file_url = admin_url('tmpfiles/'. array_get($file, 'name'));
        foreach($contents as $content) {
            if(strpos($content, $file_url) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     *  upload file as temporary
     */
    // @phpstan-ignore-next-line
    public function uploadTempFile(Request $request)
    {
        return $this->_uploadTempFile($request, false);
    }

    /**
     *  upload Image as temporary
     */
    public function uploadTempImage(Request $request)
    {
        return $this->_uploadTempFile($request, true);
    }

    /**
     *  upload Image as temporary
     */
    // @phpstan-ignore-next-line
    public function uploadTempImagePublicForm(Request $request, $publicFormUuid)
    {
        $public_form = PublicForm::getPublicFormByUuid($publicFormUuid);
        return $this->_uploadTempFile($request, true, $public_form);
    }

    /**
     * The key in the cache of the mark of a temporary file: of one session only.
     */
    protected static function tempMarkKey(string $uuid): string
    {
        return 'exment_temp_file:' . hash('sha256', session()->getId() . '|' . strtolower($uuid));
    }

    /**
     * Keep that this session put a temporary file, with its name: in the session, and in the cache for a
     * day. Two files put at the same time write the whole session one over the other, and the session may
     * lose one of them.
     *
     * @param mixed $name the name the file had
     */
    protected static function keepTempMark(string $uuid, $name): void
    {
        try {
            session()->put($uuid, $name);
        } catch (\Exception $e) {
        }
        try {
            \Cache::put(static::tempMarkKey($uuid), strval($name), now()->addDay());
        } catch (\Throwable $e) {
            // the session has it
        }
    }

    /**
     * The name of a temporary file this session put, null when it is not one of this session.
     *
     * @param mixed $uuid
     */
    public static function tempFileName($uuid): ?string
    {
        if (!is_string($uuid) || !is_uuid($uuid)) {
            return null;
        }
        if (session()->has($uuid)) {
            return strval(session()->get($uuid));
        }
        try {
            $name = \Cache::get(static::tempMarkKey($uuid));
        } catch (\Throwable $e) {
            return null;
        }

        return is_string($name) ? $name : null;
    }

    /**
     *  upload file as temporary
     */
    // @phpstan-ignore-next-line
    protected function _uploadTempFile(Request $request, bool $isImage, ?PublicForm $public_form = null)
    {
        // delete old temporary files
        $this->removeTempFiles();

        // check image file.
        $rules = [
            'file' => ['required']
        ];
        if ($isImage) {
            $rules['file'][] = new ImageRule();
        }

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(array_get($validator->errors()->toArray(), 'file'), 400);
        }

        // get upload file
        $file = $request->file('file');
        $original_name = $file->getClientOriginalName();
        $uuid = make_uuid();
        // store uploaded file
        $filename = $file->storeAs('', $uuid, Define::DISKNAME_TEMP_UPLOAD);
        static::keepTempMark($uuid, $original_name);

        // If this request is as public_form, return as url
        if ($public_form) {
            // @phpstan-ignore-next-line
            $localtion = $public_form->getUrl('tmpfiles', basename($filename));
        } else {
            // @phpstan-ignore-next-line
            $localtion = admin_urls('tmpfiles', basename($filename));
        }
        return json_encode(['location' => $localtion]);
    }

    /**
     * Download temporary saved file
     */
    // @phpstan-ignore-next-line
    public function downloadTempFile(Request $request, $uuid)
    {
        // delete old temporary files
        $this->removeTempFiles();

        return static::downloadTemp($uuid);
    }

    /**
     * Download temporary saved file
     */
    // @phpstan-ignore-next-line
    public function downloadTempFilePublicForm(Request $request, $publicFormUuid, $uuid)
    {
        // delete old temporary files
        $this->removeTempFiles();

        // for the visitor who put it only; another one is told what a file that is not there tells
        if (is_null(static::tempFileName($uuid))) {
            abort(404);
        }

        // of this visitor only: not kept by a browser or a proxy
        /** @var \Symfony\Component\HttpFoundation\Response $response */
        $response = static::downloadTemp($uuid);

        return static::keptByNobody($response);
    }


    /**
     * Check parent table's permission
     *
     * @param mixed $data
     * @return true|\Symfony\Component\HttpFoundation\Response
     */
    // @phpstan-ignore-next-line
    protected static function checkParentPermission($data, array $options = [])
    {
        $options = array_merge(
            [
                'asApi' => false,
            ],
            $options
        );
        if (!$data || is_nullorempty($data->parent_id) || is_nullorempty($data->parent_type)) {
            return true;
        }

        // if has parent_id, check permission
        $parent_custom_table = CustomTable::getEloquent($data->parent_type);
        // A row that cannot be read is a refusal, not a pass. getValueModel()
        // reads through CustomValueModelScope, so it answers null both for a
        // row that is not there and for one this user may not see, and letting
        // null through meant anyone holding a file's uuid could delete the
        // attachments of a record they cannot even open - the file off disk,
        // its document row and its file row. A file still being uploaded
        // carries no parent_id at all and has already left above, so nothing
        // legitimate arrives here with an unreadable parent. A parent_type
        // naming a table that no longer exists resolves to nothing either and
        // is refused the same way.
        //
        // Asking for the trashed one too keeps a record that is merely in the
        // bin in scope: withTrashed() drops the soft-delete scope and not the
        // permission one, so an unreadable record still answers null, while a
        // deleted record's attachments stay exactly as deletable as they were
        // before any of this.
        $custom_value = $parent_custom_table ? $parent_custom_table->getValueModel($data->parent_id, true) : null;
        if (!isset($custom_value) || $custom_value->enableDelete() !== true) {
            if ($options['asApi']) {
                return abortJson(403, ErrorCode::PERMISSION_DENY());
            }
            abort(403);
        }

        return true;
    }

    /**
     * Whether the user may view the file: the read permission on its row, or, for a file
     * without a row, a login unless it is shown on the public pages (system images, public
     * forms, form images). A table that is gone is a refusal.
     *
     * @param File $data
     * @param array<string, mixed> $options
     * @return true|\Symfony\Component\HttpFoundation\Response
     */
    protected static function authorizeFileView($data, array $options = [])
    {
        $options = array_merge(['asApi' => false], $options);

        if (isset($data->parent_id) && isset($data->parent_type)) {
            $customTable = CustomTable::getEloquent($data->parent_type);
            if (!$customTable || !$customTable->hasPermissionData($data->parent_id)) {
                if ($options['asApi']) {
                    return abortJson(403, ErrorCode::PERMISSION_DENY());
                }
                return response('', 403);
            }
            return true;
        }

        // the logo and the seal of the issuer of the documents: the system administrators only
        if ((string) $data->file_type === FileType::DOCUMENT_ISSUER) {
            $user = \Exment::user();
            if (!isset($user) || !$user->hasPermission(\Exceedone\Exment\Enums\Permission::SYSTEM)) {
                if ($options['asApi']) {
                    return abortJson(403, ErrorCode::PERMISSION_DENY());
                }
                return response('', 403);
            }
            return true;
        }

        $publicFileTypes = [
            FileType::SYSTEM,
            FileType::PUBLIC_FORM,
            FileType::CUSTOM_FORM_COLUMN,
        ];
        if (!in_array((string) $data->file_type, $publicFileTypes, true) && is_null(\Exment::user())) {
            if ($options['asApi']) {
                return abortJson(403, ErrorCode::PERMISSION_DENY());
            }
            return response('', 403);
        }

        return true;
    }

    /**
     * The types of the files that may be shown in the page, not downloaded: extension => the type that
     * is sent (never the one read from the content) and the types of a content that fits. What can have
     * a script in it (svg, html, xml) is not here: it is always downloaded, also when the setting has it.
     */
    protected const INLINE_TYPES = [
        'png' => ['image/png', 'picture'],
        'jpg' => ['image/jpeg', 'picture'],
        'jpeg' => ['image/jpeg', 'picture'],
        'jpe' => ['image/jpeg', 'picture'],
        'jfif' => ['image/jpeg', 'picture'],
        'gif' => ['image/gif', 'picture'],
        'webp' => ['image/webp', 'picture'],
        'bmp' => ['image/bmp', 'picture'],
        'ico' => ['image/x-icon', 'picture'],
        'avif' => ['image/avif', 'picture'],
        'tif' => ['image/tiff', 'picture'],
        'tiff' => ['image/tiff', 'picture'],
        'heic' => ['image/heic', 'picture'],
        'pdf' => ['application/pdf', 'pdf'],
        'txt' => ['text/plain', 'text'],
        'text' => ['text/plain', 'text'],
        'log' => ['text/plain', 'text'],
        'csv' => ['text/plain', 'text'],
        'md' => ['text/plain', 'text'],
        'json' => ['text/plain', 'text'],
        'mp4' => ['video/mp4', 'media'],
        'm4v' => ['video/mp4', 'media'],
        'webm' => ['video/webm', 'media'],
        'mp3' => ['audio/mpeg', 'media'],
        'm4a' => ['audio/mp4', 'media'],
        'wav' => ['audio/wav', 'media'],
        'ogg' => ['audio/ogg', 'media'],
    ];

    /**
     * How a file is sent: "inline" with the type of its extension, when the setting has the extension
     * and the content is of that kind; else "attachment" with the type as it is.
     *
     * @param string $fileName
     * @param mixed $type the type read from the content (or kept by the storage)
     * @return array{0: string, 1: mixed} the disposition and the type
     */
    protected static function dispositionAndType($fileName, $type): array
    {
        $inline = static::INLINE_TYPES[strtolower(pathinfo($fileName, PATHINFO_EXTENSION))] ?? null;
        if (!isset($inline) || !static::isDispositionInline($fileName) || !static::isContentOf($inline[1], $type)) {
            return ['attachment', $type];
        }

        return ['inline', $inline[0]];
    }

    /**
     * Whether the type of a content is of a kind of INLINE_TYPES.
     *
     * @param mixed $type
     */
    protected static function isContentOf(string $kind, $type): bool
    {
        $type = strtolower(trim(explode(';', strval($type))[0]));
        if ($type === '' || preg_match('/html|xml|xsl|svg|script/', $type) === 1) {
            return false;
        }
        switch ($kind) {
            case 'picture':
                return strpos($type, 'image/') === 0;
            case 'pdf':
                return $type === 'application/pdf';
            case 'text':
                // a source code, a list ... is a text too: it is sent as text/plain
                return strpos($type, 'text/') === 0 || in_array($type, ['application/json', 'application/csv', 'application/x-empty', 'inode/x-empty'], true);
            case 'media':
                return strpos($type, 'video/') === 0 || strpos($type, 'audio/') === 0 || in_array($type, ['application/ogg', 'application/mp4'], true);
        }

        return false;
    }

    /**
     * Whether this file downloads as inline
     *
     * @param string $fileName
     * @return boolean
     */
    protected static function isDispositionInline($fileName): bool
    {
        $ext = pathinfo($fileName, PATHINFO_EXTENSION);
        if (is_nullorempty($ext)) {
            return false;
        }

        // get inlines
        $inlines = stringToArray(config('exment.file_download_inline_extensions', []));
        $inlines = collect($inlines)->map(function ($inline) {
            return strtolower($inline);
        })->filter()->toArray();

        return in_array(strtolower($ext), $inlines);
    }

    /**
     * Whether POST <admin>/files/urls answers: exment.file_urls_batch (EXMENT_FILE_URLS_BATCH; its
     * default is in config/exment.php only). Off: a plain 404 (nothing read, signed or logged), and
     * the pages ask /files/<uuid> as before. "false", "0" and "off" written as text are off too.
     */
    public static function fileUrlsBatchOn(): bool
    {
        return filter_var(config('exment.file_urls_batch'), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * POST <admin>/files/urls (exment.files_urls): the signed urls of many pictures in one request.
     *
     * Request {"files": ["<uuid>", ...]} ("<uuid>.<extension>" too), at most exment.file_urls_max.
     * Answer 200 {"urls": {"<as asked>": {"url": "https://...", "expires_in": <seconds>}}}.
     *
     * Each file is checked as on /files/<uuid> (authorizeFileView()). A file that is not there (or
     * asked in another form than a uuid), that the user may not see, that is not a picture, that is
     * only sent from here (FileSending, batchKeepsHere()) or whose disk does not sign urls is left out of
     * the answer, the same for all of these: the page uses /files/<uuid> for it as before.
     * The rows are read from the database for this request only; nothing is kept between requests.
     * The urls are never written to a log.
     *
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function urls(Request $request)
    {
        if (!static::fileUrlsBatchOn()) {
            abort(404);
        }

        $asked = $request->input('files');
        $max = max(1, intval(config('exment.file_urls_max', 50)));
        if (!is_array($asked) || !array_is_list($asked) || count($asked) > $max) {
            return static::noStore(response()->json(['message' => 'files: a list of up to ' . $max . ' files'], 422));
        }
        foreach ($asked as $one) {
            if (!is_string($one) || $one === '' || strlen($one) > static::FILE_URLS_KEY_MAX) {
                return static::noStore(response()->json(['message' => 'files: each one the uuid of a file'], 422));
            }
        }
        $asked = array_values(array_unique($asked));

        $found = static::filesForUrls($asked);
        $lives = static::redirectCacheSeconds();
        $mayView = [];
        $urls = [];
        foreach ($asked as $key) {
            $file = $found[$key] ?? null;
            if (!isset($file) || !static::givesUrlInBatch($file) || !static::mayViewInBatch($file, $mayView)) {
                continue;
            }
            $url = static::signedUrl($file, true);
            if (is_string($url) && $url !== '') {
                $urls[$key] = ['url' => $url, 'expires_in' => $lives];
            }
        }

        // the operation log: one row for each file, as one request to /files/<...> each wrote
        static::logFileViews($request, $asked);

        return static::noStore(response()->json(['urls' => (object) $urls]));
    }

    /** The longest value of the list (a uuid and an extension, with room). */
    protected const FILE_URLS_KEY_MAX = 300;

    /**
     * @param \Symfony\Component\HttpFoundation\Response $response
     * @return \Symfony\Component\HttpFoundation\Response
     */
    protected static function noStore($response)
    {
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * The File rows of the files asked, in one query, read from the database (never from a cache:
     * a deleted or replaced file is seen at once). Only "<uuid>" or "<uuid>.<extension>": the file
     * of that uuid. Anything else (a path, a name, "<table>/<name>") is not looked for, as a uuid
     * that is not there.
     *
     * @param array<int, string> $asked
     * @return array<string, File> as asked => file
     */
    protected static function filesForUrls(array $asked): array
    {
        $wanted = [];
        foreach ($asked as $key) {
            if (!preg_match('/^([0-9a-fA-F\-]{36})(\.[0-9A-Za-z]{1,16})?$/', $key, $m)) {
                continue;
            }
            $uuid = strtolower($m[1]);
            if (is_uuid($uuid)) {
                $wanted[$key] = $uuid;
            }
        }
        if (empty($wanted)) {
            return [];
        }

        $rows = File::query()->whereIn('uuid', array_values(array_unique($wanted)))->get();
        $byUuid = [];
        foreach ($rows as $row) {
            $byUuid[strtolower(strval($row->uuid))] = $row;
        }

        $found = [];
        foreach ($wanted as $key => $uuid) {
            if (isset($byUuid[$uuid])) {
                $found[$key] = $byUuid[$uuid];
            }
        }
        return $found;
    }

    /**
     * Whether a file may have its signed url in the answer of files/urls at all (the rights are
     * checked after this, and signedUrl() asks FileSending): only a picture (no svg, see
     * PICTURE_TYPES); a file without a record only of the kinds shown without one (an avatar, the
     * images of the system and of the forms, the issuer's seal), not a file of a column that is
     * not attached to a record yet; not a file of a product's own table (batchKeepsHere()).
     * Anything else keeps /files/<uuid>, which is stricter here than there on purpose.
     */
    protected static function givesUrlInBatch(File $file): bool
    {
        $extension = strtolower(pathinfo(strval($file->path), PATHINFO_EXTENSION));
        if (!isset(static::PICTURE_TYPES[$extension]) || static::batchKeepsHere($file)) {
            return false;
        }
        if (isset($file->parent_id) && isset($file->parent_type)) {
            return true;
        }
        return in_array((string) $file->file_type, [
            FileType::AVATAR,
            FileType::SYSTEM,
            FileType::CUSTOM_FORM_COLUMN,
            FileType::PUBLIC_FORM,
            FileType::DOCUMENT_ISSUER,
        ], true);
    }

    /**
     * Files that files/urls leaves to /files/<uuid> whatever FileSending says: those of the tables
     * whose name begins with "system_". Exment has no table of records named so, and a product's
     * own tables are (exment-saas: the knowledge files of the chatbot), so a product that has not
     * registered its rule in FileSending still gives none of their urls here.
     */
    protected static function batchKeepsHere(File $file): bool
    {
        return str_starts_with(strtolower(strval($file->parent_type)), 'system_');
    }

    /**
     * authorizeFileView() for files/urls: asked once for each record (or each kind of file without
     * a record) in this request; nothing is kept after it.
     *
     * @param array<string, bool> $mayView
     */
    protected static function mayViewInBatch(File $file, array &$mayView): bool
    {
        $key = isset($file->parent_id) && isset($file->parent_type)
            ? 'p|' . strval($file->parent_type) . '|' . strval($file->parent_id)
            : 't|' . strval($file->file_type);
        if (!array_key_exists($key, $mayView)) {
            try {
                $mayView[$key] = static::authorizeFileView($file) === true;
            } catch (\Throwable $e) {
                $mayView[$key] = false;
            }
        }
        return $mayView[$key];
    }

    /**
     * One row of the operation log for each file asked, as a request to /files/<...> for it wrote:
     * the same path (hidden as there), kept or not by the same settings. The urls are not in it.
     *
     * @param array<int, string> $asked
     */
    protected static function logFileViews(Request $request, array $asked): void
    {
        try {
            $base = trim(admin_base_path('files'), '/');
            $log = new \Exceedone\Exment\Middleware\LogOperation();
            foreach ($asked as $key) {
                $log->logAlso($request, $base . '/' . $key, 'GET', ['via' => 'files/urls']);
            }
        } catch (\Throwable $e) {
            // pass: as the middleware, a log that cannot be written does not stop the answer
        }
    }
}
