<?php

namespace Exceedone\Exment\Services\Document;

use Exceedone\Exment\Enums\SystemColumn;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;

/**
 * A row of Exment for the renderer, read as the login user may see it:
 * - a row the user may not see gives nothing (a row a select_table column points to, a line);
 * - an encrypted column is masked ("****1234") unless the user may see its plain values;
 * - the lines of a child table are the ones the user may see.
 */
class ExmentDocumentRecord implements DocumentRecord
{
    protected CustomValue $value;

    public function __construct(CustomValue $value)
    {
        $this->value = $value;
    }

    public function field(array $path): ?array
    {
        $name = $path[0] ?? null;
        if (!is_string($name)) {
            return null;
        }
        $second = $path[1] ?? null;
        if (isset($second)) {
            return $this->through($name, $second);
        }

        switch ($name) {
            case SystemColumn::ID:
            case SystemColumn::SUUID:
            case SystemColumn::PARENT_ID:
                $raw = $this->value->getAttribute($name);
                return ['text' => strval($raw), 'raw' => $raw];
            case SystemColumn::CREATED_AT:
            case SystemColumn::UPDATED_AT:
                $raw = $this->value->getAttribute($name);
                return ['text' => $raw instanceof \DateTimeInterface ? $raw->format('Y-m-d H:i') : strval($raw), 'raw' => $raw];
            case SystemColumn::CREATED_USER:
            case SystemColumn::UPDATED_USER:
                $user = $this->user($name);
                $label = $user !== null ? strval($user->getLabel()) : '';
                return ['text' => $label, 'raw' => $label];
            case SystemColumn::WORKFLOW_STATUS:
                $status = strval($this->value->workflow_status_name ?? '');
                return ['text' => $status, 'raw' => $status];
        }

        $column = CustomColumn::getEloquent($name, $this->value->custom_table);
        if (!$column instanceof CustomColumn) {
            return null;
        }
        if (EncryptedColumns::isEncrypted($column) && !EncryptedColumns::canReveal($this->value->custom_table, $this->value->id)) {
            $masked = EncryptedColumns::masked($column, $this->value->getValue($column));
            return ['text' => $masked, 'raw' => $masked];
        }
        $text = $this->value->getValue($column, true);
        $raw = $this->value->getValue($column);
        return ['text' => static::toText($text), 'raw' => $raw instanceof CustomValue || $raw instanceof Collection ? static::toText($text) : $raw];
    }

    public function children(string $childTable, int $limit): array
    {
        $table = CustomTable::getEloquent($childTable);
        if (!$table instanceof CustomTable || $table->enableAccess() !== true) {
            return [];
        }
        $query = $this->value->getChildrenValues($table, true);
        if (!$query instanceof Relation && !$query instanceof Builder) {
            return [];
        }
        $rows = [];
        foreach ($query->orderBy('id')->limit($limit)->get() as $row) {
            if ($row instanceof CustomValue && $row->enableAccess() === true) {
                $rows[] = new self($row);
            }
        }
        return $rows;
    }

    /**
     * A column of the rows a select_table column (or created_user, updated_user) points to.
     *
     * @return array{text: string, raw: mixed}|null
     */
    protected function through(string $name, string $second): ?array
    {
        if ($name === SystemColumn::CREATED_USER || $name === SystemColumn::UPDATED_USER) {
            $targets = [$this->user($name)];
        } else {
            $column = CustomColumn::getEloquent($name, $this->value->custom_table);
            if (!$column instanceof CustomColumn) {
                return null;
            }
            $value = $this->value->getValue($column);
            $targets = $value instanceof Collection ? $value->all() : [$value];
        }

        $texts = [];
        $raw = null;
        foreach ($targets as $target) {
            // only the rows the user may see
            if (!$target instanceof CustomValue || $target->enableAccess() !== true) {
                continue;
            }
            $field = (new self($target))->field([$second]);
            if ($field === null) {
                continue;
            }
            $texts[] = $field['text'];
            $raw ??= $field['raw'];
        }
        if ($texts === []) {
            return null;
        }
        return ['text' => implode('、', $texts), 'raw' => count($texts) === 1 ? $raw : implode('、', $texts)];
    }

    protected function user(string $name): ?CustomValue
    {
        $user = $name === SystemColumn::CREATED_USER ? $this->value->created_user_value : $this->value->updated_user_value;
        return $user instanceof CustomValue ? $user : null;
    }

    /**
     * @param mixed $value
     */
    protected static function toText($value): string
    {
        if ($value instanceof Collection) {
            $value = $value->all();
        }
        if (is_array($value)) {
            return implode('、', array_map(fn ($item) => static::toText($item), $value));
        }
        if ($value instanceof CustomValue) {
            return strval($value->getLabel());
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        return is_scalar($value) || $value instanceof \Stringable ? trim(strip_tags(strval($value))) : '';
    }
}
