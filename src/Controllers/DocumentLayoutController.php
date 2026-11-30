<?php

namespace Exceedone\Exment\Controllers;

use ExmentAdminCore\Admin\Layout\Content;
use ExmentAdminCore\Admin\Widgets\Box;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\DocumentLayout;
use Exceedone\Exment\Services\Document\DocumentLayoutException;
use Exceedone\Exment\Services\Document\DocumentLayouts;
use Exceedone\Exment\Services\Document\DocumentPresets;
use Exceedone\Exment\Services\Features;
use Illuminate\Http\Request;

/**
 * The layouts of the documents (forms without templates, phase F4): the list, a new layout from a
 * preset of a kind (DocumentPresets: the columns of the table chosen for each part), the definition
 * edited as JSON (the errors with their lines), the preview with a record, and the buttons that
 * make a layout active or a draft again. Making a layout active is done here, by a person (never
 * by Claude / MCP, which saves drafts only).
 *
 * Only the system administrators (Auth\Permission), and only while the feature document_layout is used.
 */
class DocumentLayoutController extends AdminControllerBase
{
    public const URI = 'document_layout';

    public function __construct()
    {
        $this->setPageInfo(exmtrans('document_layout.manage.header'), exmtrans('document_layout.manage.header'), exmtrans('document_layout.manage.description'), 'fa-file-pdf-o');
    }

    /**
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        static::denyUnlessUsed($request);
        $this->AdminContent($content);

        $rows = '';
        foreach (DocumentLayout::query()->orderBy('custom_table_id')->orderBy('name')->get() as $layout) {
            $table = $layout->customTable();
            $state = $layout->isActive()
                ? '<span class="label label-success badge bg-success">' . esc_html(exmtrans('document_layout.manage.active')) . '</span>'
                : '<span class="label label-default badge bg-secondary">' . esc_html(exmtrans('document_layout.manage.draft')) . '</span>';
            $rows .= '<tr data-layout="' . esc_html($layout->uuid) . '">'
                . '<td><a href="' . esc_html(admin_urls(static::URI, $layout->id, 'edit')) . '">' . esc_html($layout->name) . '</a></td>'
                . '<td>' . esc_html(isset($table) ? $table->table_view_name : '-') . '</td>'
                . '<td>' . $state . '</td>'
                . '<td>' . esc_html(strval($layout->updated_at)) . '</td>'
                . '<td class="text-right">' . static::stateButton($layout) . '</td></tr>';
        }
        // the sales pack of an older form (its feature off): turned on, the missing tables and columns come
        $outdated = \Exceedone\Exment\Services\FeaturePacks::outdated(\Exceedone\Exment\Services\Features::SALES)
            ? '<div class="alert alert-warning" id="document-layout-pack-outdated">' . esc_html(exmtrans('feature.pack_outdated_sales')) . '</div>'
            : '';
        $html = $outdated . '<p>' . esc_html(exmtrans('document_layout.manage.help')) . '</p>'
            . '<p><a class="btn btn-sm btn-primary" href="' . esc_html(admin_urls(static::URI, 'create')) . '"><i class="fa fa-plus"></i> '
            . esc_html(exmtrans('document_layout.manage.new')) . '</a>'
            . (DocumentPresets::salesPackWithoutDrafts()
                ? ' <form method="post" action="' . esc_html(admin_urls(static::URI, 'sales_pack')) . '" style="display:inline;" data-exment-confirm="'
                    . esc_html(exmtrans('document_layout.manage.sales_pack_confirm')) . '">'
                    . '<input type="hidden" name="_token" value="' . esc_html(csrf_token()) . '">'
                    . '<button type="submit" class="btn btn-sm btn-default btn-secondary" id="document-layout-sales-pack"><i class="fa fa-briefcase"></i> '
                    . esc_html(exmtrans('document_layout.manage.sales_pack')) . '</button></form>'
                : '')
            . '</p>'
            . ($rows === '' ? '<p class="text-muted">' . esc_html(exmtrans('document_layout.manage.none')) . '</p>'
                : '<table class="table table-hover" id="document-layouts"><thead><tr><th>' . esc_html(exmtrans('document_layout.manage.name')) . '</th><th>'
                    . esc_html(exmtrans('document_layout.manage.table')) . '</th><th>' . esc_html(exmtrans('document_layout.manage.state')) . '</th><th>'
                    . esc_html(trans('admin.updated_at')) . '</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table>');
        $content->row(new Box(exmtrans('document_layout.manage.header'), $html));
        return $content;
    }

    /**
     * A new layout from a preset: first the table, then the kind and the columns of each part.
     *
     * @return Content
     */
    public function create(Request $request, Content $content)
    {
        static::denyUnlessUsed($request);
        $this->AdminContent($content);
        $table = CustomTable::getEloquent(strval($request->query('table')));
        $content->row(new Box(exmtrans('document_layout.manage.new'), $table instanceof CustomTable ? static::presetForm($table, []) : static::tableForm()));
        return $content;
    }

    /**
     * @return \Illuminate\Http\RedirectResponse|Content
     */
    public function store(Request $request, Content $content)
    {
        static::denyUnlessUsed($request);
        $table = CustomTable::getEloquent(strval($request->input('table')));
        if (!$table instanceof CustomTable) {
            return redirect()->to(admin_urls(static::URI, 'create'));
        }
        $kind = strval($request->input('kind'));
        $map = [];
        $lines = strval($request->input('lines'));
        foreach (array_merge(DocumentPresets::VALUE_ROLES, DocumentPresets::LINE_ROLES) as $role) {
            $column = $request->input("map.{$role}");
            if (!is_string($column) || $column === '') {
                continue;
            }
            if (in_array($role, DocumentPresets::LINE_ROLES, true)) {
                // "<child table>:<column>": only the columns of the lines chosen
                [$child, $name] = array_pad(explode(':', $column, 2), 2, '');
                if ($child !== $lines) {
                    continue;
                }
                $column = $name;
            }
            $map[$role] = $column;
        }
        if ($lines !== '') {
            $map['lines'] = $lines;
        }
        try {
            $layout = DocumentPresets::createDraft($kind, $table->table_name, $map, null, ['seal' => boolval($request->input('seal'))]);
        } catch (DocumentLayoutException $e) {
            $this->AdminContent($content);
            $content->row(new Box(exmtrans('document_layout.manage.new'), static::errorsHtml($e->errors()) . static::presetForm($table, $request->all())));
            return $content;
        } catch (\InvalidArgumentException $e) {
            $this->AdminContent($content);
            $content->row(new Box(exmtrans('document_layout.manage.new'), '<div class="alert alert-danger">' . esc_html($e->getMessage()) . '</div>' . static::presetForm($table, $request->all())));
            return $content;
        }
        admin_toastr(exmtrans('document_layout.manage.created'));
        return redirect()->to(admin_urls(static::URI, $layout->id, 'edit'));
    }

    /**
     * The drafts of the documents of the sales pack (one for each kind whose table has no layout).
     */
    public function salesPack(Request $request): \Illuminate\Http\RedirectResponse
    {
        static::denyUnlessUsed($request);
        $made = DocumentPresets::createSalesPackDrafts();
        admin_toastr(exmtrans('document_layout.manage.sales_pack_done', ['count' => (string)count($made)]));
        return redirect()->to(admin_url(static::URI));
    }

    /**
     * @param mixed $id
     * @return Content
     */
    public function edit(Request $request, Content $content, $id)
    {
        static::denyUnlessUsed($request);
        $layout = static::layout($id);
        $this->AdminContent($content);
        $content->row(new Box($layout->name, static::editForm($layout, [], [])));
        return $content;
    }

    /**
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse|Content
     */
    public function update(Request $request, Content $content, $id)
    {
        static::denyUnlessUsed($request);
        $layout = static::layout($id);
        $values = [
            'name' => strval($request->input('name')),
            'button_label' => strval($request->input('button_label')),
            'definition' => strval($request->input('definition')),
        ];
        try {
            DocumentLayouts::saveDraft($values, DocumentLayout::SOURCE_SCREEN, $layout);
        } catch (DocumentLayoutException $e) {
            $this->AdminContent($content);
            $content->row(new Box($layout->name, static::editForm($layout, $values, $e->errors())));
            return $content;
        }
        admin_toastr(exmtrans('document_layout.manage.saved_draft'));
        return redirect()->to(admin_urls(static::URI, $layout->id, 'edit'));
    }

    /**
     * Make it active: the button shows on the data. By the person who pushes the button.
     *
     * @param mixed $id
     */
    public function activate(Request $request, $id): \Illuminate\Http\RedirectResponse
    {
        static::denyUnlessUsed($request);
        $layout = static::layout($id);
        try {
            DocumentLayouts::activate($layout, \Exment::user());
            admin_toastr(exmtrans('document_layout.manage.activated'));
        } catch (DocumentLayoutException $e) {
            admin_toastr(exmtrans('document_layout.manage.not_activated') . ' ' . $e->getMessage(), 'error');
            return redirect()->to(admin_urls(static::URI, $layout->id, 'edit'));
        }
        return redirect()->to(admin_url(static::URI));
    }

    /**
     * @param mixed $id
     */
    public function deactivate(Request $request, $id): \Illuminate\Http\RedirectResponse
    {
        static::denyUnlessUsed($request);
        DocumentLayouts::deactivate(static::layout($id));
        admin_toastr(exmtrans('document_layout.manage.deactivated'));
        return redirect()->to(admin_url(static::URI));
    }

    /**
     * Remove a layout (the documents issued from it stay, as attachments of their records).
     *
     * @param mixed $id
     */
    public function destroy(Request $request, $id): \Illuminate\Http\RedirectResponse
    {
        static::denyUnlessUsed($request);
        static::layout($id)->delete();
        admin_toastr(trans('admin.delete_succeeded'));
        return redirect()->to(admin_url(static::URI));
    }

    /**
     * The preview with a record of the table: to the preview of the data page (DocumentLayoutDataController).
     *
     * @param mixed $id
     */
    public function preview(Request $request, $id): \Illuminate\Http\RedirectResponse
    {
        static::denyUnlessUsed($request);
        $layout = static::layout($id);
        $table = $layout->customTable();
        $recordId = $request->query('record_id');
        if (!$table instanceof CustomTable || !is_numeric($recordId)) {
            admin_toastr(exmtrans('document_layout.manage.record_required'), 'error');
            return redirect()->to(admin_urls(static::URI, $layout->id, 'edit'));
        }
        return redirect()->to(admin_urls('data', $table->table_name, intval($recordId), 'document', $layout->uuid));
    }

    protected static function tableForm(): string
    {
        $options = '';
        foreach (CustomTable::filterList() as $table) {
            $options .= '<option value="' . esc_html($table->table_name) . '">' . esc_html($table->table_view_name) . '</option>';
        }
        return '<form method="get" action="' . esc_html(admin_urls(static::URI, 'create')) . '" class="form-inline">'
            . '<label for="document-layout-table">' . esc_html(exmtrans('document_layout.manage.table')) . '</label> '
            . '<select name="table" id="document-layout-table" class="form-control form-select" style="width:auto;display:inline-block;">' . $options . '</select> '
            . '<button type="submit" class="btn btn-primary">' . esc_html(exmtrans('document_layout.manage.next')) . '</button></form>';
    }

    /**
     * @param array<string, mixed> $old
     */
    protected static function presetForm(CustomTable $table, array $old): string
    {
        $select = function (string $name, array $options, $selected, string $id) {
            $html = '<select name="' . esc_html($name) . '" id="' . esc_html($id) . '" class="form-control form-select"><option value=""></option>';
            foreach ($options as $value => $label) {
                $html .= '<option value="' . esc_html((string)$value) . '"' . ((string)$selected === (string)$value ? ' selected' : '') . '>' . esc_html($label) . '</option>';
            }
            return $html . '</select>';
        };
        $row = fn (string $label, string $field, string $id) => '<div class="form-group row mb-2"><label class="col-sm-3 control-label col-form-label" for="' . esc_html($id) . '">'
            . esc_html($label) . '</label><div class="col-sm-8">' . $field . '</div></div>';

        $kinds = [];
        foreach (DocumentPresets::KINDS as $kind) {
            $kinds[$kind] = exmtrans("document_layout.presets.titles.{$kind}");
        }
        $columns = static::valueColumns($table);
        $children = [];
        $lineColumns = [];
        foreach (CustomRelation::getRelationsByParent($table, RelationType::ONE_TO_MANY) as $relation) {
            $child = $relation->child_custom_table_cache;
            if (!$child instanceof CustomTable) {
                continue;
            }
            $children[$child->table_name] = $child->table_view_name;
            foreach ($child->custom_columns as $column) {
                $lineColumns["{$child->table_name}:{$column->column_name}"] = $child->table_view_name . ' › ' . $column->column_view_name;
            }
        }

        // a table of the sales pack: its kind and the columns of the same names chosen first (the
        // values sent again after an error stay as they were)
        $default = ['kind' => 'invoice'];
        if (!array_key_exists('_token', $old)) {
            foreach (DocumentPresets::SALES_PACK as $packKind => [$packTable, $packMap]) {
                if ($packTable !== $table->table_name) {
                    continue;
                }
                $default['kind'] = $packKind;
                $lines = is_string($packMap['lines'] ?? null) && array_key_exists($packMap['lines'], $children) ? $packMap['lines'] : null;
                $default['lines'] = $lines;
                foreach (DocumentPresets::VALUE_ROLES as $role) {
                    $value = $packMap[$role] ?? null;
                    if (is_string($value) && array_key_exists($value, $columns)) {
                        $default['map'][$role] = $value;
                    }
                }
                $packLines = array_map('strval', array_filter($packMap, 'is_string'));
                foreach (DocumentPresets::LINE_ROLES as $role) {
                    $value = isset($lines, $packLines[$role]) ? $lines . ':' . strval($packLines[$role]) : null;
                    if (isset($value) && array_key_exists($value, $lineColumns)) {
                        $default['map'][$role] = $value;
                    }
                }
            }
        }
        $html = '<form method="post" action="' . esc_html(admin_urls(static::URI, 'create')) . '" id="document-layout-preset">'
            . '<input type="hidden" name="_token" value="' . esc_html(csrf_token()) . '">'
            . '<input type="hidden" name="table" value="' . esc_html($table->table_name) . '">'
            . '<p>' . esc_html(exmtrans('document_layout.manage.preset_help', ['table' => $table->table_view_name])) . '</p>'
            . $row(exmtrans('document_layout.manage.kind'), $select('kind', $kinds, array_get($old, 'kind', $default['kind']), 'preset-kind'), 'preset-kind');
        foreach (DocumentPresets::VALUE_ROLES as $role) {
            $html .= $row(exmtrans("document_layout.manage.roles.{$role}"), $select("map[{$role}]", $columns, array_get($old, "map.{$role}", $default['map'][$role] ?? null), "preset-{$role}"), "preset-{$role}");
        }
        $html .= $row(exmtrans('document_layout.manage.roles.lines'), $select('lines', $children, array_get($old, 'lines', $default['lines'] ?? null), 'preset-lines'), 'preset-lines');
        foreach (DocumentPresets::LINE_ROLES as $role) {
            $html .= $row(exmtrans("document_layout.manage.roles.{$role}"), $select("map[{$role}]", $lineColumns, array_get($old, "map.{$role}", $default['map'][$role] ?? null), "preset-{$role}"), "preset-{$role}");
        }
        $html .= $row(exmtrans('document_layout.issuer.seal'), '<input type="checkbox" name="seal" value="1"' . (array_key_exists('_token', $old) && !array_get($old, 'seal') ? '' : ' checked') . '>', 'preset-seal');
        return $html . '<p class="text-muted">' . esc_html(exmtrans('document_layout.manage.preset_note')) . '</p>'
            . '<button type="submit" class="btn btn-primary">' . esc_html(exmtrans('document_layout.manage.create_draft')) . '</button></form>';
    }

    /**
     * The columns of the table, and of the tables its select_table columns point to ("<column>.<column>").
     *
     * @return array<string, string>
     */
    protected static function valueColumns(CustomTable $table): array
    {
        $columns = ['id' => 'ID'];
        foreach ($table->custom_columns as $column) {
            $columns[$column->column_name] = $column->column_view_name;
        }
        foreach ($table->custom_columns as $column) {
            if (!ColumnType::isSelectTable($column->column_type)) {
                continue;
            }
            $target = $column->select_target_table;
            if (!$target instanceof CustomTable) {
                continue;
            }
            /** @var CustomColumn $sub */
            foreach ($target->custom_columns as $sub) {
                $columns["{$column->column_name}.{$sub->column_name}"] = $column->column_view_name . ' › ' . $sub->column_view_name;
            }
        }
        return $columns;
    }

    /**
     * @param array<string, string> $values the values posted (the ones kept otherwise)
     * @param array<int, array{path: string, line: int|null, code: string, params: array<string, string>, message: string}> $errors
     */
    protected static function editForm(DocumentLayout $layout, array $values, array $errors): string
    {
        $name = $values['name'] ?? $layout->name;
        $label = $values['button_label'] ?? strval($layout->button_label);
        $definition = $values['definition'] ?? $layout->definition;
        $table = $layout->customTable();

        $state = $layout->isActive() ? exmtrans('document_layout.manage.active') : exmtrans('document_layout.manage.draft');
        $html = '<p>' . esc_html(exmtrans('document_layout.manage.table')) . ': ' . esc_html(isset($table) ? $table->table_view_name : '-')
            . ' / ' . esc_html(exmtrans('document_layout.manage.state')) . ': <strong id="document-layout-state">' . esc_html($state) . '</strong> ' . static::stateButton($layout) . '</p>'
            . static::errorsHtml($errors)
            . '<form method="post" action="' . esc_html(admin_urls(static::URI, $layout->id)) . '" id="document-layout-edit">'
            . '<input type="hidden" name="_token" value="' . esc_html(csrf_token()) . '">'
            . '<div class="form-group mb-2"><label for="layout-name">' . esc_html(exmtrans('document_layout.manage.name')) . '</label>'
            . '<input type="text" class="form-control" id="layout-name" name="name" maxlength="100" value="' . esc_html($name) . '"></div>'
            . '<div class="form-group mb-2"><label for="layout-button">' . esc_html(exmtrans('document_layout.manage.button_label')) . '</label>'
            . '<input type="text" class="form-control" id="layout-button" name="button_label" maxlength="100" value="' . esc_html($label) . '"></div>'
            . '<div class="form-group mb-2"><label for="layout-definition">' . esc_html(exmtrans('document_layout.manage.definition')) . '</label>'
            . '<textarea class="form-control" id="layout-definition" name="definition" rows="28" spellcheck="false" style="font-family:monospace;font-size:12px;">' . esc_html($definition) . '</textarea>'
            . '<p class="help-block form-text text-muted">' . esc_html(exmtrans('document_layout.manage.definition_help')) . '</p></div>'
            . '<button type="submit" class="btn btn-primary">' . esc_html(exmtrans('document_layout.manage.save_draft')) . '</button></form>'
            . '<hr><form method="get" action="' . esc_html(admin_urls(static::URI, $layout->id, 'preview')) . '" target="_blank" class="form-inline" id="document-layout-preview">'
            . '<label for="layout-record">' . esc_html(exmtrans('document_layout.manage.preview_record')) . '</label> '
            . '<input type="number" min="1" class="form-control" id="layout-record" name="record_id" style="width:10em;display:inline-block;"> '
            . '<button type="submit" class="btn btn-default btn-secondary"><i class="fa fa-eye"></i> ' . esc_html(exmtrans('document_layout.issue.preview')) . '</button></form>'
            . '<hr><form method="post" action="' . esc_html(admin_urls(static::URI, $layout->id, 'delete')) . '" data-exment-confirm="' . esc_html(exmtrans('document_layout.manage.delete_confirm', ['name' => $layout->name])) . '" data-exment-confirm-danger="1">'
            . '<input type="hidden" name="_token" value="' . esc_html(csrf_token()) . '">'
            . '<button type="submit" class="btn btn-sm btn-danger"><i class="fa fa-trash"></i> ' . esc_html(trans('admin.delete')) . '</button></form>';
        return $html;
    }

    protected static function stateButton(DocumentLayout $layout): string
    {
        $active = $layout->isActive();
        $action = admin_urls(static::URI, $layout->id, $active ? 'deactivate' : 'activate');
        $text = exmtrans($active ? 'document_layout.manage.deactivate_confirm' : 'document_layout.manage.activate_confirm', ['name' => $layout->name]);
        return '<form method="post" action="' . esc_html($action) . '" style="display:inline;" data-exment-confirm="' . esc_html($text) . '">'
            . '<input type="hidden" name="_token" value="' . esc_html(csrf_token()) . '">'
            . '<button type="submit" class="btn btn-xs btn-sm ' . ($active ? 'btn-warning' : 'btn-success') . '" data-layout-state="' . ($active ? 'deactivate' : 'activate') . '">'
            . esc_html(exmtrans($active ? 'document_layout.manage.deactivate' : 'document_layout.manage.activate')) . '</button></form>';
    }

    /**
     * @param array<int, array{path: string, line: int|null, code: string, params: array<string, string>, message: string}> $errors
     */
    protected static function errorsHtml(array $errors): string
    {
        if ($errors === []) {
            return '';
        }
        $items = '';
        foreach ($errors as $error) {
            $where = isset($error['line']) ? exmtrans('document_layout.manage.line', ['line' => (string)$error['line']]) . ' ' : '';
            $items .= '<li>' . esc_html($where . ($error['path'] !== '' ? $error['path'] . ': ' : '') . $error['message']) . '</li>';
        }
        return '<div class="alert alert-danger" id="document-layout-errors"><ul style="margin:0;">' . $items . '</ul></div>';
    }

    /**
     * @param mixed $id
     */
    protected static function layout($id): DocumentLayout
    {
        $layout = is_numeric($id) ? DocumentLayout::query()->find(intval($id)) : null;
        if (!$layout instanceof DocumentLayout) {
            abort(404);
        }
        return $layout;
    }

    /**
     * Not found while the feature is off.
     */
    protected static function denyUnlessUsed(Request $request): void
    {
        if (!DocumentLayouts::enabled()) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(Features::deny(DocumentLayouts::FEATURE, $request));
        }
    }
}
