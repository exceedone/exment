<?php

namespace Exceedone\Exment\ColumnItems\CustomColumns;

use Exceedone\Exment\ColumnItems\CustomItem;
use ExmentAdminCore\Admin\Form;
use ExmentAdminCore\Admin\Form\Field;
use Exceedone\Exment\Database\Eloquent\ExtendedBuilder;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Enums\UrlTagType;
use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Services\SharedFiles;
use Exceedone\Exment\Validator;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Http\UploadedFile;

class File extends CustomItem
{
    use SelectTrait;

    // @phpstan-ignore-next-line
    public function saved()
    {
        $this->refreshTmpFile();
    }


    /**
     * get file info
     */
    // @phpstan-ignore-next-line
    public function file()
    {
        return ExmentFile::getFile($this->fileValue($this->value));
    }

    /**
     * get text
     */
    // @phpstan-ignore-next-line
    protected function _text($v)
    {
        if (!is_null($name = $this->getPublicFileName($v))) {
            return $name;
        }
        // get image url
        return ExmentFile::getUrl($this->fileValue($v), boolval(array_get($this->options, 'asApi')));
    }

    /**
     * get html. show link to file
     */
    // @phpstan-ignore-next-line
    protected function _html($v)
    {
        if (!is_null($name = $this->getPublicFileName($v))) {
            return $name;
        }

        // get image url
        $url = ExmentFile::getUrl($this->fileValue($v));
        $file = ExmentFile::getData($this->fileValue($v));
        if (!isset($url) || !isset($file)) {
            // the value points at a file that is gone (as in the data change history after the
            // data maintenance deleted it, #1829)
            return is_nullorempty($this->fileValue($v)) ? null : esc_html(exmtrans('common.file_deleted'));
        }

        return \Exment::getUrlTag($url, $file->filename, UrlTagType::BLANK, [], [
            'tooltipTitle' => exmtrans('common.download'),
        ]);
    }

    /**
     * replace value for import
     *
     * @param $value
     * @param array $setting
     * @return array|true[]
     */
    // @phpstan-ignore-next-line
    public function getImportValue($value, $setting = [])
    {
        if (is_nullorempty($value)) {
            return [
                'skip' => true,
            ];
        }

        if (is_array($value)) {
            $file_path = [];
            foreach ($value as $val) {
                $result = $this->getImportFilePath($val);
                if ($result === false) {
                    return [
                        'skip' => true,
                    ];
                }
                $file_path[] = $result;
            }
            // @phpstan-ignore-next-line
            return [
                'result' => true,
                'value' => $file_path
            ];
        }

        $result = $this->getImportFilePath($value);
        if ($result === false) {
            return [
                'skip' => true,
            ];
        }

        // return file path
        return [
            'result' => true,
            'value' => $result
        ];
    }

    // @phpstan-ignore-next-line
    protected function getImportFilePath($value)
    {
        // Get file info by url
        // only check by uuid
        $uuid = pathinfo(trim($value, '/'), PATHINFO_FILENAME);
        if (is_nullorempty($uuid)) {
            return false;
        }

        $file = ExmentFile::where('uuid', $uuid)->first();
        if (!isset($file)) {
            return false;
        }
        return $file->path;
    }

    // @phpstan-ignore-next-line
    protected function getAdminFieldClass()
    {
        if ($this->isMultipleEnabled()) {
            return Field\MultipleFile::class;
        }
        return Field\File::class;
    }


    // @phpstan-ignore-next-line
    protected function setAdminOptions(&$field)
    {
        // set file options
        $fileOption = File::getFileOptions($this->custom_column, $this->id);
        $field->options($fileOption);
        if ($this->readonly()) {
            // no delete button (Field::options() keeps the options set first)
            $field->options(['initialPreviewShowDelete' => false]);
        } else {
            $field->removable();
        }
        // what file-required.js says when the form is sent while a file is being deleted
        $field->attribute(['data-file-deleting' => exmtrans('custom_value.help.file_deleting')]);
        $field->help(array_get($fileOption, 'maxFileSizeHelp'));

        // Paste a screenshot into this column instead of saving it to disk first.
        // Marked per column rather than switched on everywhere, so a paste on a
        // form with several file columns has one obvious destination.
        if (boolval($this->custom_column->getOption('paste_attach_enabled'))) {
            $field->attribute(['data-paste-attach' => '1']);
        }

        // set filename rule
        $custom_table = $this->getCustomTable();
        $multiple = $this->isMultipleEnabled();
        $id = $this->id;
        $field->move($custom_table->table_name)
        ->callableName(function ($file, $field) use ($custom_table, $multiple, $id) {
            // the field itself would delete the file before while the save is still going on: it is
            // deleted once the save has committed instead. That of the record itself, when the new
            // one is given to it (saveCustomValueAndColumn); one another record shows stays
            $field->retainable();
            $path = $multiple ? null : $field->original();
            $before = is_string($path) && $path !== '' ? ExmentFile::getData($path) : null;
            if (is_nullorempty($before->parent_id ?? null) && !SharedFiles::keep($before, $path, $custom_table, $id)) {
                ExmentFile::deleteReplaced($path);
            }
            return \Exment::setFileInfo($this, $file, FileType::CUSTOM_VALUE_COLUMN, $custom_table, !$multiple);
        })->fileIndex(function ($index, $file) {
            $file = ExmentFile::getData($file);
            return $file->uuid ?? 0;
        })->caption(function ($caption, $key) {
            $file = ExmentFile::getData($key);
            // the upload widget inserts the caption into the page as html, so escape the file name
            return esc_html($file->filename ?? basename($caption));
        })
        // get tmp file from request
        ->getTmp(function ($files) {
            if (!is_array($files)) {
                $files = [$files];
            }

            $result = [];
            foreach ($files as $file) {
                // If public form tmp file
                if (!is_string($file) || strpos($file, Field\File::TMP_FILE_PREFIX) !== 0) {
                    continue;
                }
                $result[] = $this->getTmpFile($file);
            }
            $result = array_filter($result);

            return $this->isMultipleEnabled() ? $result : (count($result) > 0 ? $result[0] : null);
        });

        // if this field as confirm, set tmp function
        if (boolval(array_get($this->options, 'as_confirm'))) {
            $field->setPrepareConfirm(function ($files) {
                if (!is_array($files)) {
                    $files = [$files];
                }

                $result = [];
                foreach ($files as $file) {
                    if (!($file instanceof UploadedFile)) {
                        continue;
                    }

                    $resultFileName = \Storage::disk(Define::DISKNAME_PUBLIC_FORM_TMP)->putFile('', $file);

                    // get hash name
                    $fileName = Field\File::TMP_FILE_PREFIX . $resultFileName;
                    $hashName = $file->hashName();
                    // set session filename, tmpfilename, hasname to session.
                    $sessions = session()->get(Define::SYSTEM_KEY_SESSION_PUBLIC_FORM_INPUT_FILENAMES, []);
                    $sessions[] = [
                        'fileName' => $fileName,
                        'originalFileName' => $file->getClientOriginalName(),
                        'hashName' => $file->hashName(),
                    ];
                    session()->put(Define::SYSTEM_KEY_SESSION_PUBLIC_FORM_INPUT_FILENAMES, $sessions);
                    // and set request session for using removing UploadedFile
                    System::setRequestSession(Define::SYSTEM_KEY_SESSION_PUBLIC_FORM_INPUT_FILENAMES . $hashName, $fileName);

                    $result[] = $fileName;
                }

                return $this->isMultipleEnabled() ? $result : (count($result) > 0 ? $result[0] : null);
            });
        }

        if (!is_null($accept_extensions = array_get($this->custom_column->options, 'accept_extensions'))) {
            // append accept rule. And add dot.
            $accept_extensions = collect(stringToArray($accept_extensions))->map(function ($accept_extension) {
                return ".{$accept_extension}";
            })->implode(",");
            $field->attribute(['accept' => $accept_extensions]);
        }
    }


    /**
     * Delete attachment's file
     *
     * @param string $del_key
     * @return bool false: the column does not have that file, nothing is done
     */
    public function deleteFile(string $del_key)
    {
        $del_column_name = $this->custom_column->column_name;

        // get original value
        $fileValue = array_get($this->getOriginalForDeleteFile(), $del_column_name);

        // the key is of a file this column does not have
        $file = ExmentFile::getData($del_key);
        if (isset($file) && !in_array($file->path, toArray($fileValue) ?? [], true)) {
            return false;
        }
        // the file of the page is gone, and the column has another one since: that one stays
        if (is_null($file) && !$this->isMultipleEnabled() && is_uuid($del_key) && !is_null(ExmentFile::getData($fileValue))) {
            return false;
        }

        // updated value
        if (!$this->isMultipleEnabled()) {
            $path = $fileValue;
            $updatedValue = null;
        } else {
            $fileValue = $fileValue ?? [];
            $path = array_get($fileValue, $del_key);
            array_forget($fileValue, $del_key);
            $updatedValue = array_values($fileValue);
        }

        // the record and the row of the file together; the file goes once they are committed
        \ExmentDB::transaction(function () use ($del_column_name, $path, $updatedValue) {
            $this->custom_value->setValue($del_column_name, $updatedValue)
                ->remove_file_columns($del_column_name)
                ->save();

            $file = is_string($path) ? ExmentFile::getData($path) : null;
            // not a file another record shows
            if (SharedFiles::keep($file, $path, $this->custom_table, $this->custom_value->id)) {
                return;
            }
            if (isset($file)) {
                ExmentFile::deleteFileInfo($file);
            } else {
                ExmentFile::deletePathsAfterCommit(is_string($path) ? [$path] : []);
            }
        });
        return true;
    }

    /**
     * Get original for deleting file
     *
     * @return mixed
     */
    protected function getOriginalForDeleteFile()
    {
        $del_column_name = $this->custom_column->column_name;
        $value = $this->custom_value->value;
        $fileValue = array_get($value, $del_column_name);

        if (is_nullorempty($fileValue)) {
            return null;
        }

        // if multiple, return uuid and file mapping
        if (!$this->isMultipleEnabled()) {
            return $value;
        }

        if (!is_array($fileValue)) {
            $fileValue = array_filter([$fileValue]);
        }

        $value[$del_column_name] = collect($fileValue)
            ->mapWithKeys(function ($v) {
                $filedata = ExmentFile::getData($v);
                $uuid = $filedata->uuid ?? null;
                return [$uuid  => $v];
            })->toArray();
        return $value;
    }

    /**
     * The address of the delete button, with the form of the page when it is a chosen one (formid),
     * as the save sends it: that of the record, or that of its parent (a child row).
     *
     * @param \Exceedone\Exment\Model\CustomColumn $custom_column
     * @param mixed $id
     */
    protected static function getDeleteUrl($custom_column, $id): string
    {
        $table = $custom_column->custom_table;
        $url = admin_urls('data', $table->table_name, $id, 'filedelete');
        $formid = request()->input('formid');
        $form = is_string($formid) && $formid !== '' ? CustomForm::findBySuuid($formid) : null;
        if (is_null($form)) {
            return $url;
        }
        $name = isMatchString($form->custom_table_id, $table->id) ? 'formid' : 'parent_formid';
        return $url . '?' . http_build_query([$name => $formid]);
    }

    // @phpstan-ignore-next-line
    protected static function getFileOptions($custom_column, $id)
    {
        $options = [
            'showPreview' => true,
            'deleteUrl' => static::getDeleteUrl($custom_column, $id),
            'deleteExtraData'      => [
                Field::FILE_DELETE_FLAG         => $custom_column->column_name,
                '_token'                         => csrf_token(),
                '_method'                        => 'PUT',
            ],
            'deletedEvent' => 'Exment.CommonEvent.CallbackExmentAjax(jqXHR.responseJSON);',
        ];

        $column_options = $custom_column->options;
        if (array_key_value_exists('placeholder', $column_options)) {
            $options['msgPlaceholder'] = array_get($column_options, 'placeholder');
        }
        if (array_key_value_exists('dropzone_title', $column_options)) {
            $options['dropZoneTitle'] = array_get($column_options, 'dropzone_title');
        }

        return array_merge(
            Define::FILE_OPTION(),
            $options
        );
    }

    /**
     * Get File Value. checking array
     *
     * @return string|null
     */
    // @phpstan-ignore-next-line
    protected function fileValue($v)
    {
        if (is_null($v)) {
            return null;
        }

        if (is_array($v)) {
            return count($v) == 0 ? null : $v[0];
        }

        return $v;
    }

    // @phpstan-ignore-next-line
    protected function setValidates(&$validates)
    {
        $options = $this->custom_column->options;

        $validates[] = new Validator\FileReceivedRule(strval(array_get($this->form_column_options, 'form_column_view_name') ?? $this->custom_column->column_view_name));
        if ($this->required()) {
            $validates[] = new Validator\FileRequredRule($this->custom_column, $this->custom_value);
        }

        if (!is_null($accept_extensions = array_get($options, 'accept_extensions'))) {
            $validates[] = new Validator\FileRule(stringToArray($accept_extensions));
        }
        $validates[] = new Validator\FileNameRule();
    }

    // @phpstan-ignore-next-line
    protected function getCustomField($classname, $column_name_prefix = null)
    {
        $field = parent::getCustomField($classname, $column_name_prefix);

        $options = $this->custom_column->options;

        // required
        if ($this->required()) {
            $field->removeRule('required');
            // with a stored file the input is drawn without "required": file-required.js puts it back when the last one is deleted
            $field->attribute(['data-file-required' => '1']);
        }

        // if not has value "old", and $custom_value has file path value, set again
        // Because if validation error, file column's value is always null.
        $custom_value = $this->custom_value;
        $custom_column = $this->custom_column;
        $field->callbackValue(function ($value) use ($custom_value, $custom_column) {
            if (!is_nullorempty($value)) {
                return $value;
            }
            if (!isset($custom_value)) {
                return $value;
            }
            return array_get($custom_value->value, $custom_column->column_name);
        });
        // a field of several files does not ask for it (MultipleFile::render of admin-core): after a refused save it has
        // the stored files from here, as what was typed (old()) has no files
        if ($field instanceof Field\MultipleFile && isset($custom_value) && !is_nullorempty(old())
            && !is_nullorempty($files = array_get($custom_value->value, $custom_column->column_name))) {
            $field->value($files);
        }

        return $field;
    }


    /**
     * @param \Exceedone\Exment\Database\Query\ExtendedBuilder $query
     * @param $input
     * @return void
     */
    // @phpstan-ignore-next-line
    public function getAdminFilterWhereQuery($query, $input)
    {
        list($mark, $value) = \Exment::getQueryMarkAndValue(true, $input);
        // get values ids
        $ids = $this->getQueryIds($mark, $value);
        if (is_nullorempty($ids)) {
            $query->whereNotMatch();
        }

        $query->whereOrIn($this->getTableColumn('id'), $ids);
    }


    /**
     * Get Search queries for free text search
     *
     * @param string $mark
     * @param string $value
     * @param int $takeCount
     * @param string|null $q
     * @return array
     */
    // @phpstan-ignore-next-line
    public function getSearchQueries($mark, $value, $takeCount, $q, $options = [])
    {
        // get values ids
        $ids = $this->getQueryIds($mark, $value);
        $query = $this->custom_table->getValueQuery();
        if (is_nullorempty($ids)) {
            $query->whereNotMatch();
        } else {
            $query->whereOrIn('id', $ids);
        }

        $query->select('id')->take($takeCount);

        return [$query];
    }

    /**
     * Set Search orWhere for free text search
     *
     * @param $query
     * @param string $mark
     * @param string $value
     * @param string|null $q
     * @return $this
     */
    public function setSearchOrWhere(&$query, $mark, $value, $q)
    {
        $ids = $this->getQueryIds($mark, $value);
        if (is_nullorempty($ids)) {
            return $this;
        }
        $query->orWhereIn('id', $ids);

        return $this;
    }

    /**
     * Get query search bar
     *
     * @param string $mark
     * @param string $value
     * @return Collection target custom values's id list
     */
    // @phpstan-ignore-next-line
    protected function getQueryIds($mark, $value)
    {
        ///// first, search document table
        $file_query = ExmentFile::query();
        // get values
        return $file_query->where('custom_column_id', $this->custom_column->id)
            ->where('parent_type', $this->custom_table->table_name)
            ->where('filename', $mark, $value)
            ->select(['parent_id'])
            ->get()->pluck('parent_id');
    }

    public function isMultipleEnabled()
    {
        return $this->isMultipleEnabledTrait();
    }

    /**
     * Set Custom Column Option Form. Using laravel-admin form option
     * https://laravel-admin.org/docs/#/en/model-form-fields
     *
     * @param Form $form
     * @return void
     */
    public function setCustomColumnDefaultValueForm(&$form, bool $asCustomForm = false)
    {
    }

    /**
     * Set Custom Column Option Form. Using laravel-admin form option
     * https://laravel-admin.org/docs/#/en/model-form-fields
     *
     * @param Form $form
     * @return void
     */
    public function setCustomColumnOptionForm(&$form)
    {
        // enable multiple
        $form->switchbool('multiple_enabled', exmtrans("custom_column.options.multiple_enabled"))
            ->help(exmtrans("custom_column.help.multiple_enabled_file") . $this->multipleToSingleHelp());

        // Accept extension
        if (isMatchString(get_class($this), \Exceedone\Exment\ColumnItems\CustomColumns\File::class)) {
            $form->text('accept_extensions', exmtrans("custom_column.options.accept_extensions"))
                ->help(exmtrans("custom_column.help.accept_extensions"));
        }

        $form->switchbool('paste_attach_enabled', exmtrans("custom_column.options.paste_attach_enabled"))
            ->help(exmtrans("custom_column.help.paste_attach_enabled"))
            ->default('0');
    }

    /**
     * Get separate word for multiple
     *
     * @return string|null
     */
    protected function getSeparateWord(): ?string
    {
        if (boolval(array_get($this->options, 'asApi'))) {
            return ",";
        }
        return exmtrans('common.separate_word');
    }

    /**
     * Get tmp file info
     *
     * @param string $name
     * @return mixed|null
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    protected function getTmpFileInfo(string $name)
    {
        $files = session()->get(Define::SYSTEM_KEY_SESSION_PUBLIC_FORM_INPUT_FILENAMES, []);
        foreach ($files as $file) {
            if (isMatchString($name, array_get($file, 'fileName'))) {
                return $file;
            }
        }

        return null;
    }

    /**
     * Get tmp file from tmp folder
     *
     * @param string $name
     * @return UploadedFile|null
     */
    protected function getTmpFile(string $name)
    {
        $localFileName = str_replace(Field\File::TMP_FILE_PREFIX, "", $name);

        // get file info
        $fileInfo = $this->getTmpFileInfo($name);

        $disk = \Storage::disk(Define::DISKNAME_PUBLIC_FORM_TMP);
        if (!$disk->exists($localFileName)) {
            return null;
        }
        $content = $disk->get($localFileName);

        // Set admin tmp
        $tmpDisk = \Storage::disk(Define::DISKNAME_ADMIN_TMP);
        $tmpDisk->put($localFileName, $content);

        // set request session localfilename, for deleting tmp file after saved
        $settedFiles = System::requestSession(Define::SYSTEM_KEY_SESSION_PUBLIC_FORM_SAVED_FILENAMES) ?? [];
        $settedFiles[] = $localFileName;
        System::setRequestSession(Define::SYSTEM_KEY_SESSION_PUBLIC_FORM_SAVED_FILENAMES, $settedFiles);

        // Create UploadedFile
        return new UploadedFile(getFullpath($localFileName, Define::DISKNAME_ADMIN_TMP), array_get($fileInfo, 'originalFileName'));
    }


    /**
     * Refresh tmp file.
     *
     * @return void
     */
    protected function refreshTmpFile()
    {
        foreach (System::requestSession(Define::SYSTEM_KEY_SESSION_PUBLIC_FORM_SAVED_FILENAMES) ?? [] as $name) {
            $localFileName = str_replace(Field\File::TMP_FILE_PREFIX, "", $name);

            // get file info
            $fileInfo = $this->getTmpFileInfo($name);

            // delete file from PUBLIC_FORM_TMP
            $disk = \Storage::disk(Define::DISKNAME_PUBLIC_FORM_TMP);
            if ($disk->exists($localFileName)) {
                $disk->delete($localFileName);
            }

            $tmpDisk = \Storage::disk(Define::DISKNAME_ADMIN_TMP);
            if ($tmpDisk->exists($localFileName)) {
                $tmpDisk->delete($localFileName);
            }
        }

        System::clearRequestSession(Define::SYSTEM_KEY_SESSION_PUBLIC_FORM_SAVED_FILENAMES);
    }


    /**
     * Get public file name ex exists.
     *
     * @param string $v
     * @return string|null
     */
    protected function getPublicFileName($v): ?string
    {
        // If public form tmp file, return Only file name.
        if (is_string($v) && strpos($v, Field\File::TMP_FILE_PREFIX) === 0) {
            return esc_html(array_get($this->getTmpFileInfo($v), 'originalFileName'));
        }
        return null;
    }
}
