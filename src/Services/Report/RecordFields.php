<?php

namespace Exceedone\Exment\Services\Report;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\File;
use Exceedone\Exment\Model\WorkflowValue;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/** Resolve system labels and attachments only for records already scoped by DataSource. */
final class RecordFields
{
    public const SYSTEM = ['created_user', 'updated_user', 'workflow_status', 'approver', 'approved_at'];
    public const SPECIAL = [ColumnType::USER, ColumnType::ORGANIZATION, ColumnType::FILE, ColumnType::IMAGE];
    private int $remaining = 8388608;
    /** @var array<string,string> */
    private array $images = [];

    /**
     * @param array<int,mixed> $rows
     * @return array<int,string>
     */
    public function values(CustomTable $table, array $rows, string $key, ?CustomColumn $column, bool $image): array
    {
        if (!$rows) {
            return [];
        }
        $type = $column?->column_type;
        $out = $ids = [];
        if ($type === ColumnType::FILE || $type === ColumnType::IMAGE) {
            $files = File::query()->where('file_type', FileType::CUSTOM_VALUE_COLUMN)
                ->where('parent_type', $table->table_name)->where('custom_column_id', $column->id)
                ->whereIntegerInRaw('parent_id', array_keys($rows))->orderBy('uuid')->limit(DataSource::LIMIT + 1)->get();
            if ($files->count() > DataSource::LIMIT) {
                throw new InvalidArgumentException();
            }
            foreach ($files as $file) {
                $id = (int)$file->parent_id;
                $values = (array)($rows[$id]->value[$column->column_name] ?? []);
                if (!array_intersect([$file->uuid, $file->path, $file->local_filename], $values)) {
                    continue;
                }
                if ($image) {
                    $out[$id] ??= $this->image($file);
                } else {
                    $out[$id] = isset($out[$id]) ? $out[$id].', '.$file->filename : $file->filename;
                }
            }
            return $out;
        }
        if (in_array($key, ['workflow_status', 'approver', 'approved_at'], true)) {
            $history = WorkflowValue::query()->where('morph_type', $table->table_name)
                ->where('latest_flg', true)->whereIntegerInRaw('morph_id', array_keys($rows))->get();
            foreach ($history as $entry) {
                $id = (int)$entry->morph_id;
                if ($key === 'workflow_status') {
                    $out[$id] = (string)$entry->workflow_status_name;
                } elseif (!$entry->action_executed_flg && $entry->isCompleted()) {
                    if ($key === 'approved_at') {
                        $out[$id] = (string)$entry->created_at;
                    } else {
                        $ids[$id] = [(int)$entry->created_user_id];
                    }
                }
            }
            if ($key !== 'approver') {
                return $out;
            }
        } else {
            foreach ($rows as $id => $record) {
                $ids[$id] = (array)($column ? ($record->value[$column->column_name] ?? []) : $record->{$key.'_id'});
            }
        }
        $target = CustomTable::getEloquent($type === ColumnType::ORGANIZATION ? SystemTableName::ORGANIZATION : SystemTableName::USER);
        if (!$target || $target->enableAccess() !== true || !$ids) {
            return [];
        }
        $keys = array_unique(array_merge(...array_values($ids)));
        if (count($keys) > DataSource::LIMIT) {
            throw new InvalidArgumentException();
        }
        $labels = [];
        foreach ($target->getValueQuery()->whereIntegerInRaw('id', $keys)->get() as $record) {
            if ($record instanceof \Exceedone\Exment\Model\CustomValue && $record->enableAccess() === true) {
                $labels[$record->id] = $record->getLabel();
            }
        }
        foreach ($ids as $id => $values) {
            $names = array_intersect_key($labels, array_flip($values));
            if ($names) {
                $out[$id] = implode(', ', $names);
            }
        }
        return $out;
    }

    private function image(File $file): string
    {
        if (isset($this->images[$file->uuid])) {
            return $this->images[$file->uuid];
        }
        $disk = Storage::disk(config('admin.upload.disk'));
        $path = $file->path;
        if (!$disk->exists($path) || $disk->size($path) > min(1048576, $this->remaining)) {
            throw new InvalidArgumentException();
        }
        $bytes = $disk->get($path);
        $info = $bytes ? @getimagesizefromstring($bytes) : false;
        if (!$bytes || !$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) || $info[0] * $info[1] > 4000000) {
            throw new InvalidArgumentException();
        }
        $this->remaining -= strlen($bytes);
        return $this->images[$file->uuid] = base64_encode($bytes);
    }
}
