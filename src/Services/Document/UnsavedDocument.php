<?php

namespace Exceedone\Exment\Services\Document;

use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\DocumentLayout;

/**
 * The preview of a document while it is written (forms without templates, phase F4): the values
 * on the screen, not saved, drawn with a layout (the right side of the screen of a quote).
 * Nothing is saved: the record and its lines are models in memory only.
 *
 * The checks, before anything is drawn:
 * 1. the feature document_layout is on;
 * 2. the user may make a record of the table (a new one), or change the record (with its id);
 * 3. the layout is active, or a draft for a user who may change the table;
 * 4. the definition is still right.
 * The values: only the columns of the table; the lines: only of its child tables (one to many)
 * the user may see, only their columns, at most DocumentRenderer::MAX_ROWS + 1 of each.
 */
class UnsavedDocument
{
    /**
     * @param array<string, mixed> $values the values of the record, by column name
     * @param array<string, mixed> $children the lines: [child table => [[column => value], ...]]
     * @param int|string|null $id the record, when it is saved already (its values are changed)
     * @throws DocumentRenderException
     */
    public static function html(DocumentLayout $layout, array $values, array $children = [], $id = null): string
    {
        [$definition, $context] = static::prepare($layout, $values, $children, $id);
        return DocumentRenderer::html($definition, $context);
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $children
     * @param int|string|null $id
     * @param array<string, mixed> $options for DocumentRenderer::pdf
     * @throws DocumentRenderException
     */
    public static function pdf(DocumentLayout $layout, array $values, array $children = [], $id = null, array $options = []): DocumentPdf
    {
        [$definition, $context] = static::prepare($layout, $values, $children, $id);
        $options += [
            'font_file' => config('exment.document_layout.font_file'),
            'font_dir' => storage_path('app/document_fonts'),
        ];
        return DocumentRenderer::pdf($definition, $context, $options);
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $children
     * @param int|string|null $id
     * @return array{0: array<mixed>, 1: DocumentContext}
     * @throws DocumentRenderException
     */
    protected static function prepare(DocumentLayout $layout, array $values, array $children, $id): array
    {
        if (!DocumentLayouts::enabled()) {
            throw new DocumentRenderException('feature_off');
        }
        $user = \Exment::user();
        $table = $layout->customTable();
        if (!is_object($user) || !$table instanceof CustomTable) {
            throw new DocumentRenderException('denied');
        }

        if (isset($id) && $id !== '') {
            // the record through the permission of the user, and only one they may change
            $model = is_numeric($id) ? $table->getValueModel(intval($id)) : null;
            if (!$model instanceof CustomValue || $model->enableEdit(true) !== true) {
                throw new DocumentRenderException('denied');
            }
            // a copy: the model of the request is not changed
            $model = clone $model;
        } else {
            if ($table->enableCreate(true) !== true) {
                throw new DocumentRenderException('denied');
            }
            $model = $table->getValueModel();
        }
        if (!$layout->isActive() && !$table->hasPermission(Permission::CUSTOM_TABLE)) {
            throw new DocumentRenderException('not_active');
        }

        $result = DocumentLayoutSchema::validateJson($layout->definition, new ExmentLayoutColumns());
        $definition = $result->definition();
        if (!$result->ok() || $definition === null) {
            throw new DocumentRenderException('invalid_layout', ['message' => implode(' / ', $result->messages())]);
        }

        $model->setValue(static::columnsOf($table, $values));
        $rows = [];
        foreach ($children as $childName => $lines) {
            $child = is_string($childName) ? CustomTable::getEloquent($childName) : null;
            if (!$child instanceof CustomTable || !is_array($lines) || $child->enableAccess() !== true
                || CustomRelation::getRelationByParentChild($table, $child, RelationType::ONE_TO_MANY) === null) {
                continue;
            }
            $rows[$child->table_name] = [];
            foreach (array_slice(array_values($lines), 0, DocumentRenderer::MAX_ROWS + 1) as $line) {
                $row = $child->getValueModel();
                $row->setValue(static::columnsOf($child, is_array($line) ? $line : []));
                $rows[$child->table_name][] = $row;
            }
        }
        return [$definition, new UnsavedDocumentContext($model, $user, $rows)];
    }

    /**
     * The values of the columns of the table only (a text, a number, or a list of them).
     *
     * @param array<mixed> $values
     * @return array<string, mixed>
     */
    protected static function columnsOf(CustomTable $table, array $values): array
    {
        $clean = [];
        foreach ($values as $name => $value) {
            if (!is_string($name) || !CustomColumn::getEloquent($name, $table) instanceof CustomColumn) {
                continue;
            }
            if (is_array($value)) {
                $value = array_values(array_filter($value, fn ($item) => is_scalar($item)));
            } elseif (!is_scalar($value) && $value !== null) {
                continue;
            }
            $clean[$name] = $value;
        }
        return $clean;
    }
}
