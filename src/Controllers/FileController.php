<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Validator\ImageRule;
use Exceedone\Exment\Enums\ErrorCode;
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
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\Request;
use Response;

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

        if (!isset($record)) {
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

        $data = File::getData($uuid);
        if (!$data) {
            if ($options['asApi']) {
                return abortJson(404, ErrorCode::DATA_NOT_FOUND());
            }
            return response('', 404);
        }

        $path = $data->path;
        $exists = Storage::disk(config('admin.upload.disk'))->exists($path);

        if (!$exists) {
            if ($options['asApi']) {
                return abortJson(404, ErrorCode::DATA_NOT_FOUND());
            }
            return response('', 404);
        }

        // if has parent_id, check permission
        if (isset($data->parent_id) && isset($data->parent_type)) {
            $custom_table = CustomTable::getEloquent($data->parent_type);
            if (!$custom_table->hasPermissionData($data->parent_id)) {
                if ($options['asApi']) {
                    return abortJson(403, ErrorCode::PERMISSION_DENY());
                }
                return response('', 403);
            }
        }

        $file = Storage::disk(config('admin.upload.disk'))->get($path);
        $type = Storage::disk(config('admin.upload.disk'))->mimeType($path);
        // get page name
        $name = rawurlencode($data->filename);

        if ($options['asBase64']) {
            return response([
                'type' => $type,
                'name' => $data->filename,
                'base64' => base64_encode(($file)),
            ]);
        }

        // create response
        $response = Response::make($file, 200);
        // attachment, else (a setting) inline only with a type that has no script in it
        [$disposition, $type] = static::dispositionAndType($name, $type);
        $response->header("Content-Type", $type);
        $response->header('Content-Disposition', "$disposition; filename*=UTF-8''$name");
        $response->header('X-Content-Type-Options', 'nosniff');

        return $response;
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

        $file = Storage::disk(Define::DISKNAME_TEMP_UPLOAD)->get($uuid);
        $type = Storage::disk(Define::DISKNAME_TEMP_UPLOAD)->mimeType($uuid);
        // get page name
        $name = rawurlencode($filename);

        // create response
        $response = Response::make($file, 200);
        // @phpstan-ignore-next-line
        $response->header("Content-Type", $type);

        // Disposition is attachment because inline is SVG XSS.
        $response->header('Content-Disposition', "attachment; filename*=UTF-8''$name");

        return $response;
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
            // the row goes below, when it does
            File::deletePathsAfterCommit([$path], boolval($options['removeFileInfo']) ? [strval($path) => strtolower(strval($data->uuid))] : []);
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
                        foreach ($current_val as $key => $value) {
                            if ($value == url_join($data->parent_type, $data->local_filename)) {
                                array_splice($current_val, $key, 1);
                            }
                        }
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
    protected function uploadTempFile(Request $request)
    {
        return $this->_uploadTempFile($request, false);
    }

    /**
     *  upload Image as temporary
     */
    // @phpstan-ignore-next-line
    protected function uploadTempImage(Request $request)
    {
        return $this->_uploadTempFile($request, true);
    }

    /**
     *  upload Image as temporary
     */
    // @phpstan-ignore-next-line
    protected function uploadTempImagePublicForm(Request $request, $publicFormUuid)
    {
        $public_form = PublicForm::getPublicFormByUuid($publicFormUuid);
        return $this->_uploadTempFile($request, true, $public_form);
    }

    /**
     * Keep who put a temporary file of a public form. The session has its uuid too, but two files put
     * at the same time write the whole session one after the other, and one uuid may be lost.
     */
    protected static function keepTempOwner(Request $request, string $uuid): void
    {
        try {
            \Cache::put('exment_public_form_temp:' . $uuid, hash('sha256', $request->session()->getId()), now()->addDay());
        } catch (\Throwable $e) {
            // the session has it
        }
    }

    /**
     * Whether a temporary file of a public form was put in this session.
     *
     * @param Request $request
     * @param mixed $uuid
     */
    protected static function isTempOwner(Request $request, $uuid): bool
    {
        if (!is_string($uuid) || !is_uuid($uuid)) {
            return false;
        }
        if ($request->session()->has($uuid)) {
            return true;
        }
        try {
            $owner = \Cache::get('exment_public_form_temp:' . $uuid);
        } catch (\Throwable $e) {
            return false;
        }

        return is_string($owner) && hash_equals($owner, hash('sha256', $request->session()->getId()));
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
        // @phpstan-ignore-next-line
        $original_name = $file->getClientOriginalName();
        $uuid = make_uuid();
        // store uploaded file
        // @phpstan-ignore-next-line
        $filename = $file->storeAs('', $uuid, Define::DISKNAME_TEMP_UPLOAD);
        try {
            $request->session()->put($uuid, $original_name);
        } catch (\Exception $e) {
        }

        // If this request is as public_form, return as url
        if ($public_form) {
            static::keepTempOwner($request, $uuid);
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
        if (!static::isTempOwner($request, $uuid)) {
            abort(404);
        }

        // of this visitor only: not kept by a browser or a proxy
        $response = static::downloadTemp($uuid);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->remove('ETag');
        $response->headers->remove('Last-Modified');

        return $response;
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
        if (!$parent_custom_table) {
            return true;
        }
        $custom_value = $parent_custom_table->getValueModel($data->parent_id);
        if ($custom_value && $custom_value->enableDelete() !== true) {
            if ($options['asApi']) {
                return abortJson(403, ErrorCode::PERMISSION_DENY());
            }
            abort(403);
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
}
