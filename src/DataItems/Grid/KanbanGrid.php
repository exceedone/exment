<?php

namespace Exceedone\Exment\DataItems\Grid;

use ExmentAdminCore\Admin\Form;
use Exceedone\Exment\Model\CellStylePreset;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\ColumnItems\CustomItem;
use Exceedone\Exment\Controllers\CustomValueController;
use Exceedone\Exment\ColumnItems\GridCellStyle;
use Exceedone\Exment\Grid\Tools\GridInlineEditor;
use ExmentAdminCore\Admin\Grid\Exporter;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\UserTimezone;

/**
 * Kanban view.
 *
 * The board is drawn by the browser from a json payload built here, the same
 * way the design mockup does it. Rendering client side is what makes the live
 * features possible - re-grouping, swimlane switching, filtering, multi select
 * and the detail drawer all work without a round trip.
 *
 * Writes go through the existing webapi endpoints, so permission, validation,
 * revision and notify behaviour stay exactly the same as a normal edit.
 */
class KanbanGrid extends GridBase
{
    /**
     * Board column key used for records whose group value is empty.
     */
    public const EMPTY_KEY = '__exment_kanban_empty__';

    /**
     * What the board columns are made of.
     */
    public const SOURCE_COLUMN = 'column';
    public const SOURCE_WORKFLOW = 'workflow';

    /**
     * Pseudo column name of the workflow status, used where a real column name
     * would go. It can never clash with a real column: Exment column names are
     * lower alphanumeric plus underscore, and never start with two underscores.
     */
    public const WORKFLOW_KEY = '__workflow_status__';

    /**
     * Stored in kanban_mine_column_id when "mine" follows the user who created
     * the record. A custom column is stored as its numeric id, so this cannot
     * collide with one.
     */
    public const MINE_CREATED_USER = 'created_user';

    /** Key of the creator in a card's values; a custom column name never starts with two underscores. */
    public const MINE_CREATED_USER_KEY = '__created_user__';

    /** @var bool whether "mine" reads the creator of the record (buildCardContext) */
    protected $mineCreatedUser = false;

    /**
     * Prefix of a stored WIP / done setting value.
     *   "12::open"  -> value "open" of custom column 12
     *   "wf::3"     -> workflow status 3
     */
    public const WORKFLOW_PREFIX = 'wf';

    /**
     * Card field placement inside a card.
     */
    public const POS_HEADER = 'header';
    public const POS_META = 'meta';
    public const POS_META2 = 'meta2';
    public const POS_FOOT = 'foot';

    /**
     * How the card cover image fills its box.
     */
    public const COVER_FIT_COVER = 'cover';
    public const COVER_FIT_CONTAIN = 'contain';

    /**
     * How the card label strip is drawn.
     */
    public const LABELS_STYLE_CHIP = 'chip';
    public const LABELS_STYLE_BAR = 'bar';

    /**
     * What a full column does to a card dropped on it.
     *
     * A WIP limit nobody has to obey is decoration: the board coloured the
     * column head red and took the card anyway. These let a view make the
     * limit mean something without forcing it on boards that never wanted it.
     */
    public const WIP_ENFORCE_OFF = 'off';
    public const WIP_ENFORCE_WARN = 'warn';
    public const WIP_ENFORCE_BLOCK = 'block';

    /**
     * Colors given to select values, by option order.
     */
    protected const PALETTE = [
        '#c0392b', '#e67e22', '#f1c40f', '#27ae60', '#95a5a6',
        '#3c8dbc', '#8e44ad', '#16a085', '#d35400', '#2980b9',
    ];

    /**
     * Colors given to people, by name hash.
     */
    protected const AVATAR_PALETTE = [
        '#16a085', '#3c8dbc', '#e67e22', '#8e44ad', '#2980b9',
        '#c0392b', '#27ae60', '#d35400', '#7f8c8d', '#1abc9c',
    ];

    /**
     * @param CustomTable $custom_table
     * @param CustomView $custom_view
     */
    public function __construct($custom_table, $custom_view)
    {
        $this->custom_table = $custom_table;
        $this->custom_view = $custom_view;
    }

    /**
     * @param mixed $callback not used by this view
     * @return \Illuminate\Contracts\View\View|\ExmentAdminCore\Admin\Grid the board, or the grid an export reads
     */
    public function grid($callback = null)
    {
        // An embedded board draws no toolbar - whatever it is embedded in
        // has its own - so the buttons are built and then dropped by the
        // view. Skipping them takes a fifth off the time an embedded board
        // costs, and the export grid goes with them: the only thing that
        // asks for a file is the button that is no longer there, and the
        // request that would carry one away cannot reach an embedded board.
        $embed = $this->isEmbed();

        // An export request lands on the board url. The grid it is handed
        // renders no table: render() runs the exporter, which sends the file
        // and exits - so the board below is never built for those requests.
        if (!$embed && !is_nullorempty(request(Exporter::$queryName))) {
            if (!$this->canAnswerExport()) {
                abort(403);
            }
            return $this->getExportGrid();
        }
        $export_grid = $embed ? null : $this->getExportGrid();

        // same buttons in the same order as the data grid toolbar
        $tools = [];
        if (!$embed) {
            $this->setViewMenuButton($tools, true);
            $this->setTableMenuButton($tools, true);
            $this->setNewButton($tools, true);
            $this->setExportImportButton($tools, $export_grid, true);
        }

        // The view is unusable until the board columns can be built. Show the
        // reason instead of an empty board, so the user knows where to go.
        $group_column = null;
        $workflow = null;
        if ($this->getSource() == static::SOURCE_WORKFLOW) {
            $workflow = Workflow::getWorkflowByTable($this->custom_table);
            $error = isset($workflow) ? null : exmtrans('custom_view.message.kanban_no_workflow');
        } else {
            $group_column = $this->getGroupColumn();
            $error = isset($group_column) ? null : exmtrans('custom_view.message.kanban_no_group_column');
        }

        if (isset($error)) {
            return view('exment::widgets.kanban', [
            'embed' => $this->isEmbed(),
                'tools' => $tools,
                'error' => $error,
                'board' => [],
                'over_limit' => false,
                'max_count' => 0,
            ]);
        }

        $max_count = $this->getMaxCount();
        $hide_keys = $this->getHideKeys($group_column, $workflow);
        $col_count = $this->getColCount();

        if ($col_count > 0) {
            // One query per board column. A flat "first 300 rows of the table"
            // leaves whole lanes empty when the data is lopsided - and the
            // lane that holds 2,000 finished records would eat the budget of
            // the lanes that hold the work.
            $records = $this->firstSlices($group_column, $workflow, $hide_keys, $col_count);
            $over_limit = false;
        } else {
            $query = $this->newBoardQuery($group_column, $workflow, $hide_keys);
            // take one extra row to detect that the board is truncated
            $records = $query->take($max_count + 1)->get();
            $over_limit = ($records->count() > $max_count);
            if ($over_limit) {
                $records = $records->take($max_count);
            }
        }

        return view('exment::widgets.kanban', [
            'embed' => $this->isEmbed(),
            'tools' => $tools,
            'error' => null,
            'board' => $this->buildBoard($group_column, $workflow, $records, $hide_keys),
            'over_limit' => $over_limit,
            'max_count' => $max_count,
        ]);
    }


    /**
     * Build the whole payload the browser draws the board from.
     *
     * @param CustomColumn|null $group_column board columns come from this column
     * @param Workflow|null $workflow ... or from this workflow's statuses
     * @param \Illuminate\Support\Collection<int, mixed> $records
     * @param array<int, string> $hide_keys
     * @return array<string, mixed>
     */
    protected function buildBoard($group_column, $workflow, $records, array $hide_keys = [])
    {
        $is_workflow = isset($workflow);
        $group_name = $is_workflow ? static::WORKFLOW_KEY : $group_column->column_name;

        $context = $this->buildCardContext($group_column, $workflow);
        $statuses = $context['statuses'];
        $groupables = $context['groupables'];
        $title_column = $context['title_column'];
        $assignee_column = $context['assignee_column'];
        $mine_column = $context['mine_column'];
        $limit_column = $context['limit_column'];
        $age_column = $context['age_column'];
        $ai_column = $context['ai_column'];
        $wip_column = $context['wip_column'];
        $cover_column = $context['cover_column'];
        $labels_column = $context['labels_column'];
        $badge_column = $context['badge_column'];
        $sum_column = $context['sum_column'];
        $progress_column = $context['progress_column'];
        $card_fields = $context['card_fields'];
        $value_columns = $context['value_columns'];

        $swimlane_column = $this->getSwimlaneColumn();
        $col_count = $this->getColCount();
        $col_stats = $col_count > 0
            ? $this->buildColumnStats($group_column, $workflow, $hide_keys, $context, $swimlane_column)
            : ['flat' => [], 'lanes' => []];

        $cards = $this->buildCards($records, $value_columns, $card_fields, $title_column, $workflow, $statuses, $cover_column, $labels_column, $context['writable_columns']);

        // the workflow status behaves like one more groupable/filterable column
        $groupable_meta = $this->buildColumnMeta($groupables, $cards);
        $filter_meta = $this->buildColumnMeta($context['filter_columns'], $cards);
        // The label strip is the one thing on the board drawn in these colours;
        // every other column was given a map nobody read, each one as long as
        // the column's list.
        $colors = $this->buildColors(isset($labels_column) ? [$labels_column->column_name => $labels_column] : [], $cards);
        if ($is_workflow) {
            $status_meta = [
                'name' => static::WORKFLOW_KEY,
                'label' => exmtrans('workflow.status'),
                'options' => array_map(function ($status) {
                    return ['key' => $status['key'], 'label' => $status['label']];
                }, $statuses),
            ];
            array_unshift($groupable_meta, $status_meta);
            array_unshift($filter_meta, $status_meta);

            $map = [];
            $index = 0;
            foreach ($statuses as $status) {
                $map[$status['key']] = static::PALETTE[$index % count(static::PALETTE)];
                $index++;
            }
            $colors[static::WORKFLOW_KEY] = $map;
        }

        return [
            'editable' => $this->isEditable(),
            // Columns no card of this board may be written through, because
            // the form every record opens with keeps them out of reach. A table
            // whose form differs from record to record answers per card
            // instead, in the card's own `locked`.
            'locked_columns' => $this->isEditable() && !$this->hasFormPriorities()
                ? $this->getLockedColumns($context['writable_columns']) : [],
            'creatable' => $this->isCreatable(),
            'update_url' => admin_url('webapi/data', [$this->custom_table->table_name]),
            'create_url' => admin_url('webapi/data', [$this->custom_table->table_name]),
            'data_url' => admin_url('data', [$this->custom_table->table_name]),
            'table' => $this->custom_table->table_name,
            // Where a card is opened for editing. The board knows nothing
            // about forms - it asks whoever drew it. On the data screen that
            // is the admin's own edit form, served bare for a frame; a screen
            // that has an editor of its own names a function instead, and the
            // reader never leaves the screen they were already in.
            'editor' => [
                'url' => admin_url('data', [$this->custom_table->table_name])
                    . '/{id}/edit?' . CustomValueController::FORM_FRAME_KEY . '=1',
                'hook' => $this->getEditorHook(),
            ],
            'embed' => $this->isEmbed() ? ['type' => $this->embed_parent_type, 'id' => $this->embed_parent_id] : null,
            // the date and times of the cards are in the time zone of the user, and so is now (ISS02835)
            'now' => UserTimezone::nowString(),

            'source' => $is_workflow ? static::SOURCE_WORKFLOW : static::SOURCE_COLUMN,
            'workflow_key' => static::WORKFLOW_KEY,
            'workflow_start' => Define::WORKFLOW_START_KEYNAME,
            'statuses' => $statuses,

            'group_column' => $group_name,
            'swimlane_column' => isset($swimlane_column) ? $swimlane_column->column_name : '',
            'title_column' => isset($title_column) ? $title_column->column_name : '',
            'assignee_column' => isset($assignee_column) ? $assignee_column->column_name : '',
            // "only mine" is read against this one. The assignee column unless
            // the view says otherwise, so a board of requests can follow the
            // person who raised the work rather than the one doing it.
            'mine_column' => $this->mineCreatedUser ? static::MINE_CREATED_USER_KEY
                : (isset($mine_column) ? $mine_column->column_name : ''),
            'limit_column' => isset($limit_column) ? $limit_column->column_name : '',
            // What a card may be edited with without leaving the board: the
            // two fields a stand-up changes most often. Both carry the label
            // and the shape of the editor the browser has to draw.
            'inline' => [
                'assignee' => isset($assignee_column) ? [
                    'label' => strval($assignee_column->column_view_name),
                    'multiple' => $assignee_column->isMultipleEnabled(),
                ] : null,
                'limit' => isset($limit_column) ? [
                    'label' => strval($limit_column->column_view_name),
                    'time' => (array_get($limit_column, 'column_type') == ColumnType::DATETIME),
                ] : null,
            ],
            'age_column' => isset($age_column) ? $age_column->column_name : '',
            'ai_column' => isset($ai_column) ? $ai_column->column_name : '',
            'label_column' => $this->getQuickAddColumnName($title_column),

            // trello-style card extras: photo cover, colored label strip and a
            // small corner badge
            'cover_column' => isset($cover_column) ? $cover_column->column_name : '',
            'cover_fit' => $this->getCoverFit(),
            'labels_column' => isset($labels_column) ? $labels_column->column_name : '',
            'labels_style' => $this->getLabelsStyle(),
            'badge_column' => isset($badge_column) ? $badge_column->column_name : '',
            'badge_label' => isset($badge_column) ? strval($badge_column->column_view_name) : '',

            // a lane is not always measured in cards, and "close to the
            // deadline" / "sitting too long" mean different things per field
            'wip_column' => isset($wip_column) ? $wip_column->column_name : '',
            'wip_format' => $this->buildNumberFormat($wip_column),
            'limit_warn' => $this->getLimitWarn(),
            'age_steps' => $this->getAgeSteps(),

            // the column head can carry a running total of one number column -
            // "how much money is waiting here" - separately from the WIP limit
            'sum_column' => isset($sum_column) ? $sum_column->column_name : '',
            'sum_label' => isset($sum_column) ? strval($sum_column->column_view_name) : '',
            'sum_format' => $this->buildNumberFormat($sum_column),
            'col_age' => boolval($this->custom_view->kanban_col_age),

            'progress_column' => isset($progress_column) ? $progress_column->column_name : '',
            'progress_label' => isset($progress_column) ? strval($progress_column->column_view_name) : '',
            'progress_max' => $this->getProgressMax(),

            // board columns the view does not want to look at. The records
            // behind them are never queried, the browser only needs the keys
            // to leave the columns out.
            'hide_keys' => $hide_keys,

            // Cards the board has to shout about. Unlike done and hide keys
            // these are not read against the board columns, so each key
            // carries the column it belongs to: a card can be blocked by one
            // column while the board is grouped by another.
            'blocked' => $this->getValueKeyList('kanban_blocked_keys'),
            'expedite' => $this->getValueKeyList('kanban_expedite_keys'),

            // "load per column" mode: the counts come from the database, not
            // from the cards that happen to be on the page
            'col_count' => $col_count,
            'col_stats' => (object) $col_stats['flat'],
            // the same figures cut by the swimlane the view was set up with,
            // so a split board can label each cell instead of hiding the lot
            'col_stats_lane' => (object) $col_stats['lanes'],
            // paging, keyword search and the figures all read the saved view by
            // suuid, so a preview of unsaved settings has no url to ask
            'more_url' => $this->preview
                ? '' : admin_url('data', [$this->custom_table->table_name, 'kanbanCards']),
            'view_suuid' => strval($this->custom_view->suuid),

            'groupables' => $groupable_meta,
            'filters' => $filter_meta,
            // what the board starts narrowed to, when it was saved that way
            'preset' => $this->buildPreset($filter_meta, $groupable_meta),
            // An embedded board belongs to whatever it is embedded in, which
            // picks the view itself - a new one there would never be opened.
            // Otherwise the button follows the same rule as every other way of
            // making a view, see canSaveAsView().
            'save_view_url' => $this->preview || $this->isEmbed() || !static::canSaveAsView($this->custom_table)
                ? '' : admin_url('data', [$this->custom_table->table_name, 'kanbanSaveView']),
            'assignees' => isset($assignee_column) ? $this->buildOptions($assignee_column) : [],
            // values of the "mine" column that stand for whoever is looking
            'me' => $this->getMyKeys($this->mineCreatedUser ? static::MINE_CREATED_USER : $mine_column),
            'colors' => $colors,
            // how each card column is painted, in the data list's own terms.
            // Empty for a board that never picked a preset and whose columns
            // carry no appearance either - then the chips below take over.
            'card_styles' => (object) $this->buildCardStyles($card_fields),
            // the word between the values of a multi-value field drawn as
            // shapes: kept in the card for its text, hidden by css (#2159)
            'separate_word' => strval(exmtrans('common.separate_word')),

            'wip' => $this->getWipLimits($group_column, $workflow),
            'wip_enforce' => $this->getWipEnforce(),
            // the rule a column head shows: what has to be true before a card
            // may leave, written where the work happens instead of in a wiki
            'policies' => (object) $this->getPolicies($group_column, $workflow),
            'done_keys' => $this->getDoneKeys($group_column, $workflow, $statuses),
            // Every switch here starts on in the setting form, and the form
            // shows a switch it has no value for as on - its default. So a view
            // saved before the switch existed, or built by a template that
            // never mentions it, has to be read as on here too. Read as off,
            // the setting screen says one thing and the board does another,
            // until the view happens to be saved again.
            'features' => [
                'kpi' => boolval($this->custom_view->kanban_kpi ?? true),
                // Opening a card means opening its form, the way every other
                // screen in the admin opens a record. Switched off, a card
                // opens the read-only drawer instead - which is all a reader
                // without edit rights can be given anyway.
                'editform' => boolval($this->custom_view->kanban_editform ?? true) && $this->isEditable(),
                'quickadd' => boolval($this->custom_view->kanban_quickadd ?? true) && $this->isCreatable(),
                // one record at a time is the only safe way through a workflow,
                // so a bulk status change is offered for plain columns only
                'bulk' => boolval($this->custom_view->kanban_bulk ?? true) && $this->isEditable(),
                'bulk_move' => boolval($this->custom_view->kanban_bulk ?? true) && $this->isEditable() && !$is_workflow,
                'drawer' => boolval($this->custom_view->kanban_drawer ?? true),
                // The drawer is the only place the history is shown, and only
                // a workflow keeps one.
                'history' => $is_workflow && boolval($this->custom_view->kanban_drawer ?? true)
                    && boolval($this->custom_view->kanban_history ?? true),
                'ai' => isset($assignee_column) && isset($ai_column) && $this->isEditable(),
            ],
            'empty_key' => static::EMPTY_KEY,
            'empty_label' => exmtrans('custom_view.kanban_empty_label'),
            'cards' => $cards,
        ];
    }


    /**
     * Board columns of a workflow: the start status, then every status in order.
     *
     * @param Workflow $workflow
     * @return array<int, array<string, mixed>>
     */
    protected function buildWorkflowStatuses($workflow)
    {
        $statuses = [[
            'key' => Define::WORKFLOW_START_KEYNAME,
            'label' => strval($workflow->start_status_name),
            'done' => false,
        ]];

        foreach ($workflow->workflow_statuses_cache as $workflow_status) {
            $statuses[] = [
                'key' => strval($workflow_status->id),
                'label' => strval($workflow_status->status_name),
                'done' => boolval($workflow_status->completed_flg),
            ];
        }

        return $statuses;
    }


    /**
     * Where one record stands in the workflow, and where it may go from there.
     *
     * A move is offered only when an action really changes the status and the
     * logged in user may run it. Everything else - a rejected condition, a
     * missing authority, an approval that still needs other people - keeps the
     * card where it is, exactly like the record detail screen does.
     *
     * @param \Exceedone\Exment\Model\CustomValue $record
     * @param array<int, array<string, mixed>> $statuses
     * @param bool $with_actions whether the moves are needed at all
     * @return array<string, mixed>
     */
    protected function buildWorkflowCard($record, array $statuses, bool $with_actions)
    {
        $workflow_status = $record->workflow_status;
        $status_key = isset($workflow_status) ? strval($workflow_status->id) : Define::WORKFLOW_START_KEYNAME;

        $label = $status_key;
        foreach ($statuses as $status) {
            if ($status['key'] === $status_key) {
                $label = $status['label'];
            }
        }

        $result = [
            'status' => $status_key,
            'status_name' => $label,
            'locked' => boolval($record->lockedWorkflow()),
            'actions' => [],
            'moves' => [],
        ];

        if (!$with_actions) {
            return $result;
        }

        foreach ($record->getWorkflowActions(true) as $workflow_action) {
            $status_to = $workflow_action->getStatusToId($record);
            $status_to = is_nullorempty($status_to) ? '' : strval($status_to);
            $changes = ($status_to !== '' && $status_to !== $status_key);

            $result['actions'][] = [
                'id' => strval($workflow_action->id),
                'name' => strval($workflow_action->action_name),
                'to' => $status_to,
                'changes' => $changes,
            ];

            // first action wins when several lead to the same status, the same
            // order the detail screen lists its buttons in
            if ($changes && !isset($result['moves'][$status_to])) {
                $result['moves'][$status_to] = strval($workflow_action->id);
            }
        }

        return $result;
    }


    /** @var array<string, bool> the columns whose text the card does not carry (textlessColumns) */
    protected $textlessColumns = [];

    /**
     * The columns whose text a card need not carry: their choices are on the board
     * (the group and filter lists), so the browser puts the label back from the value
     * (labelOfValue) for the search, and the card does not draw them. A text read for
     * every card and every such column was most of the weight of a board.
     *
     * @param array<string, mixed> $context
     * @param CustomColumn|null $group_column
     * @return array<string, bool>
     */
    protected function textlessColumns(array $context, $group_column): array
    {
        $drawn = [];
        foreach ([$context['title_column'] ?? null, $context['assignee_column'] ?? null, $context['badge_column'] ?? null,
            $context['limit_column'] ?? null, $context['ai_column'] ?? null, $group_column, $this->getSwimlaneColumn()] as $column) {
            if ($column instanceof CustomColumn) {
                $drawn[$column->column_name] = true;
            }
        }
        $textless = [];
        foreach (array_merge(array_values($context['groupables'] ?? []), array_values($context['filter_columns'] ?? [])) as $column) {
            // a long list carries only the choices of the cards read so far: the cards
            // of "load more" keep their texts there
            if ($column instanceof CustomColumn && !isset($drawn[$column->column_name]) && static::isValueListedColumn($column)
                && ($this->isWholeListColumn($column) || !static::isLongList($column))) {
                $textless[$column->column_name] = true;
            }
        }
        return $textless;
    }

    /**
     * The records the cards point to (a status, a parent issue, a user...), read at
     * once for each table they are in. Each card asked for its own, one query per
     * value not read yet: 174 queries on a board of 1,300 issues.
     *
     * @param \Illuminate\Support\Collection<int, mixed> $records
     * @param array<string, CustomColumn> $value_columns
     * @param array<int, array<string, mixed>> $card_fields
     */
    protected function prefetchLinkedRecords($records, array $value_columns, array $card_fields): void
    {
        $columns = $value_columns;
        foreach ($card_fields as $card_field) {
            $column = $card_field['custom_column'] ?? null;
            if ($column instanceof CustomColumn && intval($column->custom_table_id) === intval($this->custom_table->id)) {
                $columns[$column->column_name] = $column;
            }
        }
        $ids = [];
        $tables = [];
        foreach ($columns as $column) {
            if (!ColumnType::isSelectTable($column->column_type)) {
                continue;
            }
            $target = $column->select_target_table;
            if (!isset($target)) {
                continue;
            }
            $tables[$target->id] = $target;
            foreach ($records as $record) {
                $value = array_get($record, 'value.' . $column->column_name);
                if (is_nullorempty($value)) {
                    continue;
                }
                foreach ((array) toArray($value) as $id) {
                    if (is_numeric($id)) {
                        $ids[$target->id][] = $id;
                    }
                }
            }
        }
        foreach ($ids as $tableId => $list) {
            try {
                $tables[$tableId]->setCustomValueModels(array_values(array_unique($list)));
            } catch (\Throwable $e) {
                // the cards read them one by one, as before
            }
        }
    }

    /**
     * Build every card shown on the board.
     *
     * @param \Illuminate\Support\Collection<int, mixed> $records
     * @param array<string, CustomColumn> $value_columns
     * @param array<int, array<string, mixed>> $card_fields
     * @param CustomColumn|null $title_column
     * @param Workflow|null $workflow
     * @param array<int, array<string, mixed>> $statuses
     * @param CustomColumn|null $cover_column image shown as the card cover
     * @param CustomColumn|null $labels_column values shown as the label strip
     * @param array<string, CustomColumn> $writable_columns columns the board
     *        may write, see getWritableColumns()
     * @return array<int, array<string, mixed>>
     */
    protected function buildCards($records, array $value_columns, array $card_fields, $title_column, $workflow = null, array $statuses = [], $cover_column = null, $labels_column = null, array $writable_columns = [])
    {
        // the moves are only ever used by drag and drop and by the drawer
        $with_actions = !$this->preview && isset($workflow)
            && ($this->isEditable() || boolval($this->custom_view->kanban_drawer ?? true));

        // Which of those columns each card's own form keeps out of the user's
        // hands. Only asked card by card when the form can differ from record
        // to record; otherwise the board carries one answer for every card,
        // see buildBoard().
        $locks_per_card = !empty($writable_columns) && $this->isEditable() && $this->hasFormPriorities();
        // a click opens the edit form: which cards the user may not edit (#2187)
        $noedit_per_card = boolval($this->custom_view->kanban_editform ?? true) && $this->isEditable();

        // one option list shared by every card, not one lookup per card
        $labels_options = [];
        if (isset($labels_column)) {
            foreach ($this->recordValueOptions($labels_column, $records) as $key => $label) {
                $labels_options[strval($key)] = strval($label);
            }
        }

        // CustomValue::getValue() builds a fresh column item on every call, and
        // a card reads every board column twice - raw for the browser to group
        // and filter on, formatted for it to search and show. One item per
        // column, moved from record to record, returns the same values for a
        // fraction of the work. Built here rather than taken from
        // CustomColumn::$column_item: that instance is shared for the whole
        // request, and the options set below would follow it everywhere.
        $items = [];
        // Columns that hold more than one value. A board key is a single
        // value by nature, so those columns are flattened to their first -
        // but the filter panel and "only mine" have to see all of them, or
        // the second person on a card is invisible to both.
        $multiple_columns = [];
        $datetime_columns = [];
        foreach ($value_columns as $column_name => $custom_column) {
            $item = CustomItem::getItem($custom_column);
            if (isset($item)) {
                $items[$column_name] = $item->options(['format' => null, 'disable_currency_symbol' => false]);
            }
            if ($custom_column->isMultipleEnabled()) {
                $multiple_columns[$column_name] = true;
            }
            if (array_get($custom_column, 'column_type') == ColumnType::DATETIME) {
                $datetime_columns[$column_name] = true;
            }
        }

        $this->prefetchLinkedRecords($records, $value_columns, $card_fields);

        // the address of a record is the address of its table and its id (CustomValue::getUrl
        // without options): the address of the table is worked out once, not for each card.
        // A document has an address of its own.
        $url_base = $this->custom_table->table_name == SystemTableName::DOCUMENT
            ? null : admin_urls('data', $this->custom_table->table_name);

        $cards = [];
        foreach ($records as $record) {
            $values = [];
            $texts = [];
            $multi = [];
            foreach ($value_columns as $column_name => $custom_column) {
                $item = array_get($items, $column_name);
                if (!isset($item)) {
                    $values[$column_name] = static::normalizeKey(null);
                    $texts[$column_name] = '';
                    continue;
                }
                $item->setCustomValue($record);
                $raw = $item->value();
                $values[$column_name] = static::pageKey($item, $raw);
                // a date and time in the time zone of the user, as its text and the edit of the deadline (ISS02835)
                if (isset($datetime_columns[$column_name])) {
                    $values[$column_name] = UserTimezone::formatToUser($values[$column_name]);
                }
                // the text only where the browser cannot tell it (textOf in the board
                // script): not for a column whose label it puts back from its lists,
                // not where it is the value itself (a subject, a date, a number)
                if (!isset($this->textlessColumns[$column_name])) {
                    $text = strval($item->text());
                    if ($text !== $values[$column_name]) {
                        $texts[$column_name] = $text;
                    }
                }
                if (isset($multiple_columns[$column_name])) {
                    $keys = static::normalizeKeys($raw);
                    // one value is already in $values; sending it twice would
                    // grow every card payload for nothing
                    if (count($keys) > 1) {
                        $multi[$column_name] = $keys;
                    }
                }
            }

            if ($this->mineCreatedUser) {
                $values[static::MINE_CREATED_USER_KEY] = static::normalizeKey($record->created_user_id);
            }

            $wf = null;
            if (isset($workflow)) {
                $wf = $this->buildWorkflowCard($record, $statuses, $with_actions);
                $values[static::WORKFLOW_KEY] = $wf['status'];
                $texts[static::WORKFLOW_KEY] = $wf['status_name'];
            }

            $fields = [];
            foreach ($card_fields as $card_field) {
                $item = $card_field['column_item'];
                $html = $item->setCustomValue($record)->html();
                // Plain text, the way the reader sees it. html() is escaped
                // markup and strip_tags() leaves its entities alone, so without
                // the decode "R&D" reached the card as "R&amp;D" - the card
                // puts this in as text, never as markup.
                $text = trim(html_entity_decode(strip_tags(strval($html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if (is_nullorempty($html) && is_nullorempty($text)) {
                    continue;
                }

                // What this field is worth as a board key: which color the
                // value wears, and which icon the row named for it. Read off
                // $values for a column of this table, which has it already,
                // and off the field's own item for everything else - the
                // workflow status, the parent record, a column of a parent
                // table, none of which are board columns.
                $value = isset($card_field['custom_column'])
                    ? array_get($values, $card_field['custom_column']->column_name, '')
                    : static::pageKey($item, $item->value());

                $field = [
                    'label' => $card_field['label'],
                    'html' => strval($html),
                    'text' => $text,
                    'name' => $card_field['name'],
                    // which row of the card setting this came from, so the
                    // browser can look its painting up in `card_styles`
                    'key' => $card_field['key'],
                    'value' => $value,
                    'pos' => $card_field['pos'],
                    'icon' => static::resolveIcon($card_field['icon'], $value),
                ];

                // A multi-value column drawn as shapes: one shape per value,
                // each in the color of its own value, as the data list draws
                // it (#2159). Only sent where there is more than one value.
                $parts = $this->buildFieldParts($card_field, $item);
                if (!empty($parts)) {
                    $field['parts'] = $parts;
                }

                $fields[] = $field;
            }

            // when this record arrived in the column it now sits in: the last
            // workflow step on a workflow board, the last edit otherwise. The
            // board averages it per column to show where work piles up.
            $entered = null;
            if (isset($workflow)) {
                $workflow_value = $record->workflow_value;
                $entered = isset($workflow_value)
                    ? ($workflow_value->updated_at ?: $workflow_value->created_at)
                    : $record->created_at;
            } else {
                $entered = $record->updated_at ?: $record->created_at;
            }

            $card = [
                'id' => $record->id,
                'label' => strval($record->getLabel()),
                'entered' => isset($entered) ? UserTimezone::display($entered, UserTimezone::DB_FORMAT) : '',
                // the edit lock: a write from the board sends it back, so a
                // record somebody else saved since this card was read is
                // refused instead of overwritten (CustomTable::validatorLock)
                'updated_at' => isset($record->updated_at) ? \Carbon\Carbon::parse($record->updated_at)->format('Y-m-d H:i:s') : '',
                // the title column is one of the value columns, so its text
                // has already been read once for this record
                'title' => isset($title_column)
                    ? strval(array_get($texts, $title_column->column_name, '')) : '',
                'url' => isset($url_base) ? url_join($url_base, $record->id) : $record->getUrl(),
                'values' => $values,
                // only the columns that carry more than one value, so a board
                // of single-value columns pays nothing for this
                'multi' => (object) $multi,
                // an object even when empty, as the browser writes into it
                'texts' => (object) $texts,
                'fields' => $fields,
                'cover' => isset($cover_column) ? $this->buildCoverUrl($record, $cover_column) : '',
                'labels' => isset($labels_column)
                    ? $this->buildCardLabels($record, $labels_column, $labels_options,
                        array_get($items, $labels_column->column_name) ? $items[$labels_column->column_name]->value() : null)
                    : [],
                'wf' => $wf,
            ];
            // a card the user may not edit opens the drawer, not a form that
            // flashes and closes (#2187); only those cards carry it
            if ($noedit_per_card && $record->enableEdit(true) !== true) {
                $card['noedit'] = true;
            }
            if ($locks_per_card) {
                $locked = $this->getLockedColumns($writable_columns, $record);
                // most cards have none, and an empty list on each of them
                // would be weight for nothing
                if (!empty($locked)) {
                    $card['locked'] = $locked;
                }
            }
            $cards[] = $card;
        }

        return $cards;
    }


    /**
     * Public url of the card cover image. Empty when the record has none.
     * A multi-image column shows its first image, the same way the grid does.
     *
     * @param CustomValue $record
     * @param CustomColumn $cover_column
     * @return string
     */
    protected function buildCoverUrl($record, $cover_column)
    {
        $path = $record->getValue($cover_column);
        // the values of a column that allows several (#2186)
        if ($path instanceof \Illuminate\Support\Collection) {
            $path = $path->first();
        }
        if (is_array($path)) {
            $path = count($path) > 0 ? reset($path) : null;
        }
        if (is_nullorempty($path) || !is_string($path)) {
            return '';
        }

        return strval(ExmentFile::getUrl($path) ?? '');
    }


    /**
     * Every label of one record: key for the color map, label for the eye.
     * Unlike a board key a card may carry several labels, so nothing is
     * flattened here - this is what makes a multi-value column usable.
     *
     * @param CustomValue $record
     * @param CustomColumn $labels_column
     * @param array<string, string> $labels_options
     * @param mixed $raw stored value of the labels column, read from the record when null
     * @return array<int, array<string, string>>
     */
    protected function buildCardLabels($record, $labels_column, array $labels_options, $raw = null)
    {
        if (!isset($raw)) {
            $raw = $record->getValue($labels_column);
        }

        // every value of a multiple column (an array or a Collection), not only the first (#2164)
        $labels = [];
        foreach (static::normalizeKeys($raw) as $key) {
            $labels[] = ['key' => $key, 'label' => array_get($labels_options, $key, $key)];
        }

        return $labels;
    }


    /**
     * The values of a card field one by one, for a multi-value column whose
     * card style draws every value as a shape of its own (#2159).
     *
     * Empty where the field is drawn as one piece: no cell style, a style
     * that is not a shape, a column that holds one value, or a record with
     * fewer than two values. A value the cell style may not paint (a
     * reference the viewer cannot open) is sent without its value, so its
     * shape cannot wear the color of what it points at.
     *
     * @param array<string, mixed> $card_field
     * @param mixed $item the field's column item, already set to the record
     * @return array<int, array{value: string, text: string}>
     */
    protected function buildFieldParts(array $card_field, $item): array
    {
        $cell = array_get($card_field, 'cell');
        if (!is_array($cell) || !GridCellStyle::isBlockStyleName(array_get($cell, 'grid_style'))) {
            return [];
        }
        if (!($item instanceof CustomItem) || !$item->isMultipleEnabled()) {
            return [];
        }

        $parts = [];
        foreach ($item->textParts() as $part) {
            $parts[] = [
                'value' => $part['styled'] ? static::normalizeKey($part['value']) : '',
                'text' => $part['text'],
            ];
        }

        return count($parts) > 1 ? $parts : [];
    }


    /**
     * Card fields, taken from the view columns plus their kanban options.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function getCardFields()
    {
        $card_fields = [];
        foreach ($this->custom_view->custom_view_columns_cache as $custom_view_column) {
            $item = $custom_view_column->column_item;
            if (!isset($item)) {
                continue;
            }
            $item = $item->label(array_get($custom_view_column, 'view_column_name'));

            $custom_column = $custom_view_column->custom_column;
            $card_fields[] = [
                'column_item' => $item,
                'custom_column' => (isset($custom_column) && $custom_column->custom_table_id == $this->custom_table->id) ? $custom_column : null,
                'label' => strval($item->label()),
                'name' => isset($custom_column) ? $custom_column->column_name : ('c' . $custom_view_column->id),
                // The row is the key, not the column: the same column may be
                // put on the card twice, at two positions, wearing two looks.
                'key' => strval($custom_view_column->id),
                'pos' => $custom_view_column->kanban_position ?: static::POS_META,
                'cell' => $this->getCardCellStyle($custom_view_column, $custom_column),
                'icon' => strval($custom_view_column->kanban_icon),
            ];
        }

        return $card_fields;
    }


    /**
     * How one card column is painted, in the same terms the data list uses.
     *
     * Two levels, read in this order:
     *
     *   1. the preset this board picked for the row. A view exists to show
     *      the same table another way, so what it says wins - exactly as it
     *      does in the data list.
     *   2. the column's own appearance, preset or hand-made. A column that
     *      already knows how it looks now looks that way on a card too,
     *      without anyone configuring the board.
     *
     * A row with no column of this table behind it - the workflow status, a
     * system column, the parent record - can only take the first, and takes
     * the preset as it stands: per-value colors are a column's own setting,
     * and there is no column here to hold them.
     *
     * @param \Exceedone\Exment\Model\CustomViewColumn $custom_view_column
     * @param CustomColumn|null $custom_column
     * @return array<string, mixed>|null
     */
    protected function getCardCellStyle($custom_view_column, $custom_column)
    {
        $preset_key = $custom_view_column->getOption('grid_preset');

        if (!isset($custom_column)) {
            $options = CellStylePreset::resolveOptions($preset_key);

            return is_nullorempty($options) ? null : $options;
        }

        if (!is_nullorempty($preset_key)) {
            $cell_style = GridCellStyle::make($custom_column, $preset_key);

            return isset($cell_style) ? $cell_style->toOptions() : null;
        }

        $cell_style = GridCellStyle::make($custom_column);
        if (!isset($cell_style)) {
            return null;
        }

        $options = $cell_style->toOptions();

        // A column that named colors but no shape has nothing to lend the
        // card. The data list draws such a value plainly - it has a header
        // row saying which column it is - while a card would be left with a
        // bare value and no way to tell what it is a value of.
        return array_get($options, 'grid_style') === GridCellStyle::STYLE_PLAIN ? null : $options;
    }


    /**
     * The painting of every styled card column, by row.
     *
     * Sent once for the board instead of once per card: the settings are the
     * same on all of them, and a per-value color list repeated three hundred
     * times is a payload nobody reads.
     *
     * @param array<int, array<string, mixed>> $card_fields
     * @return array<string, array<string, mixed>>
     */
    protected function buildCardStyles(array $card_fields)
    {
        $styles = [];
        foreach ($card_fields as $card_field) {
            if (!is_nullorempty($card_field['cell'])) {
                $styles[$card_field['key']] = $card_field['cell'];
            }
        }

        return $styles;
    }


    /**
     * Columns offered in the filter panel.
     *
     * @param array<int, CustomColumn> $groupables
     * @param CustomColumn|null $assignee_column
     * @param array<int, array<string, mixed>> $card_fields
     * @param CustomColumn|null $labels_column
     * @return array<int, CustomColumn>
     */
    protected function getFilterColumns(array $groupables, $assignee_column, array $card_fields, $labels_column = null)
    {
        // What the view asked for, when it asked. Picking up every column the
        // board happens to read gives a wide table a panel of a dozen selects,
        // most of which nobody filters by.
        $chosen = $this->getChosenFilterColumns();
        if (!empty($chosen)) {
            return $chosen;
        }

        $columns = [];
        foreach ($groupables as $custom_column) {
            $columns[$custom_column->id] = $custom_column;
        }
        if (static::isValueListedColumn($assignee_column)) {
            $columns[$assignee_column->id] = $assignee_column;
        }
        foreach ($card_fields as $card_field) {
            $custom_column = $card_field['custom_column'];
            if (static::isValueListedColumn($custom_column)) {
                $columns[$custom_column->id] = $custom_column;
            }
        }
        if (isset($labels_column)) {
            $columns[$labels_column->id] = $labels_column;
        }

        return array_values($columns);
    }


    /**
     * Filter columns the view names itself, in the order they were picked.
     *
     * Empty means "the view has not said", not "no filters": an empty panel
     * would leave a board with no way to narrow itself down at all.
     *
     * @return array<int, CustomColumn>
     */
    protected function getChosenFilterColumns()
    {
        $columns = [];
        foreach ((array)$this->custom_view->kanban_filter_column_ids as $column_id) {
            $custom_column = $this->getColumnById($column_id);
            // a column since dropped from the table, or one whose values
            // cannot be listed, has nothing to put in the panel
            if (isset($custom_column) && static::isValueListedColumn($custom_column)) {
                $columns[$custom_column->id] = $custom_column;
            }
        }

        return array_values($columns);
    }


    /**
     * The column the "only mine" filter is read against.
     *
     * @param CustomColumn|null $assignee_column
     * @return CustomColumn|null
     */
    protected function getMineColumn($assignee_column)
    {
        $custom_column = $this->getColumnById($this->custom_view->kanban_mine_column_id);
        if (isset($custom_column) && static::isValueListedColumn($custom_column)) {
            return $custom_column;
        }

        // on most boards "mine" and "assigned to me" are the same sentence
        return $assignee_column;
    }


    /**
     * Name / label / options of the given columns, for the browser.
     *
     * @param array<int, CustomColumn> $custom_columns
     * @param array<int, array<string, mixed>> $cards the cards the lists are for,
     *        see cardValueOptions()
     * @return array<int, array<string, mixed>>
     */
    protected function buildColumnMeta(array $custom_columns, array $cards = [])
    {
        $meta = [];
        foreach ($custom_columns as $custom_column) {
            $meta[] = [
                'name' => $custom_column->column_name,
                'label' => strval($custom_column->column_view_name),
                'options' => $this->buildOptions($custom_column, $cards),
            ];
        }

        return $meta;
    }


    /**
     * Selectable values of one column.
     *
     * @param CustomColumn $custom_column
     * @param array<int, array<string, mixed>>|null $cards the cards the list is
     *        for, see cardValueOptions(); null for the whole list
     * @return array<int, array<string, string>>
     */
    protected function buildOptions($custom_column, ?array $cards = null)
    {
        $options = [];
        if (!static::isValueListedColumn($custom_column)) {
            return $options;
        }

        $list = is_null($cards) ? $this->boardValueOptions($custom_column) : $this->cardValueOptions($custom_column, $cards);
        foreach ($list as $key => $label) {
            $options[] = ['key' => strval($key), 'label' => strval($label)];
        }

        return $options;
    }


    /**
     * Fixed color per value, so the same value always looks the same.
     *
     * @param array<string, CustomColumn> $value_columns
     * @param array<int, array<string, mixed>> $cards the cards the colours are
     *        for, see cardValueOptions()
     * @return array<string, array<string, string>>
     */
    protected function buildColors(array $value_columns, array $cards = [])
    {
        $colors = [];
        foreach ($value_columns as $column_name => $custom_column) {
            if (!static::isValueListedColumn($custom_column)) {
                continue;
            }
            // the data list already lets a column say what each value looks
            // like. Reuse those colors so one value never wears two of them,
            // and fall back to the palette for the values left unset.
            $picked = GridCellStyle::valueColorsOf($custom_column);

            $map = [];
            $index = 0;
            foreach ($this->cardValueOptions($custom_column, $cards) as $key => $label) {
                // read by key, not by dotted path: a value may hold a dot
                // itself ("1.5", "v2.0"), and array_get() would take it for a
                // step into a nested array and never find the color
                $color = $picked[strval($key)]['color'] ?? null;
                $map[strval($key)] = $color ?: static::PALETTE[$index % count(static::PALETTE)];
                $index++;
            }
            $colors[$column_name] = $map;
        }

        return $colors;
    }


    /**
     * The export follows the board.
     *
     * A hidden column is not part of what this view shows, so its records are
     * not part of what it exports either - otherwise the file would disagree
     * with the screen it came from.
     *
     * @return \ExmentAdminCore\Admin\Grid
     */
    protected function getExportGrid()
    {
        $grid = parent::getExportGrid();

        $group_column = null;
        $workflow = null;
        if ($this->getSource() == static::SOURCE_WORKFLOW) {
            $workflow = Workflow::getWorkflowByTable($this->custom_table);
        } else {
            $group_column = $this->getGroupColumn();
        }
        if (!isset($workflow) && !isset($group_column)) {
            return $grid;
        }

        $hide_keys = $this->getHideKeys($group_column, $workflow);
        if (!empty($hide_keys)) {
            $this->applyBoardKeys($grid->model(), $group_column, $workflow, $hide_keys, true);
        }

        return $grid;
    }


    /**
     * Every column of a card the browser needs, resolved once.
     *
     * The load-more endpoint builds cards for an already drawn board, so it
     * needs exactly the same set - keeping it in one place is what stops the
     * two paths from drifting apart.
     *
     * @param CustomColumn|null $group_column
     * @param Workflow|null $workflow
     * @return array<string, mixed>
     */
    protected function buildCardContext($group_column, $workflow)
    {
        $context = [
            'statuses' => isset($workflow) ? $this->buildWorkflowStatuses($workflow) : [],
            'groupables' => $this->getGroupableColumns(),
            'title_column' => $this->getColumnById($this->custom_view->kanban_title_column_id),
            'assignee_column' => $this->getColumnById($this->custom_view->kanban_assignee_column_id),
            'limit_column' => $this->getDateColumnById($this->custom_view->kanban_limit_column_id),
            'age_column' => $this->getDateColumnById($this->custom_view->kanban_age_column_id),
            'ai_column' => $this->getSelectColumn($this->custom_view->kanban_ai_column_id),
            'wip_column' => $this->getNumberColumnById($this->custom_view->kanban_wip_column_id),
            'cover_column' => $this->getImageColumnById($this->custom_view->kanban_cover_column_id),
            'labels_column' => $this->getSelectableColumnById($this->custom_view->kanban_labels_column_id),
            'badge_column' => $this->getBadgeColumnById($this->custom_view->kanban_badge_column_id),
            'sum_column' => $this->getNumberColumnById($this->custom_view->kanban_sum_column_id),
            'progress_column' => $this->getNumberColumnById($this->custom_view->kanban_progress_column_id),
            'card_fields' => $this->getCardFields(),
        ];

        $this->mineCreatedUser = strval($this->custom_view->kanban_mine_column_id) === static::MINE_CREATED_USER;
        $context['mine_column'] = $this->mineCreatedUser ? null : $this->getMineColumn($context['assignee_column']);
        $context['filter_columns'] = $this->getFilterColumns(
            $context['groupables'],
            $context['assignee_column'],
            $context['card_fields'],
            $context['labels_column']
        );

        // every column whose raw value the browser needs
        $value_columns = [];
        foreach ($context['groupables'] as $custom_column) {
            $value_columns[$custom_column->column_name] = $custom_column;
        }
        foreach (['title_column', 'assignee_column', 'mine_column', 'limit_column', 'age_column', 'ai_column', 'wip_column',
            'labels_column', 'badge_column', 'sum_column', 'progress_column', ] as $name) {
            $custom_column = $context[$name];
            if (isset($custom_column)) {
                $value_columns[$custom_column->column_name] = $custom_column;
            }
        }
        foreach ($context['card_fields'] as $card_field) {
            if (isset($card_field['custom_column'])) {
                $value_columns[$card_field['custom_column']->column_name] = $card_field['custom_column'];
            }
        }
        // A filter column named by the view need not be on the card at all, and
        // the panel can only match what the card carries.
        foreach ($context['filter_columns'] as $custom_column) {
            $value_columns[$custom_column->column_name] = $custom_column;
        }
        $context['value_columns'] = $value_columns;
        $context['writable_columns'] = $this->getWritableColumns($context);
        $this->textlessColumns = $this->textlessColumns($context, $group_column);

        return $context;
    }


    /**
     * Every column of this table the board can write: the board column - any
     * groupable one, since the reader may re-group the board and drag along
     * another - the swimlane, which is one of those, the assignee and the due
     * date.
     *
     * @param array<string, mixed> $context columns resolved by buildCardContext
     * @return array<string, CustomColumn>
     */
    protected function getWritableColumns(array $context)
    {
        $columns = [];
        foreach ($context['groupables'] as $custom_column) {
            $columns[$custom_column->column_name] = $custom_column;
        }
        foreach (['assignee_column', 'limit_column'] as $name) {
            $custom_column = $context[$name];
            if (isset($custom_column)) {
                $columns[$custom_column->column_name] = $custom_column;
            }
        }

        return $columns;
    }


    /**
     * The columns the board may not write on a record.
     *
     * A move, an assignment or a due date set on the board stands in for the
     * record's edit page, and the server holds it to that page's rules (see
     * GridInlineEditor::SCREEN_WRITE_KEY): a column the form does not offer,
     * or offers view only, read only, hidden or internal, and one a calc
     * formula reads - the board cannot recalculate the result. The board asks
     * the same question first, so a card does not move and spring back.
     *
     * @param array<string, CustomColumn> $columns
     * @param CustomValue|null $record null asks for every record alike, which
     *        is the answer when the table has no form priorities
     * @return array<int, string> column names
     */
    protected function getLockedColumns(array $columns, $record = null)
    {
        $locked = [];
        foreach ($columns as $name => $custom_column) {
            if (!GridInlineEditor::isFormEditableColumn($this->custom_table, $record, $custom_column)
                || GridInlineEditor::isCalcInput($custom_column)
                // every card is a record that already exists, and such a
                // column is only ever set when one is created
                || (!isset($record) && boolval($custom_column->getOption('init_only')))) {
                $locked[] = strval($name);
            }
        }

        return $locked;
    }


    /**
     * Whether the form a record opens with can differ from record to record.
     *
     * @return bool
     */
    protected function hasFormPriorities(): bool
    {
        return $this->custom_table->custom_form_priorities->count() > 0;
    }


    /**
     * The board query: the view's own filter and sort, minus the columns the
     * view hides.
     *
     * @param CustomColumn|null $group_column
     * @param Workflow|null $workflow
     * @param array<int, string> $hide_keys
     * @return \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>
     */
    protected function newBoardQuery($group_column, $workflow, array $hide_keys)
    {
        $query = $this->custom_table->getValueQuery();
        // each board column is its own query, and so is the export grid: the
        // search service has to start fresh or it leaves out a join it thinks
        // it already made
        $this->custom_view->resetSearchService();
        $this->custom_view->filterSortModel($query);
        // A column is read a slice at a time, and the view's own sort rarely
        // tells every record apart - a priority, a due date, or no sort at all.
        // The database may then hand tied rows back in a different order for
        // each slice, and "load more" would skip some and repeat others. The
        // id settles every tie the same way each time. Not when the view sorts by the id
        // already: SQL Server refuses the same column twice in ORDER BY.
        if (!\Exceedone\Exment\Database\Eloquent\ExtendedBuilder::sortsById($query, getDBTableName($this->custom_table))) {
            $query->orderBy(getDBTableName($this->custom_table) . '.id');
        }
        $this->applyEmbedFilter($query);
        $this->applyBoardState($query);
        if (isset($workflow)) {
            // without this every card would run its own query for the status
            $query->with(['workflow_value', 'workflow_value.workflow_status']);
        }
        if (!empty($hide_keys)) {
            $this->applyBoardKeys($query, $group_column, $workflow, $hide_keys, true);
        }
        $this->selectStoredColumns($query);

        return $query;
    }


    /** @var array<string, array<int, string>> table => its columns that are not index columns */
    protected static $stored_columns = [];

    /**
     * Read the record's own columns, not the index columns (column_<hash>).
     *
     * Those are generated from value - MySQL / MariaDB compute each one from
     * the JSON of every row read - and a card never reads them: the model
     * takes its values from value. On a table of 2,400 issues with long
     * texts and twenty index columns, a board column query took 1.5s with
     * `table.*` and 0.08s without them. The columns stay usable in where and
     * order by, which is all the board asks of them.
     *
     * @param \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model> $query
     * @return void
     */
    protected function selectStoredColumns($query)
    {
        $base = $query->getQuery();
        $table = getDBTableName($this->custom_table);
        $all = $table . '.*';
        // something else chose the columns: leave it alone, but for the typed columns and value_original a card of a
        // table without the JSON copy reads its value from (ShadowlessQuery)
        if (!is_null($base->columns) && !in_array($all, $base->columns, true)) {
            foreach (\Exceedone\Exment\Services\Storage\ShadowlessQuery::valueSelectColumns($this->custom_table, $table) as $column) {
                if (!in_array($column, $base->columns, true)) {
                    $base->columns[] = $column;
                }
            }
            return;
        }
        if (!array_key_exists($table, static::$stored_columns)) {
            try {
                $columns = \Schema::connection($query->getModel()->getConnectionName())->getColumnListing($table);
            } catch (\Throwable $e) {
                $columns = [];
            }
            // Not the staging columns of the hybrid storage either (pcol_<suuid>, value_original): a card takes its values from
            // value, and a row read without them gives the JSON shadow, which is the public value (PublicValueResolver). So a
            // converted table is read as cheaply as a JSON one, and this list is the same before and after a conversion.
            static::$stored_columns[$table] = array_values(array_filter($columns, function ($column) {
                return strpos($column, 'column_') !== 0 && !\Exceedone\Exment\Services\Storage\PhysicalNaming::isInternalAttribute($column);
            }));
        }
        $stored = static::$stored_columns[$table];
        if (empty($stored) || !in_array('id', $stored, true) || !in_array('value', $stored, true)) {
            return;
        }
        // a table whose JSON keeps no copy of the single-valued columns (CLEANED): the value of a card is read from the
        // typed columns and value_original, which are selected then (ShadowlessQuery); the index columns stay out
        $stored = array_merge($stored, \Exceedone\Exment\Services\Storage\ShadowlessQuery::valueSelectColumns($this->custom_table));
        $qualified = array_map(function ($column) use ($table) {
            return $table . '.' . $column;
        }, $stored);
        if (is_null($base->columns)) {
            $base->columns = $qualified;
            return;
        }
        $at = array_search($all, $base->columns, true);
        if ($at === false || !is_int($at)) {
            $base->columns = array_merge($base->columns, $qualified);
            return;
        }
        array_splice($base->columns, $at, 1, $qualified);
    }


    /**
     * The board columns that can hold a record, for the query of each column: a board
     * grouped by a column with many choices (the statuses of every project) has many
     * columns that hold nothing, and each was a query of its own. One query reads the
     * values in use. Only for a column of one value; a workflow, or a column of several
     * values, keeps every board column (its records are found otherwise).
     *
     * @param CustomColumn|null $group_column
     * @param Workflow|null $workflow
     * @param array<int, string> $hide_keys
     * @param array<int, string> $keys
     * @return array<int, string>
     */
    protected function keysWithRecords($group_column, $workflow, array $hide_keys, array $keys)
    {
        if (isset($workflow) || !isset($group_column) || boolval($group_column->isMultipleEnabled())) {
            return $keys;
        }
        try {
            $query = $this->custom_table->getValueQuery();
            $this->custom_view->resetSearchService();
            $this->custom_view->filterSortModel($query, ['sort' => false]);
            $this->applyEmbedFilter($query);
            $this->applyBoardState($query);
            if (!empty($hide_keys)) {
                $this->applyBoardKeys($query, $group_column, $workflow, $hide_keys, true);
            }
            $base = $query->toBase();
            $base->orders = null;
            $base->limit = null;
            $base->offset = null;
            $expr = \DB::connection()->getQueryGrammar()->wrap($this->columnKey($group_column));
            $base->columns = [\DB::raw('distinct ' . $expr . ' as kb_key')];
            $present = array_map(function ($value) {
                return is_null($value) ? '' : strval($value);
            }, $base->pluck('kb_key')->all());
        } catch (\Throwable $e) {
            // the board as before: every column asked
            return $keys;
        }

        $real = $this->getRealBoardKeys($group_column);
        // the empty column: no value, or a value that is not one of the choices
        $hasEmpty = count(array_filter($present, function ($value) use ($real) {
            return $value === '' || !in_array($value, $real, true);
        })) > 0;

        return array_values(array_filter($keys, function ($key) use ($present, $hasEmpty) {
            return $key === static::EMPTY_KEY ? $hasEmpty : in_array(strval($key), $present, true);
        }));
    }


    /** @var bool|null whether the database numbers rows per group (window functions) */
    protected static $windowFunctions;

    /**
     * Whether the database has window functions: MySQL 8.0, MariaDB 10.2, SQL Server.
     * MySQL 5.7, which Exment still takes, has not.
     */
    public static function supportsWindowFunctions(): bool
    {
        if (isset(static::$windowFunctions)) {
            return static::$windowFunctions;
        }
        try {
            $connection = \DB::connection();
            $driver = $connection->getDriverName();
            if ($driver === 'sqlsrv') {
                return static::$windowFunctions = true;
            }
            if (!in_array($driver, ['mysql', 'mariadb'], true)) {
                return static::$windowFunctions = false;
            }
            $version = strval($connection->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION));
            if (stripos($version, 'mariadb') !== false || $driver === 'mariadb') {
                preg_match('/(\d+\.\d+\.\d+)-mariadb/i', $version, $m);
                return static::$windowFunctions = version_compare($m[1] ?? $version, '10.2.0', '>=');
            }
            return static::$windowFunctions = version_compare($version, '8.0.0', '>=');
        } catch (\Throwable $e) {
            return static::$windowFunctions = false;
        }
    }

    /**
     * The first $count records of each board column in one query, each column in its
     * own order (the view's sort, then the id): the rows of the board query numbered
     * per column - ROW_NUMBER() OVER (PARTITION BY the column ORDER BY the sort) - and
     * the first $count of each kept. The same records as a query per column, without a
     * round trip each. Null (ask column by column) on a database without window
     * functions, for a workflow or a column of several values, or a sort it cannot copy.
     *
     * @param CustomColumn|null $group_column
     * @param Workflow|null $workflow
     * @param array<int, string> $hide_keys
     * @param array<int, string> $keys
     * @return \Illuminate\Support\Collection<int, mixed>|null
     */
    protected function windowedColumnRecords($group_column, $workflow, array $hide_keys, array $keys, int $count)
    {
        if (count($keys) < 2 || isset($workflow) || !isset($group_column) || boolval($group_column->isMultipleEnabled())
            || !static::supportsWindowFunctions()) {
            return null;
        }
        try {
            $query = $this->newBoardQuery($group_column, $workflow, $hide_keys);
            $this->applyBoardKeys($query, $group_column, $workflow, $keys, false);
            $base = $query->toBase();
            if (!empty($base->bindings['order']) || !empty($base->unions) || isset($base->limit) || isset($base->offset)) {
                return null;
            }
            $grammar = \DB::connection()->getQueryGrammar();
            $orders = [];
            foreach ($base->orders ?? [] as $order) {
                if (isset($order['column'])) {
                    $orders[] = $grammar->wrap($order['column']) . ' ' . (strtolower(strval($order['direction'] ?? 'asc')) === 'desc' ? 'desc' : 'asc');
                } elseif (($order['type'] ?? null) === 'Raw' && isset($order['sql'])) {
                    $orders[] = strval($order['sql']);
                } else {
                    return null;
                }
            }
            if (empty($orders)) {
                return null;
            }

            // the board column of a row, the way the board names it: a choice, or
            // the empty column (no value, or a value that is not a choice)
            $expr = $grammar->wrap($this->columnKey($group_column));
            $real = $this->getRealBoardKeys($group_column);
            $partition = empty($real)
                ? "''"
                : 'case when ' . $expr . ' in (' . implode(', ', array_fill(0, count($real), '?')) . ') then ' . $expr . " else '' end";

            $db_table = getDBTableName($this->custom_table);
            if (empty($base->columns)) {
                $base->columns = [$db_table . '.*'];
            }
            $base->selectRaw('row_number() over (partition by ' . $partition . ' order by ' . implode(', ', $orders) . ') as kb_rn', $real);
            // the order is the one of each column now (SQL Server takes no order in a derived table)
            $base->orders = null;

            $model = $this->custom_table->getValueModel();
            $records = $model->newModelQuery()
                ->fromSub($base, $db_table)
                ->where('kb_rn', '<=', $count)
                ->orderBy('kb_rn')
                ->get();
            foreach ($records as $record) {
                unset($record->kb_rn);
            }
            return $records;
        } catch (\Throwable $e) {
            \Log::warning('[Exment] kanban: one query for the columns: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * The board query narrowed to one board column.
     *
     * @param CustomColumn|null $group_column
     * @param Workflow|null $workflow
     * @param array<int, string> $hide_keys
     * @param string $key
     * @return \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>
     */
    protected function buildColumnQuery($group_column, $workflow, array $hide_keys, $key)
    {
        $query = $this->newBoardQuery($group_column, $workflow, $hide_keys);
        $this->applyBoardKeys($query, $group_column, $workflow, [$key], false);

        return $query;
    }


    /**
     * Narrow a query to one swimlane.
     *
     * The board calls a record with no value there the empty lane, and so does
     * the aggregate that counted it, so null and "" have to answer to the same
     * key here as well.
     *
     * @param \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model> $query
     * @param CustomColumn $lane_column
     * @param string $lane
     * @return void
     */
    protected function applyLaneKey($query, $lane_column, string $lane)
    {
        $grammar = \DB::connection()->getQueryGrammar();
        $expr = $grammar->wrap($this->columnKey($lane_column));

        if ($lane === static::EMPTY_KEY) {
            $query->whereRaw('(' . $this->sqlBlank($expr, $lane_column) . ')');
            return;
        }

        // by the query builder: a typed column is compared with a value of its type
        $query->where($this->columnKey($lane_column), $lane);
    }


    /**
     * What the board is narrowed to on screen - the filter panel, the keyword
     * and the "only ..." switches - or null for the whole board.
     *
     * A board read per column holds the first slice of every column only, so
     * filtering in the browser could only ever find what had already arrived
     * (#2185). The same filters are said in sql here instead, and every query
     * the cards, the paging and the column figures are read from goes through
     * applyBoardState(). The browser still filters what it is given by its own
     * rules, so this may be a little wider than the board, never narrower.
     *
     * @var array<string, mixed>|null
     */
    protected $board_state = null;

    /** @var array<string, mixed>|null what applyBoardState() reads, worked out once per request */
    protected $board_state_parts = null;

    /**
     * Narrow every read of this board to what the browser has on screen.
     *
     * @param array<string, mixed> $state the shape the board saves a view with:
     *        filters, keyword and only (group and swimlane are not filters)
     * @return $this
     */
    public function setBoardState(array $state)
    {
        $clean = $this->sanitizeState($state);
        $this->board_state = null;
        $this->board_state_parts = null;
        if (!empty($clean['filters']) || $clean['keyword'] !== '' || !empty($clean['only'])) {
            $this->board_state = [
                'filters' => $clean['filters'],
                'keyword' => $clean['keyword'],
                'only' => $clean['only'],
            ];
        }

        return $this;
    }

    /**
     * Whether the reads of this board are narrowed, see setBoardState().
     */
    public function hasBoardState(): bool
    {
        return isset($this->board_state);
    }

    /**
     * The board columns and the card columns the filters are read against.
     *
     * @return array<string, mixed>
     */
    protected function boardStateParts(): array
    {
        if (isset($this->board_state_parts)) {
            return $this->board_state_parts;
        }

        $group_column = null;
        $workflow = null;
        if ($this->getSource() == static::SOURCE_WORKFLOW) {
            $workflow = Workflow::getWorkflowByTable($this->custom_table);
        } else {
            $group_column = $this->getGroupColumn();
        }

        return $this->board_state_parts = [
            'group_column' => $group_column,
            'workflow' => $workflow,
            'context' => $this->buildCardContext($group_column, $workflow),
        ];
    }

    /**
     * Narrow a board query to the cards the filters on screen let through.
     *
     * Each filter is the sql twin of the one visible() runs in the browser. A
     * filter that cannot match anything there - "only overdue" on a board
     * without a due date - matches nothing here either.
     *
     * @param \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model> $query
     * @return void
     */
    protected function applyBoardState($query)
    {
        if (!isset($this->board_state)) {
            return;
        }
        $state = $this->board_state;
        $parts = $this->boardStateParts();
        $group_column = $parts['group_column'];
        $workflow = $parts['workflow'];
        $context = $parts['context'];
        $grammar = \DB::connection()->getQueryGrammar();

        // the filter panel, the label strip among it: any value a card holds
        // in the column is a match
        foreach ((array)$state['filters'] as $name => $value) {
            $value = strval($value);
            if ($name === static::WORKFLOW_KEY) {
                if (isset($workflow)) {
                    $this->applyBoardKeys($query, null, $workflow, [$value], false);
                } else {
                    $query->whereRaw('1 = 0');
                }
                continue;
            }
            $custom_column = $this->columnByName(strval($name));
            if (!isset($custom_column)) {
                $query->whereRaw('1 = 0');
                continue;
            }
            $this->whereHolds($query, $custom_column, [$value]);
        }

        if ($state['keyword'] !== '') {
            $this->applyKeyword($query, $state['keyword'], $this->keywordColumns($context['value_columns']));
        }

        $only = (array)$state['only'];

        // past the due date and not finished: slaOf() in the browser
        if (!empty($only['over'])) {
            $limit_column = $context['limit_column'];
            if (!isset($limit_column)) {
                $query->whereRaw('1 = 0');
            } else {
                $due = $grammar->wrap($this->columnKey($limit_column));
                $query->whereRaw('(' . $this->sqlFilled($due, $limit_column) . ' and ' . $due . ' < ' . $this->sqlNow() . ')');
                $done = $this->getDoneKeys($group_column, $workflow, $context['statuses']);
                if (!empty($done)) {
                    $this->applyBoardKeys($query, $group_column, $workflow, $done, true);
                }
            }
        }

        if (!empty($only['unassigned'])) {
            $assignee_column = $context['assignee_column'];
            if (!isset($assignee_column)) {
                $query->whereRaw('1 = 0');
            } else {
                $who = $grammar->wrap($this->columnKey($assignee_column));
                $query->whereRaw('(' . $this->sqlBlank($who, $assignee_column, true) . ')');
            }
        }

        if (!empty($only['mine'])) {
            $mine_column = $context['mine_column'];
            $me = $this->getMyKeys($mine_column);
            if (!isset($mine_column) || empty($me)) {
                $query->whereRaw('1 = 0');
            } else {
                $this->whereHolds($query, $mine_column, $me);
            }
        }

        // a card is blocked, or an interruption, by any of the values set
        // for it, each in a column of its own
        foreach (['blocked' => 'kanban_blocked_keys', 'expedite' => 'kanban_expedite_keys'] as $flag => $option_name) {
            if (empty($only[$flag])) {
                continue;
            }
            $marks = [];
            foreach ($this->getValueKeyList($option_name) as $mark) {
                $custom_column = $this->columnByName(strval($mark['column']));
                if (isset($custom_column)) {
                    $marks[] = [$custom_column, strval($mark['key'])];
                }
            }
            if (empty($marks)) {
                $query->whereRaw('1 = 0');
                continue;
            }
            $query->where(function ($q) use ($marks) {
                foreach ($marks as $mark) {
                    $q->orWhere(function ($one) use ($mark) {
                        $this->whereHolds($one, $mark[0], [$mark[1]]);
                    });
                }
            });
        }
    }

    /**
     * Narrow a query to the records holding one of the given values in a column.
     *
     * A column of several values is matched against each one it holds, the way
     * keysOf() reads it in the browser.
     *
     * @param \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model> $query
     * @param CustomColumn $custom_column
     * @param array<int, string> $keys
     * @return void
     */
    protected function whereHolds($query, $custom_column, array $keys)
    {
        $keys = array_values(array_unique(array_map('strval', $keys)));
        if (empty($keys)) {
            $query->whereRaw('1 = 0');
            return;
        }

        $expr = $this->columnKey($custom_column);
        if (boolval($custom_column->isMultipleEnabled())) {
            $query->whereInArrayString($expr, $keys);
            return;
        }
        $query->whereIn($expr, $keys);
    }

    /**
     * A column of this table, by the name the board calls it.
     *
     * @param string $name
     * @return CustomColumn|null
     */
    protected function columnByName(string $name)
    {
        foreach ($this->custom_table->custom_columns_cache as $custom_column) {
            if ($custom_column->column_name === $name) {
                return $custom_column;
            }
        }

        return null;
    }


    /**
     * Narrow a query to - or away from - a set of board columns.
     *
     * A board column is not always a stored value: the workflow start status
     * is "no latest step that names a status", and the empty column is
     * "anything that is not one of the choices". Both have to be said in sql
     * here, because this is what decides which records are read at all.
     *
     * @param \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>|\ExmentAdminCore\Admin\Grid\Model $query
     * @param CustomColumn|null $group_column
     * @param Workflow|null $workflow
     * @param array<int, string> $keys
     * @param bool $exclude
     * @return void
     */
    protected function applyBoardKeys($query, $group_column, $workflow, array $keys, bool $exclude)
    {
        $db_table = getDBTableName($this->custom_table);
        $keys = array_values(array_unique(array_map('strval', $keys)));
        if (empty($keys)) {
            return;
        }

        if (isset($workflow)) {
            $table_name = $this->custom_table->table_name;
            $has_start = in_array(Define::WORKFLOW_START_KEYNAME, $keys, true);
            $status_keys = array_values(array_diff($keys, [Define::WORKFLOW_START_KEYNAME]));

            // A record stands at the start status when its latest step names
            // no status: it has never run an action, or the last one it ran
            // sent it back - the core writes that step with an empty status,
            // and an approval from the start that still waits for others does
            // the same. Reading "no step at all" instead lost every record that
            // was sent back: counted in the column head, never drawn in it.
            $inAnyStatus = function ($q) use ($table_name) {
                $q->select('morph_id')->from('workflow_values')
                    ->where('morph_type', $table_name)->where('latest_flg', 1)
                    ->whereNotNull('workflow_status_to_id');
            };
            $inStatus = function ($q) use ($table_name, $status_keys) {
                $q->select('morph_id')->from('workflow_values')
                    ->where('morph_type', $table_name)->where('latest_flg', 1)
                    ->whereIn('workflow_status_to_id', $status_keys);
            };

            if ($exclude) {
                if ($has_start) {
                    $query->whereIn($db_table . '.id', $inAnyStatus);
                }
                if (!empty($status_keys)) {
                    $query->whereNotIn($db_table . '.id', $inStatus);
                }

                return;
            }

            $query->where(function ($q) use ($has_start, $status_keys, $db_table, $inAnyStatus, $inStatus) {
                if ($has_start) {
                    $q->whereNotIn($db_table . '.id', $inAnyStatus);
                }
                if (!empty($status_keys)) {
                    $q->orWhereIn($db_table . '.id', $inStatus);
                }
            });

            return;
        }

        $query_key = $this->columnKey($group_column);
        $real_keys = $this->getRealBoardKeys($group_column);
        $has_empty = in_array(static::EMPTY_KEY, $keys, true);
        $value_keys = array_values(array_diff($keys, [static::EMPTY_KEY]));

        if ($exclude) {
            if (!empty($value_keys)) {
                // "not in" is never true for a null, so the null case has to be
                // spelled out or every unset record would vanish
                $query->where(function ($q) use ($query_key, $value_keys) {
                    $q->whereNotIn($query_key, $value_keys)->orWhereNull($query_key);
                });
            }
            if ($has_empty) {
                $query->whereNotNull($query_key)->whereIn($query_key, $real_keys);
            }

            return;
        }

        $query->where(function ($q) use ($query_key, $value_keys, $has_empty, $real_keys) {
            if (!empty($value_keys)) {
                $q->whereIn($query_key, $value_keys);
            }
            if ($has_empty) {
                $q->orWhereNull($query_key)->orWhereNotIn($query_key, $real_keys);
            }
        });
    }


    /**
     * Board column keys, in board order, minus the hidden ones.
     *
     * @param CustomColumn|null $group_column
     * @param Workflow|null $workflow
     * @param array<int, string> $hide_keys
     * @return array<int, string>
     */
    protected function getBoardKeys($group_column, $workflow, array $hide_keys = [])
    {
        $keys = [];
        if (isset($workflow)) {
            foreach ($this->buildWorkflowStatuses($workflow) as $status) {
                $keys[] = $status['key'];
            }
        } else {
            $keys = $this->getRealBoardKeys($group_column);
            $keys[] = static::EMPTY_KEY;
        }

        return array_values(array_diff($keys, $hide_keys));
    }


    /**
     * Every value the group column offers, as strings.
     *
     * @param CustomColumn|null $group_column
     * @return array<int, string>
     */
    protected function getRealBoardKeys($group_column)
    {
        $keys = [];
        if (!isset($group_column)) {
            return $keys;
        }
        foreach ($this->boardValueOptions($group_column) as $key => $label) {
            $keys[] = strval($key);
        }

        return $keys;
    }


    /**
     * Where a column of this table is read in the board's own sql, with the
     * table written in front.
     *
     * The view's filters may join other tables into the same query - the
     * parent, a table one of its columns refers to, this very table again for
     * a column that refers to its own table - and every value table has a
     * `value` column, a parent_type and a parent_id of its own. Left bare, the
     * name is ambiguous and the board fails as a whole.
     *
     * @param CustomColumn $custom_column
     * @param string $purpose CustomColumn::QUERY_PURPOSE_*: CAST for a value summed through
     *     sqlNumeric(), GENERAL for everything else the board reads
     * @return string
     */
    protected function columnKey($custom_column, string $purpose = CustomColumn::QUERY_PURPOSE_GENERAL): string
    {
        return getDBTableName($this->custom_table) . '.' . $custom_column->getQueryKeyFor($purpose);
    }

    /**
     * Whether the key of the column (columnKey() with the default purpose) is its typed column of a table that reads
     * physical. A typed date, datetime, time or number column holds a value or NULL: comparing it with '' is not an
     * "empty" check there, it is an error on MySQL and MariaDB in strict mode (1525 Incorrect DATE value), and on
     * SQL Server (a conversion). The JSON text of a column can be '' for a cell left blank.
     *
     * @param CustomColumn $custom_column
     * @return bool
     */
    protected function readsTypedColumn($custom_column): bool
    {
        return \Exceedone\Exment\Services\Storage\PhysicalQueryRouting::typedKeyFor($custom_column, CustomColumn::QUERY_PURPOSE_GENERAL) !== null;
    }

    /**
     * SQL that is true when the (wrapped) key of the column holds no value; not in parentheses (a caller that needs them adds them).
     *
     * @param string $expr the wrapped key, columnKey() through the grammar
     * @param CustomColumn $custom_column
     * @param bool $emptyList a stored empty list ([]) is blank too
     * @return string
     */
    protected function sqlBlank(string $expr, $custom_column, bool $emptyList = false): string
    {
        if ($this->readsTypedColumn($custom_column)) {
            return "$expr is null";
        }
        return "$expr is null or $expr = ''" . ($emptyList ? " or $expr = '[]'" : '');
    }

    /**
     * SQL that is true when the (wrapped) key of the column holds a value (the opposite of sqlBlank()).
     *
     * @param string $expr the wrapped key
     * @param CustomColumn $custom_column
     * @return string
     */
    protected function sqlFilled(string $expr, $custom_column): string
    {
        if ($this->readsTypedColumn($custom_column)) {
            return "$expr is not null";
        }
        return "$expr is not null and $expr <> ''";
    }

    /**
     * The current time as a literal, spelled the way the connected engine
     * spells it.
     *
     * Read off the application's clock rather than the database's now():
     * every date it is compared with - created_at, updated_at, a deadline
     * entered on a form - was written in the application's time zone, and so
     * is the "now" the browser measures the cards against. A database server
     * kept in UTC, as managed ones usually are, put the column figures hours
     * apart from the cards under them. Built from a fixed format, so it is
     * safe to inline.
     *
     * @return string
     */
    protected function sqlNow(): string
    {
        $now = \Carbon\Carbon::now();
        return \Exment::isSqlServer()
            ? "convert(datetime2, '" . $now->format('Y-m-d\TH:i:s') . "', 126)"
            : "cast('" . $now->format('Y-m-d H:i:s') . "' as datetime)";
    }

    /**
     * Seconds elapsed between $from and now, spelled the way the connected
     * engine spells it. SQL Server calls timestampdiff() datediff().
     *
     * datediff_big rather than datediff, because both ends of this are wider
     * than an int. The column is whichever date the view was pointed at, so
     * a contract start of 1950 is a legitimate value and datediff raises
     * error 535 on it; and every caller sums the result over a whole table,
     * where sum() of an int overflows at about 2.1 billion - a few thousand
     * year-old records reach that. MySQL's timestampdiff is a bigint already.
     *
     * @param string $from an already wrapped column or expression
     * @return string
     */
    protected function sqlSecondsSince(string $from): string
    {
        $now = $this->sqlNow();
        return \Exment::isSqlServer()
            ? "datediff_big(second, $from, $now)"
            : "timestampdiff(second, $from, $now)";
    }

    /**
     * A stored value made safe to add up, spelled the way the connected
     * engine spells it.
     *
     * Custom column values live inside the json `value` field. Reading one
     * back gives text on both engines: an indexed column is a generated
     * column over json_unquote / JSON_VALUE, and an unindexed one is the
     * json path itself. MySQL converts that text to a number on its own when
     * it is summed, so nothing is wrapped there and the query stays exactly
     * as it has always been. SQL Server refuses - "operand data type nvarchar
     * is invalid for sum operator" - so it is converted first. try_convert
     * rather than convert because a blank or a stray non-number must not fail
     * the whole board; it yields null, and sum() passes over nulls, which is
     * the same total MySQL reaches by reading them as zero. float rather than
     * decimal because the figure is read back through floatval() and a wide
     * decimal sum can overflow where a float cannot.
     *
     * @param string $expr an already wrapped column or expression
     * @return string
     */
    protected function sqlNumeric(string $expr): string
    {
        return \Exment::isSqlServer() ? "try_convert(float, $expr)" : $expr;
    }

    /** How long the column figures are kept, at most (seconds). */
    protected const STATS_CACHE_SECONDS = 300;

    /**
     * The rows of the column figures, kept for a few minutes.
     *
     * The aggregate groups on columns MySQL / MariaDB compute from each row's
     * JSON, over every record of the board - 0.8s on ex1task for a project of
     * 2,400 issues - while the figures only move when a record does. They are
     * kept until the table changes (its count and newest update, and the
     * newest workflow step), for the same reader, view and query (filters,
     * the embedding record), and never longer than STATS_CACHE_SECONDS.
     *
     * The ages are exact all the same: a kept row's age sums grow by its
     * count times the seconds since it was read. Only the count of overdue
     * cards (kb_breach) can lag, by those few minutes at most.
     *
     * @param \Illuminate\Database\Query\Builder $query the grouped aggregate
     * @param Workflow|null $workflow
     * @return array<int, \stdClass>
     */
    protected function statsRows($query, $workflow): array
    {
        $read = function () use ($query) {
            return $query->get()->map(function ($row) {
                return (array) $row;
            })->all();
        };
        try {
            $db_table = getDBTableName($this->custom_table);
            $stamp = \DB::table($db_table)->selectRaw('count(*) as n, max(updated_at) as at')->whereNull('deleted_at')->first();
            $wf = isset($workflow)
                ? \DB::table('workflow_values')->where('morph_type', $this->custom_table->table_name)->max('updated_at')
                : null;
            $key = 'exment:kanban_stats:' . md5(strval(json_encode([
                \Exment::getUserId(),
                $this->custom_view->id,
                strval($this->custom_view->updated_at),
                // the SQL carries this second (sqlNow()); the kept ages are moved on by the
                // seconds since instead, so the clock must not make every key a new one
                preg_replace("/cast\('\d{4}-\d\d-\d\d \d\d:\d\d:\d\d' as datetime\)|convert\(datetime2, '\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d', 126\)/", 'now', $query->toSql()),
                $query->getBindings(),
                intval($stamp->n ?? 0),
                strval($stamp->at ?? ''),
                strval($wf),
            ])));
            $kept = \Cache::get($key);
            if (!is_array($kept) || !isset($kept['at'], $kept['rows'])) {
                $kept = ['at' => time(), 'rows' => $read()];
                \Cache::put($key, $kept, static::STATS_CACHE_SECONDS);
            }
        } catch (\Throwable $e) {
            $kept = ['at' => time(), 'rows' => $read()];
        }

        $elapsed = max(0, time() - intval($kept['at']));
        return array_map(function (array $row) use ($elapsed) {
            if ($elapsed > 0) {
                $row['kb_seconds'] = floatval($row['kb_seconds'] ?? 0) + intval($row['kb_count'] ?? 0) * $elapsed;
                if (array_key_exists('kb_agesum', $row)) {
                    $row['kb_agesum'] = floatval($row['kb_agesum']) + intval($row['kb_agen'] ?? 0) * $elapsed;
                }
            }
            return (object) $row;
        }, $kept['rows']);
    }


    /**
     * Count, total and average age of every board column, straight from the
     * database.
     *
     * The board only ever holds a slice of each column, so counting the cards
     * on the page would understate every figure. These are the real ones.
     *
     * With a swimlane column the same pass counts per (lane, column) instead,
     * and the column figures are the lanes added back together - the table is
     * still read once, only the number of result rows grows.
     *
     * @param CustomColumn|null $group_column
     * @param Workflow|null $workflow
     * @param array<int, string> $hide_keys
     * @param array<string, mixed> $context columns resolved by buildCardContext
     * @param CustomColumn|null $lane_column
     * @return array<string, mixed> keys 'flat' and 'lanes'
     */
    protected function buildColumnStats($group_column, $workflow, array $hide_keys, array $context, $lane_column = null)
    {
        $sum_column = $context['sum_column'];
        $wip_column = $context['wip_column'];
        $assignee_column = $context['assignee_column'];
        $limit_column = $context['limit_column'];
        $age_column = $context['age_column'];

        $db_table = getDBTableName($this->custom_table);
        $query = $this->custom_table->getValueQuery();
        $this->custom_view->resetSearchService();
        $this->custom_view->filterSortModel($query, ['sort' => false]);
        $this->applyEmbedFilter($query);
        $this->applyBoardState($query);
        if (!empty($hide_keys)) {
            $this->applyBoardKeys($query, $group_column, $workflow, $hide_keys, true);
        }

        $base = $query->toBase();
        // an aggregate carries neither the view's ordering nor its paging
        $base->orders = null;
        $base->limit = null;
        $base->offset = null;

        $grammar = \DB::connection()->getQueryGrammar();
        $table_expr = $grammar->wrapTable($db_table);

        if (isset($workflow)) {
            $table_name = $this->custom_table->table_name;
            // Joined as a derived table whose columns carry names of their own.
            // A view filter on the workflow status joins workflow_values into
            // this same query and reads workflow_status_to_id without a table
            // in front; a second table holding that column made the name
            // ambiguous and the whole board failed.
            $latest = \DB::table('workflow_values')
                ->select([
                    'morph_id as kb_mid',
                    'workflow_status_to_id as kb_status',
                    'updated_at as kb_updated',
                ])
                ->where('morph_type', $table_name)
                ->where('latest_flg', 1);
            $base->leftJoinSub($latest, 'kb_wf', function ($join) use ($db_table) {
                $join->on('kb_wf.kb_mid', '=', $db_table . '.id');
            });
            // An empty status is the start status, whether the record has no
            // step yet or was sent back to the start - see applyBoardKeys().
            $group_expr = 'kb_wf.kb_status';
            $entered_expr = 'coalesce(kb_wf.kb_updated, ' . $table_expr . '.created_at)';
        } else {
            $group_expr = $grammar->wrap($this->columnKey($group_column));
            $entered_expr = 'coalesce(' . $table_expr . '.updated_at, ' . $table_expr . '.created_at)';
        }

        $selects = [
            \DB::raw($group_expr . ' as kb_key'),
            \DB::raw('count(*) as kb_count'),
            \DB::raw('sum(' . $this->sqlSecondsSince($entered_expr) . ') as kb_seconds'),
        ];
        if (isset($sum_column)) {
            $selects[] = \DB::raw('sum(' . $this->sqlNumeric($grammar->wrap($this->columnKey($sum_column, CustomColumn::QUERY_PURPOSE_CAST))) . ') as kb_sum');
        }
        if (isset($wip_column)) {
            $selects[] = \DB::raw('sum(' . $this->sqlNumeric($grammar->wrap($this->columnKey($wip_column, CustomColumn::QUERY_PURPOSE_CAST))) . ') as kb_load');
        }
        // the KPI row is counted here as well: it sits right above these column
        // heads, so it has to be reading the same table, not the page
        if (isset($assignee_column)) {
            $who = $grammar->wrap($this->columnKey($assignee_column));
            $selects[] = \DB::raw('sum(case when ' . $this->sqlBlank($who, $assignee_column) . ' then 1 else 0 end) as kb_unassigned');
        }
        if (isset($limit_column)) {
            $due = $grammar->wrap($this->columnKey($limit_column));
            $now = $this->sqlNow();
            $selects[] = \DB::raw('sum(case when ' . $this->sqlFilled($due, $limit_column) . " and $due < $now then 1 else 0 end) as kb_breach");
        }
        if (isset($age_column)) {
            $since = $grammar->wrap($this->columnKey($age_column));
            $elapsed = $this->sqlSecondsSince($since);
            // A date still ahead - work planned to start next month - has not
            // begun to age. Averaged in, it counted as negative days and could
            // drag the figure below zero. The blank check stays first so the
            // date arithmetic only ever sees a date.
            $sinceBlank = $this->sqlBlank($since, $age_column);
            $selects[] = \DB::raw("sum(case when $sinceBlank then 0 when $elapsed < 0 then 0 else $elapsed end) as kb_agesum");
            $selects[] = \DB::raw("sum(case when $sinceBlank then 0 when $elapsed < 0 then 0 else 1 end) as kb_agen");
        }

        // one more grouping level: the swimlane the view was set up with
        $lane_expr = isset($lane_column) ? $grammar->wrap($this->columnKey($lane_column)) : null;
        if (isset($lane_expr)) {
            $selects[] = \DB::raw($lane_expr . ' as kb_lane');
        }

        $groups = [\DB::raw($group_expr)];
        if (isset($lane_expr)) {
            $groups[] = \DB::raw($lane_expr);
        }

        $real_keys = $this->getRealBoardKeys($group_column);
        $stats = [];
        foreach ($this->statsRows($base->select($selects)->groupBy($groups), $workflow) as $row) {
            $raw = $row->kb_key;
            $key = (is_null($raw) || $raw === '') ? null : strval($raw);
            if (isset($workflow)) {
                $key = is_null($key) ? Define::WORKFLOW_START_KEYNAME : $key;
            } elseif (is_null($key) || !in_array($key, $real_keys, true)) {
                // anything that is not one of the choices lands in the same
                // "not set" column the browser draws
                $key = static::EMPTY_KEY;
            }

            // the browser calls an empty lane by the same name, so the two
            // sides line up without a translation table
            $lane = static::EMPTY_KEY;
            if (isset($lane_column)) {
                $lane_raw = $row->kb_lane;
                $lane = (is_null($lane_raw) || $lane_raw === '') ? static::EMPTY_KEY : strval($lane_raw);
            }

            if (!isset($stats[$lane][$key])) {
                $stats[$lane][$key] = ['total' => 0, 'sum' => null, 'load' => null, 'seconds' => 0,
                    'unassigned' => 0, 'breach' => 0, 'agesum' => 0, 'agen' => 0, ];
            }
            $stats[$lane][$key]['total'] += intval($row->kb_count);
            $stats[$lane][$key]['seconds'] += floatval($row->kb_seconds);
            if (isset($sum_column)) {
                $stats[$lane][$key]['sum'] = floatval($stats[$lane][$key]['sum']) + floatval($row->kb_sum);
            }
            if (isset($wip_column)) {
                $stats[$lane][$key]['load'] = floatval($stats[$lane][$key]['load']) + floatval($row->kb_load);
            }
            if (isset($assignee_column)) {
                $stats[$lane][$key]['unassigned'] += intval($row->kb_unassigned);
            }
            if (isset($limit_column)) {
                $stats[$lane][$key]['breach'] += intval($row->kb_breach);
            }
            if (isset($age_column)) {
                $stats[$lane][$key]['agesum'] += floatval($row->kb_agesum);
                $stats[$lane][$key]['agen'] += intval($row->kb_agen);
            }
        }

        // The column head still wants the whole column, and that is the lanes
        // added back together - every figure here is a sum. The average age is
        // not, which is why the raw seconds are carried this far and divided
        // only in finishColumnStats().
        $flat = [];
        foreach ($stats as $per_key) {
            foreach ($per_key as $key => $stat) {
                if (!isset($flat[$key])) {
                    $flat[$key] = $stat;
                    continue;
                }
                foreach ($stat as $name => $value) {
                    if (is_null($value)) {
                        continue;
                    }
                    $flat[$key][$name] = floatval($flat[$key][$name]) + $value;
                }
            }
        }

        $lanes = [];
        foreach ($stats as $lane => $per_key) {
            $lanes[$lane] = $this->finishColumnStats($per_key, $wip_column);
        }

        return [
            'flat' => $this->finishColumnStats($flat, $wip_column),
            'lanes' => isset($lane_column) ? $lanes : [],
        ];
    }


    /**
     * Turn the sums collected for a set of board columns into the figures the
     * board draws: the age becomes an average, and the WIP load falls back to
     * the card count when no number column drives it.
     *
     * @param array<string, array<string, mixed>> $stats
     * @param CustomColumn|null $wip_column
     * @return array<string, array<string, mixed>>
     */
    protected function finishColumnStats(array $stats, $wip_column)
    {
        $result = [];
        foreach ($stats as $key => $stat) {
            $total = intval($stat['total']);
            $result[$key] = [
                'total' => $total,
                'sum' => $stat['sum'],
                // the WIP metric is the card count unless a number column took
                // its place
                'load' => isset($wip_column) ? $stat['load'] : $total,
                'age' => $total > 0 ? round($stat['seconds'] / $total / 86400, 1) : null,
                'unassigned' => intval($stat['unassigned']),
                'breach' => intval($stat['breach']),
                'agesum' => $stat['agesum'],
                'agen' => intval($stat['agen']),
            ];
        }

        return $result;
    }


    /**
     * Cards matching a keyword, looked for in the whole table.
     *
     * The board is loaded a slice at a time, so the browser can only filter
     * what already arrived - a match sitting at row 500 of a column would
     * never show up. This goes and gets it. Each column is searched on its
     * own, otherwise one busy column would fill the whole answer.
     *
     * @param string $keyword
     * @return array<string, mixed>
     */
    public function searchCards(string $keyword)
    {
        $empty = ['cards' => [], 'has_more' => false];
        $keyword = trim($keyword);
        if ($keyword === '') {
            return $empty;
        }

        $group_column = null;
        $workflow = null;
        if ($this->getSource() == static::SOURCE_WORKFLOW) {
            $workflow = Workflow::getWorkflowByTable($this->custom_table);
        } else {
            $group_column = $this->getGroupColumn();
        }
        if (!isset($workflow) && !isset($group_column)) {
            return $empty;
        }

        $col_count = $this->getColCount();
        if ($col_count <= 0) {
            return $empty;
        }

        $hide_keys = $this->getHideKeys($group_column, $workflow);
        $context = $this->buildCardContext($group_column, $workflow);

        $records = collect();
        $has_more = false;
        foreach ($this->getBoardKeys($group_column, $workflow, $hide_keys) as $key) {
            $query = $this->buildColumnQuery($group_column, $workflow, $hide_keys, $key);
            $this->applyKeyword($query, $keyword, $this->keywordColumns($context['value_columns']));
            $rows = $query->take($col_count + 1)->get();
            if ($rows->count() > $col_count) {
                $has_more = true;
                $rows = $rows->take($col_count);
            }
            $records = $records->merge($rows);
        }

        return [
            'cards' => $this->buildCards(
                $records,
                $context['value_columns'],
                $context['card_fields'],
                $context['title_column'],
                $workflow,
                $context['statuses'],
                $context['cover_column'],
                $context['labels_column'],
                $context['writable_columns']
            ),
            'has_more' => $has_more,
        ];
    }


    /**
     * The columns a keyword is looked for in: the ones the cards carry, and the
     * columns of the record's label, which every card shows as its name and the
     * browser searches too (visible(): label, title and values). Without them a
     * keyword typed from a card's name found nothing on the server (#2185).
     * A label written as a format (expert mode) is not a column and is left out.
     *
     * @param array<string, CustomColumn> $value_columns
     * @return array<string, CustomColumn>
     */
    protected function keywordColumns(array $value_columns): array
    {
        $label_columns = $this->custom_table->getLabelColumns();
        if (is_string($label_columns)) {
            return $value_columns;
        }

        $columns = [];
        if (!isset($label_columns) || count($label_columns) == 0) {
            // the label is then the first column, as CustomValue::getBasicLabel()
            $columns[] = $this->custom_table->custom_columns_cache->first();
        } else {
            foreach ($label_columns as $label_column) {
                $columns[] = $label_column instanceof CustomColumn ? $label_column : CustomColumn::getEloquent($label_column->table_label_id);
            }
        }
        foreach ($columns as $custom_column) {
            if ($custom_column instanceof CustomColumn && !isset($value_columns[$custom_column->column_name])) {
                $value_columns[$custom_column->column_name] = $custom_column;
            }
        }

        return $value_columns;
    }


    /**
     * Narrow a query to the records a keyword could match.
     *
     * Deliberately wide: the browser filters the answer again with the rules
     * it already had, so anything extra here is dropped there. Missing a row
     * would be the real fault, sending a few too many is not.
     *
     * A choice column stores its key and shows its label, so the label is what
     * the user types - those are turned back into keys. A column that points
     * at another table (user, organisation, relation) stores an id, and its
     * label lives in that table: the rows whose name holds the keyword are
     * looked up there, and their ids matched here.
     *
     * @param \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model> $query
     * @param string $keyword
     * @param array<string, CustomColumn> $value_columns
     * @return void
     */
    protected function applyKeyword($query, string $keyword, array $value_columns)
    {
        $grammar = \DB::connection()->getQueryGrammar();
        // the wildcards belong to us, not to whatever the user typed
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $keyword) . '%';

        $applied = 0;
        $query->where(function ($q) use ($value_columns, $keyword, $like, $grammar, &$applied) {
            foreach ($value_columns as $custom_column) {
                $expr = \DB::raw($grammar->wrap($this->columnKey($custom_column)));

                // a person or an organisation is a key too, and its name is
                // looked up the same way (#2185)
                if (static::isValueListedColumn($custom_column)) {
                    $keys = $this->keywordKeys($custom_column, $keyword);
                    if (!empty($keys)) {
                        if (boolval($custom_column->isMultipleEnabled())) {
                            $q->orWhere(function ($one) use ($custom_column, $keys) {
                                $this->whereHolds($one, $custom_column, $keys);
                            });
                        } else {
                            $q->orWhereIn($expr, $keys);
                        }
                        $applied++;
                    }
                    continue;
                }

                if (\DB::connection()->getDriverName() === 'sqlsrv') {
                    // SQL Server has no default escape character: without ESCAPE the backslashes above are searched for,
                    // and a keyword with an underscore or a percent sign found nothing
                    // @phpstan-ignore argument.type (the SQL text is made of the grammar's quoted names and fixed words; every value is bound)
                    $q->orWhereRaw($grammar->wrap($this->columnKey($custom_column)) . " LIKE ? ESCAPE '\\'", [$like]);
                } else {
                    $q->orWhere($expr, 'LIKE', $like);
                }
                $applied++;
            }
        });

        // an empty where(...) would quietly match everything
        if ($applied === 0) {
            $query->whereRaw('1 = 0');
        }
    }


    /**
     * The values of a choice column whose label holds the keyword.
     *
     * A short list is read whole and matched here. A list that is the data
     * itself (isLongList()) is not read for a keyword either: it is searched
     * the way the column's own select box searches it, and only the first
     * matches are taken - enough to find a card, bounded however large the
     * table behind it is.
     *
     * @param CustomColumn $custom_column
     * @param string $keyword
     * @return array<int, string>
     */
    protected function keywordKeys($custom_column, string $keyword): array
    {
        if ($this->isWholeListColumn($custom_column) || !static::isLongList($custom_column)) {
            $keys = [];
            foreach ($this->boardValueOptions($custom_column) as $option_key => $label) {
                if (mb_stripos(strval($label), $keyword) !== false) {
                    $keys[] = strval($option_key);
                }
            }

            return $keys;
        }

        $target = static::valueTargetTable($custom_column);
        if (!isset($target)) {
            return [];
        }

        // every board column asks the same question for the same keyword
        $memo = strval($custom_column->id) . "\n" . $keyword;
        if (array_key_exists($memo, $this->keyword_keys)) {
            return $this->keyword_keys[$memo];
        }

        // The view is cached for the whole request and its search service
        // remembers the joins it made. A second search on it would skip the
        // join yet still sort by the joined table, and the query would fail.
        $target_view = CustomView::getEloquent($custom_column->getOption('select_target_view'));
        if (isset($target_view)) {
            $target_view->resetSearchService();
        }

        $found = $target->searchValue($keyword, [
            'maxCount' => intval(config('exment.select_table_limit_count', 100)),
            'target_view' => $target_view,
        ]);

        $keys = [];
        foreach ($found ?? [] as $custom_value) {
            $keys[] = strval($custom_value->id);
        }

        return $this->keyword_keys[$memo] = $keys;
    }


    /**
     * Keys keywordKeys() already looked up, by column id and keyword.
     *
     * @var array<string, array<int, string>>
     */
    protected $keyword_keys = [];


    /**
     * The first slice of every board column.
     *
     * @param CustomColumn|null $group_column
     * @param Workflow|null $workflow
     * @param array<int, string> $hide_keys
     * @param int $col_count
     * @return \Illuminate\Support\Collection<int, mixed>
     */
    protected function firstSlices($group_column, $workflow, array $hide_keys, int $col_count)
    {
        $keys = $this->keysWithRecords($group_column, $workflow, $hide_keys, $this->getBoardKeys($group_column, $workflow, $hide_keys));
        // the first rows of every column in one query, where the database can
        $records = $this->windowedColumnRecords($group_column, $workflow, $hide_keys, $keys, $col_count);
        if (isset($records)) {
            return $records;
        }

        $records = collect();
        foreach ($keys as $key) {
            $records = $records->merge(
                $this->buildColumnQuery($group_column, $workflow, $hide_keys, $key)->take($col_count)->get()
            );
        }

        return $records;
    }


    /**
     * The board read again under the filters on screen, see setBoardState().
     *
     * The first slice of every column and the column figures, the way the page
     * was drawn - only narrowed. The browser puts these in place of the cards
     * it holds, so "load more" and the counts go on from the filtered board.
     *
     * @return array<string, mixed>
     */
    public function filteredBoard()
    {
        $empty = ['cards' => [], 'flat' => (object) [], 'lanes' => (object) []];

        $group_column = null;
        $workflow = null;
        if ($this->getSource() == static::SOURCE_WORKFLOW) {
            $workflow = Workflow::getWorkflowByTable($this->custom_table);
        } else {
            $group_column = $this->getGroupColumn();
        }
        if (!isset($workflow) && !isset($group_column)) {
            return $empty;
        }
        $col_count = $this->getColCount();
        if ($col_count <= 0) {
            return $empty;
        }

        $hide_keys = $this->getHideKeys($group_column, $workflow);
        $records = $this->firstSlices($group_column, $workflow, $hide_keys, $col_count);
        $context = $this->buildCardContext($group_column, $workflow);
        $stats = $this->buildColumnStats($group_column, $workflow, $hide_keys, $context, $this->getSwimlaneColumn());

        return [
            'cards' => $this->buildCards(
                $records,
                $context['value_columns'],
                $context['card_fields'],
                $context['title_column'],
                $workflow,
                $context['statuses'],
                $context['cover_column'],
                $context['labels_column'],
                $context['writable_columns']
            ),
            'flat' => (object) $stats['flat'],
            'lanes' => (object) $stats['lanes'],
        ];
    }


    /**
     * The column figures on their own, for a board that has just been written to.
     *
     * The board carries them in the page, so a card the user drags leaves them
     * behind. Reading them again costs a fraction of a board build and is the
     * only way to keep the breach count and the average age right - neither can
     * be adjusted card by card in the browser.
     *
     * @return array<string, mixed>
     */
    public function columnStats()
    {
        $empty = ['flat' => (object) [], 'lanes' => (object) []];

        $group_column = null;
        $workflow = null;
        if ($this->getSource() == static::SOURCE_WORKFLOW) {
            $workflow = Workflow::getWorkflowByTable($this->custom_table);
        } else {
            $group_column = $this->getGroupColumn();
        }
        if (!isset($workflow) && !isset($group_column)) {
            return $empty;
        }
        if ($this->getColCount() <= 0) {
            return $empty;
        }

        $hide_keys = $this->getHideKeys($group_column, $workflow);
        $context = $this->buildCardContext($group_column, $workflow);
        $stats = $this->buildColumnStats($group_column, $workflow, $hide_keys, $context, $this->getSwimlaneColumn());

        return [
            'flat' => (object) $stats['flat'],
            'lanes' => (object) $stats['lanes'],
        ];
    }

    /**
     * The next slice of one board column, for the "load more" button.
     *
     * A split board asks for one cell instead: the button then sits in the cell
     * whose records it brings back, rather than handing another lane's records
     * to whoever clicked. Only the swimlane the view was set up with is
     * accepted - it is the one the figures beside the button were measured by.
     *
     * @param string $key
     * @param int $offset
     * @param string|null $lane
     * @return array<string, mixed>
     */
    public function moreCards($key, int $offset, $lane = null)
    {
        $empty = ['cards' => [], 'has_more' => false];

        $group_column = null;
        $workflow = null;
        if ($this->getSource() == static::SOURCE_WORKFLOW) {
            $workflow = Workflow::getWorkflowByTable($this->custom_table);
        } else {
            $group_column = $this->getGroupColumn();
        }
        if (!isset($workflow) && !isset($group_column)) {
            return $empty;
        }

        $hide_keys = $this->getHideKeys($group_column, $workflow);
        if (in_array(strval($key), $hide_keys, true)) {
            return $empty;
        }
        if (!in_array(strval($key), $this->getBoardKeys($group_column, $workflow, $hide_keys), true)) {
            return $empty;
        }

        $col_count = $this->getColCount();
        if ($col_count <= 0) {
            return $empty;
        }

        $query = $this->buildColumnQuery($group_column, $workflow, $hide_keys, $key);

        $lane_column = $this->getSwimlaneColumn();
        if (isset($lane_column) && !is_null($lane) && strval($lane) !== '') {
            $this->applyLaneKey($query, $lane_column, strval($lane));
        }

        // one row over the page, the same trick the board itself uses to know
        // whether there is anything left
        $records = $query->skip(max(0, $offset))->take($col_count + 1)->get();
        $has_more = ($records->count() > $col_count);
        if ($has_more) {
            $records = $records->take($col_count);
        }

        $context = $this->buildCardContext($group_column, $workflow);

        return [
            'cards' => $this->buildCards(
                $records,
                $context['value_columns'],
                $context['card_fields'],
                $context['title_column'],
                $workflow,
                $context['statuses'],
                $context['cover_column'],
                $context['labels_column'],
                $context['writable_columns']
            ),
            'has_more' => $has_more,
        ];
    }


    /**
     * Board state the view opens with, checked against the board it belongs to.
     *
     * A preset names columns and values that were there when it was saved. A
     * column dropped from the filter panel since, or a value deleted from the
     * table, would otherwise hide every card and leave no clue why - so
     * anything the board can no longer match is left out here.
     *
     * @param array<int, array<string, mixed>> $filter_meta
     * @param array<int, array<string, mixed>> $groupable_meta
     * @return array<string, mixed>|null
     */
    protected function buildPreset(array $filter_meta, array $groupable_meta)
    {
        $preset = $this->custom_view->kanban_preset;
        if (!is_array($preset) || empty($preset)) {
            return null;
        }

        $option_keys = [];
        foreach ($filter_meta as $meta) {
            $option_keys[$meta['name']] = array_map(function ($option) {
                return strval($option['key']);
            }, $meta['options']);
        }
        $groupable_names = array_column($groupable_meta, 'name');

        $filters = [];
        foreach ((array)array_get($preset, 'filters') as $name => $value) {
            $value = strval($value);
            if ($value !== '' && isset($option_keys[$name]) && in_array($value, $option_keys[$name], true)) {
                $filters[$name] = $value;
            }
        }

        $group = strval(array_get($preset, 'group'));
        $swimlane = strval(array_get($preset, 'swimlane'));

        $only = [];
        foreach ((array)array_get($preset, 'only') as $name => $value) {
            if (boolval($value)) {
                $only[$name] = true;
            }
        }

        return [
            'filters' => (object) $filters,
            'keyword' => strval(array_get($preset, 'keyword')),
            'group' => in_array($group, $groupable_names, true) ? $group : '',
            'swimlane' => in_array($swimlane, $groupable_names, true) ? $swimlane : '',
            'only' => (object) $only,
        ];
    }


    /**
     * Whether the logged in user may save a board as a view of their own.
     *
     * The same rule as every other way of making a view: reading the records,
     * and on top of that the view right the view settings screen asks for -
     * the system switch that lets users keep views of their own, or the table
     * or view settings right. A reader without the second could fill their
     * view menu with boards whose settings they can never open, rename or
     * delete.
     *
     * @param CustomTable $custom_table
     * @return bool
     */
    public static function canSaveAsView($custom_table): bool
    {
        return $custom_table->hasPermission(Permission::AVAILABLE_VIEW_CUSTOM_VALUE)
            && $custom_table->hasViewPermission() === true;
    }

    /**
     * The kind of view "save this board" makes: a user view, or a system view where user views
     * are not used for the table (#2151).
     *
     * @param \Exceedone\Exment\Model\CustomTable $custom_table
     */
    public static function savedViewType($custom_table): int
    {
        return $custom_table->userViewAvailable() ? ViewType::USER : ViewType::SYSTEM;
    }


    /**
     * Save what is on screen as a new kanban view of this table.
     *
     * The board filters in the browser, so these conditions are not view
     * filters: they are the state the new view opens with. Everything else -
     * the card fields, the view's own filters and sorts, every kanban setting -
     * is copied from the view the board was drawn from, so the new view is the
     * same board with the narrowing already applied.
     *
     * @param string $name
     * @param array<string, mixed> $state
     * @return CustomView
     */
    public function saveAsView(string $name, array $state)
    {
        $source = $this->custom_view;

        $view = new CustomView();
        $view->custom_table_id = $this->custom_table->id;
        // personal by default: a board narrowed to one person's work does not
        // belong in everybody's view list. It can be shared afterwards, the
        // same way any other user view is. Where user views are not used (the
        // system setting, or exment.userview_unavailable_table), a system view,
        // as the view settings screen makes it (#2151).
        $view->view_type = static::savedViewType($this->custom_table);
        $view->view_kind_type = ViewKindType::KANBAN;
        $view->view_view_name = $name;
        $view->options = $source->options;
        $view->default_flg = false;
        $view->kanban_preset = $this->sanitizeState($state);
        $view->saveOrFail();

        // Exment makes a new view the default when the user has none of their
        // own yet, and that decides what the table opens with. Naming a
        // narrowed board is not a request to be shown it from now on - so the
        // flag is put back, past the model events that would set it again.
        CustomView::withoutGlobalScopes()->where('id', $view->id)->update(['default_flg' => false]);
        $view->default_flg = false;

        // replicated rather than field by field: a condition carries more than
        // the three columns it is written with - the related table, the value
        // id, its own options - and a copy missing one of them filters
        // differently from the board it was saved off. The suuid is left out
        // so the copy gets its own; it is the key a template matches on.
        //
        // The card columns go the same way. Copied field by field they lost
        // the name each one was given on the card, so the saved board read
        // differently from the one it was saved off.
        $this->copyViewChildren($view->custom_view_columns(), $source->custom_view_columns_cache, $view->id);
        $this->copyViewChildren($view->custom_view_filters(), $source->custom_view_filters_cache, $view->id);
        $this->copyViewChildren($view->custom_view_sorts(), $source->custom_view_sorts_cache, $view->id);

        return $view;
    }


    /**
     * Copy the rows of one view relation onto another view.
     *
     * @template TChild of \Illuminate\Database\Eloquent\Model
     * @param \Illuminate\Database\Eloquent\Relations\HasMany<TChild, \Exceedone\Exment\Model\CustomView> $relation
     * @param \Illuminate\Support\Collection<int, TChild> $rows
     * @param mixed $custom_view_id
     * @return void
     */
    protected function copyViewChildren($relation, $rows, $custom_view_id)
    {
        $children = [];
        foreach ($rows as $from) {
            $child = $from->replicate(['suuid']);
            $child->custom_view_id = $custom_view_id;
            $children[] = $child;
        }
        if (!empty($children)) {
            $relation->saveMany($children);
        }
    }


    /**
     * The board state as it may be written to a view.
     *
     * Whatever the browser sends is narrowed to the columns of this table and
     * to plain strings and flags here, before it reaches the settings of a
     * saved view.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    protected function sanitizeState(array $state)
    {
        $names = array_keys($this->custom_table->custom_columns_cache->pluck('column_name', 'column_name')->toArray());
        // the workflow status is grouped and filtered like a column, but is
        // not one
        $names[] = static::WORKFLOW_KEY;

        $filters = [];
        foreach ((array)array_get($state, 'filters') as $name => $value) {
            $value = strval($value);
            if ($value !== '' && in_array($name, $names, true)) {
                $filters[$name] = $value;
            }
        }

        $only = [];
        foreach (['over', 'unassigned', 'mine', 'blocked', 'expedite'] as $flag) {
            if (boolval(array_get($state, 'only.' . $flag))) {
                $only[$flag] = true;
            }
        }

        $group = strval(array_get($state, 'group'));
        $swimlane = strval(array_get($state, 'swimlane'));

        return [
            'filters' => $filters,
            'keyword' => mb_substr(trim(strval(array_get($state, 'keyword'))), 0, 100),
            'group' => in_array($group, $names, true) ? $group : '',
            'swimlane' => in_array($swimlane, $names, true) ? $swimlane : '',
            'only' => $only,
        ];
    }


    /**
     * Rebuild single cards by id, after they have been edited on the board.
     *
     * An inline edit changes more of a card than the value it wrote: the chip
     * on the card, the colour, the label and the "entered" stamp all come from
     * the server. Reading the card back is both shorter and safer than
     * rebuilding those in the browser.
     *
     * A card the view no longer matches - the edit moved it out of the view's
     * own filter - comes back missing, and the board drops it. That is the
     * right answer: it is no longer a card of this view.
     *
     * @param array<int, mixed> $ids
     * @return array<string, mixed>
     */
    public function cardsOf(array $ids)
    {
        $ids = array_values(array_filter(array_map('strval', $ids), function ($id) {
            return $id !== '' && ctype_digit($id);
        }));
        // the board asks for the one card it has just written, a handful at
        // the very most after a bulk change
        $ids = array_slice($ids, 0, 100);
        if (empty($ids)) {
            return ['cards' => []];
        }

        $group_column = null;
        $workflow = null;
        if ($this->getSource() == static::SOURCE_WORKFLOW) {
            $workflow = Workflow::getWorkflowByTable($this->custom_table);
        } else {
            $group_column = $this->getGroupColumn();
        }
        if (!isset($workflow) && !isset($group_column)) {
            return ['cards' => []];
        }

        $hide_keys = $this->getHideKeys($group_column, $workflow);
        $query = $this->newBoardQuery($group_column, $workflow, $hide_keys);
        $records = $query->whereIn($this->custom_table->getValueModel()->getTable() . '.id', $ids)->get();

        $context = $this->buildCardContext($group_column, $workflow);

        return [
            'cards' => $this->buildCards(
                $records,
                $context['value_columns'],
                $context['card_fields'],
                $context['title_column'],
                $workflow,
                $context['statuses'],
                $context['cover_column'],
                $context['labels_column'],
                $context['writable_columns']
            ),
        ];
    }


    /**
     * Board columns the view leaves out.
     *
     * @param CustomColumn|null $group_column
     * @param Workflow|null $workflow
     * @return array<int, string>
     */
    protected function getHideKeys($group_column, $workflow)
    {
        $prefix = $this->getSettingPrefix($group_column, $workflow);

        $keys = [];
        foreach ((array)$this->custom_view->kanban_hide_keys as $value) {
            $key = static::stripSettingPrefix($value, $prefix);
            if (!is_null($key) && !in_array($key, $keys)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }


    /**
     * How many cards one board column loads at a time. 0 keeps the old
     * behaviour: one flat query for the whole board.
     *
     * @return int
     */
    protected function getColCount()
    {
        $count = $this->custom_view->kanban_col_count;
        if (!isset($count) || !is_numeric($count) || $count <= 0) {
            return 0;
        }

        return intval($count);
    }


    /**
     * WIP limit per board column, kept only for the column the board really
     * uses. The setting stores "{column id}::{value}" / "wf::{status id}", so
     * changing the group column never applies the wrong limits.
     *
     * @param CustomColumn|null $group_column
     * @param Workflow|null $workflow
     * @return array<string, int>
     */
    protected function getWipLimits($group_column, $workflow)
    {
        $prefix = $this->getSettingPrefix($group_column, $workflow);

        $limits = [];
        foreach ((array)$this->custom_view->kanban_wips as $row) {
            $key = static::stripSettingPrefix(array_get($row, 'kanban_wip_key'), $prefix);
            $limit = intval(array_get($row, 'kanban_wip_limit'));
            if (is_null($key) || $limit <= 0) {
                continue;
            }
            $limits[$key] = $limit;
        }

        return $limits;
    }


    /**
     * Board columns that mean "finished". A workflow already knows which of its
     * statuses complete the flow, so those are added without any setting.
     *
     * @param CustomColumn|null $group_column
     * @param Workflow|null $workflow
     * @param array<int, array<string, mixed>> $statuses
     * @return array<int, string>
     */
    protected function getDoneKeys($group_column, $workflow, array $statuses)
    {
        $keys = [];
        foreach ($statuses as $status) {
            if ($status['done']) {
                $keys[] = $status['key'];
            }
        }

        foreach ($this->lookupDoneKeys($group_column) as $key) {
            if (!in_array($key, $keys)) {
                $keys[] = $key;
            }
        }

        $prefix = $this->getSettingPrefix($group_column, $workflow);
        foreach ((array)$this->custom_view->kanban_done_keys as $value) {
            $key = static::stripSettingPrefix($value, $prefix);
            if (!is_null($key) && !in_array($key, $keys)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }


    /**
     * Board columns that a lookup table marks as finished itself.
     *
     * A per project status list cannot be named in the view setting: the ids
     * differ in every project and the view is shared by all of them. The list
     * carries the answer instead - one yes/no column on the table the group
     * column points at, which is how such a list says "past this one the work
     * is over".
     *
     * Only read when there is exactly one such column. Two would be a guess,
     * and a board that quietly calls the wrong lane finished is worse than one
     * that calls none.
     *
     * @param CustomColumn|null $group_column
     * @return array<int, string>
     */
    protected function lookupDoneKeys($group_column)
    {
        if (!isset($group_column) || static::normalizedColumnType($group_column) != ColumnType::SELECT_TABLE) {
            return [];
        }
        $target = $group_column->select_target_table;
        if (!isset($target)) {
            return [];
        }

        $flags = $target->custom_columns_cache->filter(function ($custom_column) {
            return in_array(array_get($custom_column, 'column_type'), [ColumnType::YESNO, ColumnType::BOOLEAN]);
        });
        if ($flags->count() !== 1) {
            return [];
        }
        $column_name = $flags->first()->column_name;

        // the same rows boardValueOptions() turned into board columns
        $query = $target->getValueModel()->query();
        $scope = $this->embedScope($group_column);
        if (isset($scope)) {
            $db_table = getDBTableName($target);
            $query->where($db_table . '.parent_type', $scope['parent_type'])
                ->where($db_table . '.parent_id', $scope['parent_id']);
        }

        $keys = [];
        foreach ($query->get() as $value) {
            if (boolval(array_get($value->value, $column_name))) {
                $keys[] = strval($value->id);
            }
        }

        return $keys;
    }


    /**
     * Prefix the stored WIP / done values must carry to belong to this board.
     *
     * @param CustomColumn|null $group_column
     * @param mixed $workflow anything not null means "workflow board"
     * @return string
     */
    protected function getSettingPrefix($group_column, $workflow)
    {
        if (isset($workflow)) {
            return static::WORKFLOW_PREFIX . '::';
        }

        return isset($group_column) ? ($group_column->id . '::') : '';
    }


    /**
     * Take the value out of a stored setting, or null when it belongs to
     * another column - a leftover after the group column was changed.
     *
     * @param mixed $stored
     * @param string $prefix
     * @return string|null
     */
    protected static function stripSettingPrefix($stored, string $prefix)
    {
        $stored = strval($stored);
        if ($prefix === '' || $stored === '' || strpos($stored, $prefix) !== 0) {
            return null;
        }

        $key = substr($stored, strlen($prefix));

        return ($key === '') ? null : $key;
    }


    /**
     * Every value a board column can have, for the WIP and "done" settings.
     *
     * The list is built from the table itself - each select column with its own
     * values, plus the statuses of the workflow the table uses - so a setting
     * can only ever hold a value that really exists.
     *
     * @param CustomTable $custom_table
     * @return array<string, string>
     */
    public static function getBoardValueOptions($custom_table, bool $with_workflow = true)
    {
        $options = [];

        $workflow = $with_workflow ? Workflow::getWorkflowByTable($custom_table) : null;
        if (isset($workflow)) {
            $label = exmtrans('workflow.status');
            $options[static::WORKFLOW_PREFIX . '::' . Define::WORKFLOW_START_KEYNAME]
                = $label . ' : ' . $workflow->start_status_name;
            foreach ($workflow->workflow_statuses_cache as $workflow_status) {
                $options[static::WORKFLOW_PREFIX . '::' . $workflow_status->id]
                    = $label . ' : ' . $workflow_status->status_name;
            }
        }

        foreach ($custom_table->custom_columns_cache as $custom_column) {
            if (!static::isGroupableColumn($custom_column) || !static::isListableTarget($custom_column)) {
                continue;
            }
            foreach (static::columnValueOptions($custom_column) as $key => $value) {
                $options[$custom_column->id . '::' . $key] = $custom_column->column_view_name . ' : ' . $value;
            }
        }

        return $options;
    }


    /**
     * Add to a value list whatever this view already holds that the list
     * cannot offer.
     *
     * A value drops out of the list when what it named is gone: a choice taken
     * off a select column, a deleted workflow status, a key written before
     * keys carried the column they belong to. The board handles that already -
     * a setting it cannot match is ignored, and the help text says so - but the
     * form has to be able to carry it all the same:
     *
     *   - a required select whose value is not in its list shows up empty, and
     *     an empty required select cannot be submitted. The whole screen stops
     *     saving over one row of a WIP table.
     *   - a multiple select simply drops the value, so opening the screen and
     *     pressing save deletes a setting the user was never shown.
     *
     * Kept rather than cleaned away because the value may still come back - a
     * choice removed from a column today can be added again tomorrow - and
     * because the user is the one who should decide to drop it.
     *
     * @param array<string, string> $options list the form can offer
     * @param CustomView|null $custom_view view being edited, null when new
     * @param array<int, string|array<int, string>> $settings option name, or
     *                                  [option name, key inside each row]
     * @return array<string, string>
     */
    protected static function appendStoredValueOptions(array $options, $custom_view, array $settings): array
    {
        if (!isset($custom_view)) {
            return $options;
        }

        foreach ($settings as $setting) {
            list($option_name, $row_key) = is_array($setting) ? $setting : [$setting, null];

            foreach ((array)$custom_view->{$option_name} as $stored) {
                if (isset($row_key)) {
                    $stored = is_array($stored) ? array_get($stored, $row_key) : null;
                }
                $value = strval($stored);
                if ($value === '' || array_key_exists($value, $options)) {
                    continue;
                }
                $options[$value] = sprintf(exmtrans('custom_view.kanban_value_missing'), $value);
            }
        }

        return $options;
    }


    /**
     * Where the board columns come from.
     *
     * @return string
     */
    protected function getSource()
    {
        return ($this->custom_view->kanban_source == static::SOURCE_WORKFLOW)
            ? static::SOURCE_WORKFLOW : static::SOURCE_COLUMN;
    }


    /**
     * Column name a quick-add types into. An empty string disables quick add.
     *
     * The card title is what the user reads, so that is what they expect to
     * type. Only when there is no title column does the label take over.
     *
     * @param CustomColumn|null $title_column
     * @return string
     */
    protected function getQuickAddColumnName($title_column)
    {
        if (isset($title_column)) {
            return $title_column->column_name;
        }

        $label_columns = $this->custom_table->getLabelColumns();
        if (isset($label_columns) && !is_string($label_columns)) {
            foreach ($label_columns as $label_column) {
                $custom_column = CustomColumn::getEloquent(array_get($label_column, 'options.table_label_id'));
                if (isset($custom_column)) {
                    return $custom_column->column_name;
                }
            }
        }

        foreach ($this->custom_table->custom_columns_cache as $custom_column) {
            if (array_get($custom_column, 'column_type') == ColumnType::TEXT) {
                return $custom_column->column_name;
            }
        }

        return '';
    }


    /**
     * Get the custom column the board columns are built from.
     *
     * @return CustomColumn|null
     */
    protected function getGroupColumn()
    {
        return $this->getSelectColumn($this->custom_view->kanban_group_column_id);
    }


    /**
     * Get the custom column used for swimlanes. Null means a single lane.
     *
     * @return CustomColumn|null
     */
    protected function getSwimlaneColumn()
    {
        return $this->getSelectColumn($this->custom_view->kanban_swimlane_column_id);
    }


    /**
     * Every column that can drive board columns or swimlanes.
     *
     * @return array<int, CustomColumn>
     */
    protected function getGroupableColumns()
    {
        $columns = [];
        foreach ($this->custom_table->custom_columns_cache as $custom_column) {
            if (!static::isGroupableColumn($custom_column)) {
                continue;
            }
            // A column that points at the data itself - thirty thousand
            // customers, a record's own parent - is no way to split a board,
            // and offering it meant sending its whole table with every board.
            // The two this view is set up with stay, whatever their size.
            if (static::isLongList($custom_column) && !$this->isWholeListColumn($custom_column)) {
                continue;
            }
            $columns[] = $custom_column;
        }

        return $columns;
    }


    /**
     * Get a select-type custom column belonging to this table.
     *
     * @param mixed $column_id
     * @return CustomColumn|null
     */
    protected function getSelectColumn($column_id)
    {
        $custom_column = $this->getColumnById($column_id);
        if (!isset($custom_column) || !static::isGroupableColumn($custom_column)) {
            return null;
        }

        return $custom_column;
    }


    /**
     * Get an image-type custom column belonging to this table.
     *
     * @param mixed $column_id
     * @return CustomColumn|null
     */
    protected function getImageColumnById($column_id)
    {
        $custom_column = $this->getColumnById($column_id);
        if (!isset($custom_column) || array_get($custom_column, 'column_type') != ColumnType::IMAGE) {
            return null;
        }

        return $custom_column;
    }


    /**
     * Get a select-type custom column, multi-value allowed - a card may carry
     * several labels, unlike a board key.
     *
     * @param mixed $column_id
     * @return CustomColumn|null
     */
    protected function getSelectableColumnById($column_id)
    {
        $custom_column = $this->getColumnById($column_id);
        if (!isset($custom_column) || !static::isSelectableColumn($custom_column)) {
            return null;
        }

        return $custom_column;
    }


    /**
     * Get a custom column whose value fits in a small corner badge.
     *
     * @param mixed $column_id
     * @return CustomColumn|null
     */
    protected function getBadgeColumnById($column_id)
    {
        $custom_column = $this->getColumnById($column_id);
        if (!isset($custom_column) || !in_array(array_get($custom_column, 'column_type'), static::badgeColumnTypes())) {
            return null;
        }

        return $custom_column;
    }


    /**
     * Column types short enough to sit in a badge.
     *
     * @return array<int, string>
     */
    protected static function badgeColumnTypes()
    {
        return [
            ColumnType::INTEGER, ColumnType::DECIMAL, ColumnType::CURRENCY,
            ColumnType::TEXT, ColumnType::AUTO_NUMBER,
            ColumnType::SELECT, ColumnType::SELECT_VALTEXT,
            ColumnType::DATE, ColumnType::DATETIME,
        ];
    }


    /**
     * How the cover image fills its box.
     *
     * @return string
     */
    protected function getCoverFit()
    {
        return ($this->custom_view->kanban_cover_fit == static::COVER_FIT_CONTAIN)
            ? static::COVER_FIT_CONTAIN : static::COVER_FIT_COVER;
    }


    /**
     * How the label strip is drawn.
     *
     * @return string
     */
    protected function getLabelsStyle()
    {
        return ($this->custom_view->kanban_labels_style == static::LABELS_STYLE_BAR)
            ? static::LABELS_STYLE_BAR : static::LABELS_STYLE_CHIP;
    }


    /**
     * How long before the deadline a card starts warning, in hours.
     *
     * A support ticket is late in hours, a delivery date is late in days. The
     * default keeps the ticket behaviour.
     *
     * @return float
     */
    protected function getLimitWarn()
    {
        $hours = $this->custom_view->kanban_limit_warn;
        if (!isset($hours) || !is_numeric($hours) || $hours < 0) {
            return 2;
        }

        return floatval($hours);
    }


    /**
     * The three ages, in days, that turn the card border yellow, orange, red.
     *
     * @return array<int, float>
     */
    protected function getAgeSteps()
    {
        $default = [1, 2, 3];

        $text = $this->custom_view->kanban_age_steps;
        if (is_nullorempty($text)) {
            return $default;
        }

        $steps = [];
        foreach (explode(',', strval($text)) as $step) {
            $step = trim($step);
            if ($step === '' || !is_numeric($step)) {
                continue;
            }
            $steps[] = floatval($step);
        }

        // three ascending numbers or nothing: a half filled setting would paint
        // borders no one can read
        if (count($steps) != 3 || $steps[0] > $steps[1] || $steps[1] > $steps[2]) {
            return $default;
        }

        return $steps;
    }


    /**
     * Get a number-type custom column belonging to this table.
     *
     * @param mixed $column_id
     * @return CustomColumn|null
     */
    protected function getNumberColumnById($column_id)
    {
        $custom_column = $this->getColumnById($column_id);
        if (!isset($custom_column) || !in_array(array_get($custom_column, 'column_type'), static::numberColumnTypes())) {
            return null;
        }

        return $custom_column;
    }


    /**
     * How a number column must be printed on the board: the same prefix,
     * suffix and digits the data list gives it, so a total on the column head
     * reads exactly like the same figure inside a card.
     *
     * @param CustomColumn|null $custom_column
     * @return array<string, mixed>|null
     */
    protected function buildNumberFormat($custom_column)
    {
        if (!isset($custom_column)) {
            return null;
        }

        $options = (array)array_get($custom_column, 'options', []);

        $prefix = '';
        $suffix = '';
        $symbol = array_get($options, 'currency_symbol');
        if (!is_nullorempty($symbol)) {
            // the enum knows whether the symbol belongs before or after
            $marked = getCurrencySymbolLabel($symbol, false, "\x01");
            if (is_string($marked) && strpos($marked, "\x01") !== false) {
                list($prefix, $suffix) = explode("\x01", $marked, 2);
            }
        }

        return [
            'prefix' => $prefix,
            'suffix' => $suffix,
            'digits' => intval(array_get($options, 'decimal_digit', 0)),
            'group' => boolval(array_get($options, 'number_format', false)),
        ];
    }


    /**
     * The value a progress bar counts as full.
     *
     * @return float
     */
    protected function getProgressMax()
    {
        $max = $this->custom_view->kanban_progress_max;
        if (!isset($max) || !is_numeric($max) || floatval($max) <= 0) {
            return 100;
        }

        return floatval($max);
    }


    /**
     * Values that mark a card, as column name and key pairs.
     *
     * Stored the same way as the done and hide settings - "12::open" - but
     * these are not read against the board columns, so the column each key
     * belongs to has to travel with it.
     *
     * @param string $option_name
     * @return array<int, array<string, string>>
     */
    protected function getValueKeyList(string $option_name)
    {
        $stored = $this->custom_view->{$option_name};
        if (is_nullorempty($stored)) {
            return [];
        }

        $names = [];
        foreach ($this->custom_table->custom_columns_cache as $custom_column) {
            $names[strval($custom_column->id)] = $custom_column->column_name;
        }

        $list = [];
        $seen = [];
        foreach ((array)$stored as $value) {
            $value = strval($value);
            $pos = strpos($value, '::');
            if ($pos === false) {
                continue;
            }
            $prefix = substr($value, 0, $pos);
            $key = substr($value, $pos + 2);
            if ($key === '') {
                continue;
            }
            // A card carries its workflow status only on a workflow board, so a
            // status picked here would mark nothing on a column board. The
            // picker leaves them out for that reason; a view saved before it
            // did can still be holding one.
            //
            // A column dropped from the table leaves its keys behind too, and
            // marking every card whose value happens to match would be worse
            // than marking none.
            if ($prefix === static::WORKFLOW_PREFIX) {
                continue;
            }
            $column = array_get($names, $prefix);
            if (is_nullorempty($column)) {
                continue;
            }
            $pair = $column . '::' . $key;
            if (isset($seen[$pair])) {
                continue;
            }
            $seen[$pair] = true;
            $list[] = ['column' => $column, 'key' => $key];
        }

        return $list;
    }


    /**
     * What a full column does to a card dropped on it.
     *
     * @return string
     */
    protected function getWipEnforce()
    {
        $value = strval($this->custom_view->kanban_wip_enforce);
        if (in_array($value, [static::WIP_ENFORCE_WARN, static::WIP_ENFORCE_BLOCK], true)) {
            return $value;
        }

        // boards saved before the setting existed keep behaving as they did
        return static::WIP_ENFORCE_OFF;
    }


    /**
     * The rule each board column carries, by column key.
     *
     * @param CustomColumn|null $group_column
     * @param Workflow|null $workflow
     * @return array<string, string>
     */
    protected function getPolicies($group_column, $workflow)
    {
        $prefix = $this->getSettingPrefix($group_column, $workflow);

        $policies = [];
        foreach ((array)$this->custom_view->kanban_policies as $row) {
            $key = static::stripSettingPrefix(array_get($row, 'kanban_policy_key'), $prefix);
            $text = trim(strval(array_get($row, 'kanban_policy_text')));
            if (is_null($key) || $text === '') {
                continue;
            }
            $policies[$key] = $text;
        }

        return $policies;
    }


    /**
     * Values of the "mine" column that stand for the logged in user.
     *
     * Empty means the board cannot tell: either there is no such column, or it
     * holds words rather than people. The "only mine" filter is left out in
     * that case instead of quietly matching nothing.
     *
     * @param CustomColumn|null $mine_column
     * @return array<int, string>
     */
    protected function getMyKeys($mine_column)
    {
        if (!isset($mine_column)) {
            return [];
        }

        // the creator of the record is always a user
        if ($mine_column === static::MINE_CREATED_USER) {
            $user_id = \Exment::getUserId();
            return is_nullorempty($user_id) ? [] : [strval($user_id)];
        }

        // a select_table only holds people when the table it points at does
        $column_type = static::normalizedColumnType($mine_column);

        $user = \Exment::user();
        if (!isset($user)) {
            return [];
        }

        if ($column_type == ColumnType::USER) {
            $user_id = \Exment::getUserId();
            return is_nullorempty($user_id) ? [] : [strval($user_id)];
        }

        if ($column_type == ColumnType::ORGANIZATION) {
            // on an organisation column "mine" is every organisation the user
            // counts as belonging to, the ones above and below included - the
            // same reach the ordinary grid filter uses
            return array_map('strval', array_values($user->getOrganizationIdsForQuery()));
        }

        if ($column_type == ColumnType::SELECT_TABLE) {
            return $this->lookupMyKeys($mine_column);
        }

        return [];
    }


    /**
     * Rows of a lookup table that stand for the logged in user.
     *
     * A team often names its people in a table of its own - members, staff,
     * engineers - and each row is tied to a login by one user column. Follow
     * that tie and a board assigned from such a table knows who is reading it
     * just as well as one assigned from the user table.
     *
     * Without the tie there is nothing to follow, and two of them would be a
     * guess, so "only mine" is left out rather than matching the wrong person.
     *
     * @param CustomColumn $mine_column
     * @return array<int, string>
     */
    protected function lookupMyKeys($mine_column)
    {
        $target = $mine_column->select_target_table;
        $user_id = \Exment::getUserId();
        if (!isset($target) || is_nullorempty($user_id)) {
            return [];
        }

        $user_columns = $target->custom_columns_cache->filter(function ($custom_column) {
            return array_get($custom_column, 'column_type') == ColumnType::USER;
        });
        if ($user_columns->count() !== 1) {
            return [];
        }
        $user_column = $user_columns->first();

        // Asked of the database rather than read row by row: the table can be
        // the whole staff list, and only the rows naming this user are wanted.
        // The same match the "login user" view filter uses, which reads a
        // column of one person and a column of several alike.
        $db_table = getDBTableName($target);
        $query = $target->getValueModel()->query();
        $query->whereInArrayString($db_table . '.' . $user_column->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_CONTAINS), strval($user_id));

        // the ids alone, read as plain rows: the scopes still apply, but no
        // model is built for a value nobody looks at
        $keys = [];
        foreach ($query->toBase()->pluck($db_table . '.id') as $id) {
            $keys[] = strval($id);
        }

        return $keys;
    }


    /**
     * Column types a WIP limit can be counted in.
     *
     * @return array<int, string>
     */
    protected static function numberColumnTypes()
    {
        return [ColumnType::INTEGER, ColumnType::DECIMAL, ColumnType::CURRENCY];
    }


    /**
     * Get a date-type custom column belonging to this table.
     *
     * @param mixed $column_id
     * @return CustomColumn|null
     */
    protected function getDateColumnById($column_id)
    {
        $custom_column = $this->getColumnById($column_id);
        if (!isset($custom_column) || !ColumnType::isDate(array_get($custom_column, 'column_type'))) {
            return null;
        }

        return $custom_column;
    }


    /**
     * Get any custom column belonging to this table.
     *
     * @param mixed $column_id
     * @return CustomColumn|null
     */
    protected function getColumnById($column_id)
    {
        if (is_nullorempty($column_id)) {
            return null;
        }

        $custom_column = CustomColumn::getEloquent($column_id);
        if (!isset($custom_column) || $custom_column->custom_table_id != $this->custom_table->id) {
            return null;
        }

        return $custom_column;
    }


    /**
     * Max records drawn on the board.
     *
     * @return int
     */
    protected function getMaxCount()
    {
        $max_count = $this->custom_view->kanban_max_count;
        if (!isset($max_count) || !is_numeric($max_count) || $max_count <= 0) {
            $max_count = config('exment.kanban_max_size_count', 300);
        }

        return intval($max_count);
    }


    /**
     * Whether drag and drop may write values.
     *
     * @return bool
     */
    protected function isEditable()
    {
        // a preview draws settings that are not saved yet: the board a card
        // would be dropped on is not the board the server would write to
        if ($this->preview) {
            return false;
        }

        if (!boolval($this->custom_view->kanban_editable)) {
            return false;
        }

        // enableEdit(true): dragging a card writes the grouping column, which
        // is editing a record from a screen. An administrator who turned Edit
        // off for this table meant that to include this board.
        return $this->custom_table->enableEdit(true) === true;
    }


    /**
     * Whether quick add may create records.
     *
     * @return bool
     */
    protected function isCreatable()
    {
        if ($this->preview) {
            return false;
        }

        // enableCreate(true) also refuses a one-record table that already has
        // its record, which quick add must honour as much as the New button.
        return $this->custom_table->enableCreate(true) === true;
    }


    /**
     * Resolve the icon of a card field.
     *
     * A plain class name ("fa-phone") is used for every value. A "value:class"
     * list gives each option its own icon, the way the design does it:
     *   phone:fa-phone,mail:fa-envelope
     *
     * @param string $icon
     * @param string $value
     * @return string
     */
    protected static function resolveIcon($icon, $value)
    {
        $icon = trim(strval($icon));
        if ($icon === '' || strpos($icon, ':') === false) {
            return $icon;
        }

        $fallback = '';
        foreach (explode(',', $icon) as $pair) {
            if (strpos($pair, ':') === false) {
                $fallback = trim($pair);
                continue;
            }
            list($key, $class) = explode(':', $pair, 2);
            if (trim($key) === strval($value)) {
                return trim($class);
            }
        }

        return $fallback;
    }


    /**
     * Every board key a raw column value holds, without the empties.
     *
     * @param mixed $value
     * @return array<int, string>
     */
    protected static function normalizeKeys($value)
    {
        if ($value instanceof \Illuminate\Support\Collection) {
            $value = $value->all();
        }
        if (!is_array($value)) {
            $value = [$value];
        }

        $keys = [];
        foreach ($value as $one) {
            $key = static::normalizeKey($one);
            if ($key !== '' && !in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }


    /**
     * The board key of the value of an item, as it goes into the source of the page: a value of an
     * encrypted column (of this table, or of a parent or linked one on the card) masked, as it is shown.
     *
     * @param mixed $item the column item
     * @param mixed $value its value
     * @return string
     */
    protected static function pageKey($item, $value)
    {
        $key = static::normalizeKey($value);
        return $item instanceof CustomItem && $item->isEncryptedColumn() ? EncryptedColumns::masked($item->getCustomColumn(), $key) : $key;
    }


    /**
     * The board key of one value: what a card is grouped, filtered and
     * coloured by.
     *
     * @param mixed $value
     * @return string
     */
    protected static function normalizeKey($value)
    {
        if ($value instanceof \Illuminate\Support\Collection) {
            $value = $value->first();
        }
        if (is_array($value)) {
            $value = count($value) > 0 ? reset($value) : null;
        }
        // a select_table / user / organization column answers with the related
        // record itself. Its id is both the stored value and the option key -
        // without this the "key" would be the record serialized to json, which
        // never matches anything and would be written back on assign.
        if ($value instanceof CustomValue) {
            return strval($value->id);
        }
        if ($value instanceof \Carbon\CarbonInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if (is_null($value) || $value === '') {
            return '';
        }

        return strval($value);
    }


    /**
     * Whether a custom column has a fixed list of values.
     *
     * A select_table column has one as well - the rows of the table it points
     * at - even though that list lives in another table rather than in the
     * column's own settings. The two that point at users and organisations
     * have already become their own types by the time they arrive here, and
     * those are answered separately, so a select_table reaching this line
     * really is an ordinary lookup table.
     *
     * @param CustomColumn $custom_column
     * @return bool
     */
    protected static function isSelectableColumn($custom_column)
    {
        return in_array(static::normalizedColumnType($custom_column), [
            ColumnType::SELECT,
            ColumnType::SELECT_VALTEXT,
            ColumnType::SELECT_TABLE,
        ]);
    }


    /**
     * Column type with select_table resolved to what it actually points at.
     *
     * A select_table aimed at the user table behaves like a user column in
     * every way the board cares about, and the same for organisations.
     *
     * @param CustomColumn|null $custom_column
     * @return string|null
     */
    protected static function normalizedColumnType($custom_column)
    {
        $column_type = array_get($custom_column, 'column_type');
        if ($column_type != ColumnType::SELECT_TABLE) {
            return $column_type;
        }

        $target = $custom_column->select_target_table;
        $table_name = isset($target) ? $target->table_name : null;
        if ($table_name == SystemTableName::USER) {
            return ColumnType::USER;
        }
        if ($table_name == SystemTableName::ORGANIZATION) {
            return ColumnType::ORGANIZATION;
        }

        return $column_type;
    }


    /**
     * Whether the values of a column can be listed as a fixed set of key => label.
     *
     * The board needs such a list for the assignee picker, the filter panel and
     * the colour map. A select column carries its list in its own settings; a
     * user or organisation column borrows it from the table it points at. This
     * is deliberately wider than isSelectableColumn(), which answers the
     * narrower question of what a card can be dropped onto.
     *
     * @param CustomColumn|null $custom_column
     * @return bool
     */
    protected static function isValueListedColumn($custom_column)
    {
        if (!isset($custom_column)) {
            return false;
        }
        if (static::isSelectableColumn($custom_column)) {
            return true;
        }

        return in_array(static::normalizedColumnType($custom_column), [ColumnType::USER, ColumnType::ORGANIZATION]);
    }


    /**
     * key => label of everything a column can hold.
     *
     * Narrowed the way the column's own select box narrows it on the edit
     * form: people to those who may use the table the column sits on, unless
     * the column is set to offer everybody, and a lookup table to the view the
     * column picks its choices from. A board offering more than the form
     * offered choices the server then refused - a card dropped into such a
     * lane came back with a validation error.
     *
     * @param CustomColumn|null $custom_column
     * @param array<string, mixed>|null $scope the parent record the list belongs to, see embedScope()
     * @param array<int, string>|null $keys values the list has to cover. Null
     *        reads the whole list; a list too long to send whole (isLongList())
     *        is then read for these values only, the way a select box past its
     *        limit loads only what is selected in it.
     * @return array<int|string, string>
     */
    protected static function columnValueOptions($custom_column, ?array $scope = null, ?array $keys = null)
    {
        if (!isset($custom_column)) {
            return [];
        }

        // a select column writes its list into its own settings; everything
        // below reads the list off the table the column points at
        $column_type = static::normalizedColumnType($custom_column);
        if (in_array($column_type, [ColumnType::SELECT, ColumnType::SELECT_VALTEXT])) {
            return $custom_column->createSelectOptions();
        }

        $target = static::valueTargetTable($custom_column);
        if (!isset($target)) {
            return [];
        }

        $options = [
            'custom_column' => $custom_column,
            'display_table' => $custom_column->custom_table_cache,
            'target_view' => CustomView::getEloquent($custom_column->getOption('select_target_view')),
            'all' => $custom_column->isGetAllUserOrganization(),
        ];
        if (is_null($keys)) {
            // notAjax: the board keeps the whole list in its payload, so it has
            // to be the whole list even past the point an ordinary select box
            // would switch to searching
            $options['notAjax'] = true;
        } else {
            if (empty($keys)) {
                return [];
            }
            $options['selected_value'] = array_values(array_unique($keys));
        }
        if (isset($scope)) {
            // with the table in front: the choice view may join other tables
            // into this query, and every value table has these two columns
            $db_table = getDBTableName($target);
            $options['filterCallback'] = function ($query) use ($scope, $db_table) {
                $query->where($db_table . '.parent_type', $scope['parent_type'])
                    ->where($db_table . '.parent_id', $scope['parent_id']);
            };
        }

        return $target->getSelectOptions($options)->toArray();
    }


    /**
     * The table whose rows a column's values are, or null for a column that
     * holds its own values.
     *
     * @param CustomColumn|null $custom_column
     * @return CustomTable|null
     */
    protected static function valueTargetTable($custom_column)
    {
        $column_type = static::normalizedColumnType($custom_column);
        if ($column_type == ColumnType::USER) {
            return CustomTable::getEloquent(SystemTableName::USER);
        }
        if ($column_type == ColumnType::ORGANIZATION) {
            return CustomTable::getEloquent(SystemTableName::ORGANIZATION);
        }
        if ($column_type == ColumnType::SELECT_TABLE) {
            return $custom_column->select_target_table;
        }

        return null;
    }


    /**
     * Whether a column's list of values is too long to send whole.
     *
     * A select column carries its own short list. A column that points at a
     * table lists that table, and past the size where the column's own select
     * box stops listing and starts searching - select_table_limit_count, or
     * the column set to load by search - the list is the data itself rather
     * than a set of choices: thirty thousand customers, every user of a large
     * company. Read whole, it cost every board load seconds and megabytes.
     *
     * Only the columns the board cannot be drawn without get the whole list
     * regardless - see isWholeListColumn(). Everywhere else such a list is
     * cut down to the values the cards on the page hold.
     *
     * @param CustomColumn|null $custom_column
     * @return bool
     */
    protected static function isLongList($custom_column): bool
    {
        if (!isset($custom_column)) {
            return false;
        }

        $target = static::valueTargetTable($custom_column);
        if (!isset($target)) {
            return false;
        }

        return !$target->isGetOptions(['custom_column' => $custom_column]);
    }


    /**
     * Whether the board needs the whole list of this column, however long.
     *
     * The board columns and the swimlanes are drawn from their lists, and a
     * card whose value is missing from the list would be drawn under "not
     * set". The people a card can be given to have to be offered whether or
     * not anyone already has a card.
     *
     * @param CustomColumn|null $custom_column
     * @return bool
     */
    protected function isWholeListColumn($custom_column): bool
    {
        if (!isset($custom_column)) {
            return false;
        }

        return in_array(strval($custom_column->id), [
            strval($this->custom_view->kanban_group_column_id),
            strval($this->custom_view->kanban_swimlane_column_id),
            strval($this->custom_view->kanban_assignee_column_id),
        ], true);
    }


    /**
     * Lists already read for this board, keyed by column and by the record the
     * board is embedded in.
     *
     * @var array<string, array<int|string, string>>
     */
    protected $board_value_options = [];


    /**
     * key => label of everything a column can hold on this board.
     *
     * The same list as columnValueOptions(), narrowed to the record this board
     * is embedded under where that narrowing applies. Every list the board
     * offers comes through here - the board columns, the filter panel, the
     * drawer, the colours - so no two of them can end up disagreeing.
     *
     * @param CustomColumn|null $custom_column
     * @return array<int|string, string>
     */
    protected function boardValueOptions($custom_column)
    {
        if (!isset($custom_column)) {
            return [];
        }

        // One pass over the board asks for the same list again and again - the
        // columns, their colours, the statistics, the keyword filter, and once
        // more per column while the query for it is narrowed. A list behind a
        // table costs a read and a label per row every time, where the word
        // list this used to be cost nothing, so what was free is now thirteen
        // reads of the status table per board. The rows cannot change while
        // one board is being built, so read each list once.
        $scope = $this->embedScope($custom_column);
        $key = strval($custom_column->id) . '@' . (isset($scope)
            ? $scope['parent_type'] . ':' . $scope['parent_id']
            : '');

        if (!array_key_exists($key, $this->board_value_options)) {
            $this->board_value_options[$key] = static::columnValueOptions($custom_column, $scope);
        }

        return $this->board_value_options[$key];
    }


    /**
     * key => label of the values a column holds on the given records, or of
     * everything it can hold when that list is short - cardValueOptions() for
     * the records a card is still being built from.
     *
     * @param CustomColumn $custom_column
     * @param iterable<CustomValue> $records
     * @return array<int|string, string>
     */
    protected function recordValueOptions($custom_column, $records)
    {
        if ($this->isWholeListColumn($custom_column) || !static::isLongList($custom_column)) {
            return $this->boardValueOptions($custom_column);
        }

        $keys = [];
        foreach ($records as $record) {
            // the stored ids, not the records they name: getValue() would
            // read each of those one query at a time
            foreach (static::normalizeKeys(array_get($record->value, $custom_column->column_name)) as $key) {
                $keys[$key] = true;
            }
        }

        return static::columnValueOptions($custom_column, $this->embedScope($custom_column), array_keys($keys));
    }


    /**
     * key => label of the values a column holds on the given cards, or of
     * everything it can hold when that list is short.
     *
     * For every list the board shows without needing it whole: the filter
     * panel and the colours of the label strip. The panel filters the cards
     * already on the page, so a value no card holds would filter down to
     * nothing anyway, and a list that is the data itself (isLongList()) is not
     * read for it.
     *
     * @param CustomColumn|null $custom_column
     * @param array<int, array<string, mixed>> $cards as built by buildCards()
     * @return array<int|string, string>
     */
    protected function cardValueOptions($custom_column, array $cards)
    {
        if (!isset($custom_column)) {
            return [];
        }
        if ($this->isWholeListColumn($custom_column) || !static::isLongList($custom_column)) {
            return $this->boardValueOptions($custom_column);
        }

        $name = $custom_column->column_name;
        $keys = [];
        foreach ($cards as $card) {
            // every value a multi-value column holds, not only the first one
            // the card keeps as its board key
            $multi = (array)($card['multi'] ?? []);
            $many = $multi[$name] ?? null;
            $values = is_array($many) && !empty($many) ? $many : [$card['values'][$name] ?? ''];
            foreach ($values as $key) {
                $key = strval($key);
                if ($key !== '') {
                    $keys[$key] = true;
                }
            }
        }

        return static::columnValueOptions($custom_column, $this->embedScope($custom_column), array_keys($keys));
    }


    /**
     * The parent record a column's values belong to, or null to list them all.
     *
     * A board embedded in one project shows that project's records, and a
     * lookup table can belong to a project in exactly the same way - a status
     * list each project writes for itself. Listing every project's rows would
     * give the board columns that no card here could ever reach.
     *
     * The 1:N relation is the whole test, so a table the install shares - a
     * priority list, a category - keeps its full list, and nothing is assumed
     * from a table's name.
     *
     * @param CustomColumn|null $custom_column
     * @return array<string, mixed>|null
     */
    protected function embedScope($custom_column)
    {
        if (!$this->isEmbed() || !isset($custom_column)) {
            return null;
        }
        if (static::normalizedColumnType($custom_column) != ColumnType::SELECT_TABLE) {
            return null;
        }

        $target = $custom_column->select_target_table;
        if (!isset($target)) {
            return null;
        }

        $relation = CustomRelation::getRelationByParentChild(
            $this->embed_parent_type,
            $target,
            RelationType::ONE_TO_MANY
        );
        if (!isset($relation)) {
            return null;
        }

        return ['parent_type' => $this->embed_parent_type, 'parent_id' => $this->embed_parent_id];
    }


    /**
     * Whether the table behind a select_table column is short enough to put on
     * the view setting screen.
     *
     * A lookup list of a handful of states makes a board. A column pointing at
     * the data itself - three thousand records - would make three thousand
     * lanes and a settings screen nobody can scroll, so it is not offered. The
     * limit is the one an ordinary select box already uses before it gives up
     * listing and switches to searching.
     *
     * Only the offer is bounded. getSelectColumn() still accepts whatever a
     * view already names, so a board keeps working when the list it groups on
     * outgrows the limit later - a per project status list does exactly that,
     * one project at a time.
     *
     * @param CustomColumn|null $custom_column
     * @return bool
     */
    protected static function isListableTarget($custom_column)
    {
        if (static::normalizedColumnType($custom_column) != ColumnType::SELECT_TABLE) {
            return true;
        }

        $target = $custom_column->select_target_table;

        // notAjax false and no custom_column, so the answer is the size of the
        // table rather than whether this one column loads its picker by ajax
        return isset($target) && $target->isGetOptions(['notAjax' => false, 'callQuery' => true]);
    }


    /**
     * Whether a custom column can drive board columns or swimlanes.
     *
     * @param CustomColumn $custom_column
     * @return bool
     */
    protected static function isGroupableColumn($custom_column)
    {
        if (!static::isSelectableColumn($custom_column)) {
            return false;
        }

        // a multi-value column would put one record in several columns, and a
        // drag could not tell which value to replace
        return !$custom_column->isMultipleEnabled();
    }


    /**
     * Select options for the group / swimlane fields.
     *
     * @param CustomTable $custom_table
     * @return array<int|string, string>
     */
    public static function getKanbanGroupColumnOptions($custom_table)
    {
        $options = [];
        foreach ($custom_table->custom_columns_cache as $custom_column) {
            if (!static::isGroupableColumn($custom_column) || !static::isListableTarget($custom_column)) {
                continue;
            }
            $options[$custom_column->id] = $custom_column->column_view_name;
        }

        return $options;
    }


    /**
     * A column list for one of the board's column settings, with the column
     * the view already names added back where the list left it out.
     *
     * The list only offers a lookup table short enough to make a board (see
     * isListableTarget()), but the board keeps using a column it was set up
     * with when its table outgrows that later - a per project status list does
     * exactly that. A select whose stored value is missing from its options
     * draws empty: the required group column could no longer be saved without
     * picking another, and the swimlane and AI columns were saved empty by
     * whoever saved the screen for any other reason.
     *
     * @param array<int|string, string> $options
     * @param CustomTable $custom_table
     * @param CustomView|null $custom_view view being edited, null when new
     * @param string $option_name
     * @return array<int|string, string>
     */
    protected static function appendStoredColumnOption(array $options, $custom_table, $custom_view, string $option_name): array
    {
        if (!isset($custom_view)) {
            return $options;
        }

        $column_id = $custom_view->{$option_name};
        if (is_nullorempty($column_id) || array_key_exists(strval($column_id), $options)) {
            return $options;
        }

        // only what the board would still accept: a column of this table that
        // can drive board columns at all
        $custom_column = CustomColumn::getEloquent($column_id);
        if (!isset($custom_column) || $custom_column->custom_table_id != $custom_table->id
            || !static::isGroupableColumn($custom_column)) {
            return $options;
        }

        $options[$custom_column->id] = $custom_column->column_view_name;

        return $options;
    }


    /**
     * Whether a board can be made for this table at all: either a single-value
     * select column to group by, or a workflow whose statuses become the lanes.
     *
     * @param CustomTable $custom_table
     * @return bool
     */
    public static function canCreateBoard($custom_table)
    {
        if (!is_nullorempty(static::getKanbanGroupColumnOptions($custom_table))) {
            return true;
        }

        return !is_null(Workflow::getWorkflowByTable($custom_table));
    }


    /**
     * Select options limited to the given column types.
     *
     * @param CustomTable $custom_table
     * @param array<int, string> $column_types
     * @return array<int|string, string>
     */
    protected static function getColumnOptionsByType($custom_table, array $column_types)
    {
        $options = [];
        foreach ($custom_table->custom_columns_cache as $custom_column) {
            if (!in_array(array_get($custom_column, 'column_type'), $column_types)) {
                continue;
            }
            $options[$custom_column->id] = $custom_column->column_view_name;
        }

        return $options;
    }


    /**
     * Placement choices of a card field.
     *
     * @return array<string, string>
     */
    public static function getPositionOptions()
    {
        return [
            static::POS_HEADER => exmtrans('custom_view.kanban_position_options.header'),
            static::POS_META => exmtrans('custom_view.kanban_position_options.meta'),
            static::POS_META2 => exmtrans('custom_view.kanban_position_options.meta2'),
            static::POS_FOOT => exmtrans('custom_view.kanban_position_options.foot'),
        ];
    }


    /**
     * Set custom view columns form. For controller.
     *
     * @param string $view_kind_type
     * @param Form $form
     * @param CustomTable $custom_table
     * @param array<string, mixed> $options
     * @return void
     */
    public static function setViewForm($view_kind_type, $form, $custom_table, array $options = [])
    {
        // Every list the form can offer. A select with nothing in it is not a
        // choice: on screen it reads as something the user failed to fill in,
        // and nothing says the table simply has no column of that kind. So each
        // field below is left out of the form when its list is empty. Leaving a
        // field out also leaves whatever is stored under it alone, which is the
        // right thing to do when the column it named has since been deleted.
        $custom_view = array_get($options, 'custom_view');

        $group_options = static::getKanbanGroupColumnOptions($custom_table);
        // the same list per field, plus the column the view already names there
        $group_column_options = static::appendStoredColumnOption($group_options, $custom_table, $custom_view, 'kanban_group_column_id');
        $swimlane_column_options = static::appendStoredColumnOption($group_options, $custom_table, $custom_view, 'kanban_swimlane_column_id');
        $ai_column_options = static::appendStoredColumnOption($group_options, $custom_table, $custom_view, 'kanban_ai_column_id');
        $value_options = static::appendStoredValueOptions(
            static::getBoardValueOptions($custom_table),
            $custom_view,
            [
                'kanban_hide_keys', 'kanban_done_keys',
                ['kanban_wips', 'kanban_wip_key'],
                ['kanban_policies', 'kanban_policy_key'],
            ]
        );
        // Real columns only: the blocked and expedite marks are read against the
        // card, and a card only carries its workflow status on a workflow board.
        // Offering the statuses would let a column board be given a mark that
        // never appears.
        $mark_options = static::appendStoredValueOptions(
            static::getBoardValueOptions($custom_table, false),
            $custom_view,
            ['kanban_blocked_keys', 'kanban_expedite_keys']
        );
        $date_options = static::getColumnOptionsByType($custom_table, ColumnType::COLUMN_TYPE_DATE());
        $text_options = static::getColumnOptionsByType($custom_table, [
            ColumnType::TEXT, ColumnType::TEXTAREA, ColumnType::AUTO_NUMBER,
        ]);
        $people_options = static::getColumnOptionsByType($custom_table, [
            ColumnType::SELECT, ColumnType::SELECT_VALTEXT, ColumnType::SELECT_TABLE,
            ColumnType::USER, ColumnType::ORGANIZATION,
        ]);
        $number_options = static::getColumnOptionsByType($custom_table, static::numberColumnTypes());
        $image_options = static::getColumnOptionsByType($custom_table, [ColumnType::IMAGE]);
        // select_table as well as the two choice types: the board draws labels
        // from any column with a fixed list of values, and a column the board
        // accepts but the form cannot show is wiped the first time these
        // settings are saved
        $labels_options = static::getColumnOptionsByType($custom_table, [
            ColumnType::SELECT, ColumnType::SELECT_VALTEXT, ColumnType::SELECT_TABLE,
        ]);
        $badge_options = static::getColumnOptionsByType($custom_table, static::badgeColumnTypes());

        $has_workflow = !is_null(Workflow::getWorkflowByTable($custom_table));
        // with no column to group by, the workflow is the only board there can be
        $default_source = is_nullorempty($group_column_options) && $has_workflow
            ? static::SOURCE_WORKFLOW : static::SOURCE_COLUMN;

        // The view menu only offers a kanban where one can be drawn, so this is
        // the screen reached some other way. Say what is missing: a required
        // list with nothing in it is a form the user cannot get out of.
        if (is_nullorempty($group_column_options) && !$has_workflow) {
            $form->html('<div class="alert alert-warning" style="margin:0 70px;">'
                . esc_html(exmtrans('custom_view.message.kanban_no_group_column'))
                . '</div>')->plain();
        }

        // ------------------------------------------------- basic settings --
        // The five questions a board is made of: what the columns are, what
        // names the cards, what else the card shows, who is on the work, and
        // when it is due. Everything past this point changes how the board
        // looks or behaves, has a working default, and is folded away.
        // exmheader, switchbool and hasManyTable are registered on the form
        // at runtime by the Initialize middleware, so static analysis cannot
        // see them here (phpstan.neon.dist ignores these calls package-wide)
        $form->exmheader(exmtrans('common.basic_setting'))->hr();

        // Only worth asking when both ways are open. With no column to group
        // by there is nothing to choose, and the answer is already known.
        if ($has_workflow && !is_nullorempty($group_column_options)) {
            $form->select('kanban_source', exmtrans("custom_view.kanban_source"))
                ->required()
                ->default($default_source)
                ->disableClear()
                ->options([
                    static::SOURCE_COLUMN => exmtrans("custom_view.kanban_source_options.column"),
                    static::SOURCE_WORKFLOW => exmtrans("custom_view.kanban_source_options.workflow"),
                ])
                ->attribute(['data-filtertrigger' => true])
                ->help(exmtrans("custom_view.help.kanban_source"));
        } else {
            $form->hidden('kanban_source')->default($default_source);
        }

        // The board cannot be drawn without it, so it is required - but only for
        // a column board. On a workflow board the field is hidden and disabled,
        // which drops it from the request and turns the rule off with it.
        //
        // Left out when the workflow makes the columns and no column could:
        // there is nothing to put in it. Kept, empty, when there is no workflow
        // either, so the form cannot be saved into a board that can never be
        // drawn - the warning above says what to do about that.
        if (!is_nullorempty($group_column_options) || !$has_workflow) {
            $form->select('kanban_group_column_id', exmtrans("custom_view.kanban_group_column"))
                ->required()
                ->options($group_column_options)
                ->rules('required_if:kanban_source,' . static::SOURCE_COLUMN, [
                    'required_if' => exmtrans('custom_view.message.kanban_group_column_required'),
                ])
                ->attribute(['data-filter' => json_encode(['key' => 'kanban_source', 'value' => static::SOURCE_COLUMN])])
                ->help(exmtrans("custom_view.help.kanban_group_column"));
        }

        if (!is_nullorempty($text_options)) {
            $form->select('kanban_title_column_id', exmtrans("custom_view.kanban_title_column"))
                ->options($text_options)
                ->help(exmtrans("custom_view.help.kanban_title_column"));
        }

        if (!is_nullorempty($people_options)) {
            $form->select('kanban_assignee_column_id', exmtrans("custom_view.kanban_assignee_column"))
                ->options($people_options)
                ->help(exmtrans("custom_view.help.kanban_assignee_column"));
        }

        if (!is_nullorempty($date_options)) {
            $form->select('kanban_limit_column_id', exmtrans("custom_view.kanban_limit_column"))
                ->options($date_options)
                ->attribute(['data-filtertrigger' => true])
                ->help(exmtrans("custom_view.help.kanban_limit_column"));
        }

        $form->switchbool('kanban_editable', exmtrans("custom_view.kanban_editable"))
            ->default(true)
            ->help(exmtrans("custom_view.help.kanban_editable"));

        // card body columns. Not required: the record label alone is a valid card.
        $form->hasManyTable('custom_view_columns', exmtrans("custom_view.kanban_card_columns"), function ($form) use ($custom_table) {
            $targetOptions = $custom_table->getColumnsSelectOptions([
                'append_table' => true,
                'include_parent' => true,
                'include_workflow' => true,
            ]);

            $field = $form->select('view_column_target', exmtrans("custom_view.view_column_target"))->required()
                ->options($targetOptions);

            if (boolval(config('exment.form_column_option_group', false))) {
                $targetGroups = static::convertGroups($targetOptions, $custom_table);
                $field->groups($targetGroups);
            }

            $form->text('view_column_name', exmtrans("custom_view.view_column_name"));
            $form->select('kanban_position', exmtrans("custom_view.kanban_position"))
                ->options(static::getPositionOptions())
                ->default(static::POS_META);
            // The same picker the data list uses, so one look is configured
            // once and worn everywhere. Left empty the card follows the
            // column's own appearance, and a column with none of that falls
            // back to the label-and-value layout it has always had.
            $form->select('grid_preset', exmtrans("custom_view.kanban_style"))
                ->options(CellStylePreset::getPickerOptions())
                ->attribute([
                    'data-cellstyle-preset' => $custom_table->table_name,
                    'data-cellstyle-preset-label' => exmtrans('cell_style_preset.edit_preset'),
                    'data-cellstyle-preset-placeholder' => exmtrans('cell_style_preset.select_placeholder'),
                    'data-cellstyle-types' => json_encode(static::getColumnTypeMap($targetOptions)),
                ])
                ->help(exmtrans("custom_view.help.kanban_style"));
            $form->icon('kanban_icon', exmtrans("custom_view.kanban_icon"))
                ->default('')
                ->attribute(['style' => 'width:100%']);
            $form->hidden('order')->default(0);
        })->setTableColumnWidth(3, 2, 2, 2, 2, 1)
        ->rowUpDown('order', 10)
        ->descriptionHtml(exmtrans("custom_view.description_custom_view_kanban_columns"));

        // ---------------------------------------------- advanced settings --
        // Board tuning, behind one line the user clicks. A view that already
        // uses any of it opens with the block unfolded - a setting the user
        // cannot see is a setting they think they have lost.
        static::openFoldSection(
            $form,
            exmtrans('custom_view.kanban_advanced_setting'),
            static::hasKanbanAdvancedSetting($custom_view)
        );

        // ------------------------------------------------ card appearance --
        $form->exmheader(exmtrans('custom_view.kanban_card_setting'))->no(5);

        // trello-style card extras: cover image, colored label strip, corner badge.
        // Each style select only appears once its column is picked.
        if (!is_nullorempty($image_options)) {
            $form->select('kanban_cover_column_id', exmtrans("custom_view.kanban_cover_column"))
                ->options($image_options)
                ->attribute(['data-filtertrigger' => true])
                ->help(exmtrans("custom_view.help.kanban_cover_column"));

            $form->select('kanban_cover_fit', exmtrans("custom_view.kanban_cover_fit"))
                ->options([
                    static::COVER_FIT_COVER => exmtrans("custom_view.kanban_cover_fit_options.cover"),
                    static::COVER_FIT_CONTAIN => exmtrans("custom_view.kanban_cover_fit_options.contain"),
                ])
                ->default(static::COVER_FIT_COVER)
                ->attribute(['data-filter' => json_encode(['key' => 'kanban_cover_column_id', 'hasValue' => true])])
                ->help(exmtrans("custom_view.help.kanban_cover_fit"));
        }

        if (!is_nullorempty($labels_options)) {
            $form->select('kanban_labels_column_id', exmtrans("custom_view.kanban_labels_column"))
                ->options($labels_options)
                ->attribute(['data-filtertrigger' => true])
                ->help(exmtrans("custom_view.help.kanban_labels_column"));

            $form->select('kanban_labels_style', exmtrans("custom_view.kanban_labels_style"))
                ->options([
                    static::LABELS_STYLE_CHIP => exmtrans("custom_view.kanban_labels_style_options.chip"),
                    static::LABELS_STYLE_BAR => exmtrans("custom_view.kanban_labels_style_options.bar"),
                ])
                ->default(static::LABELS_STYLE_CHIP)
                ->attribute(['data-filter' => json_encode(['key' => 'kanban_labels_column_id', 'hasValue' => true])])
                ->help(exmtrans("custom_view.help.kanban_labels_style"));
        }

        if (!is_nullorempty($badge_options)) {
            $form->select('kanban_badge_column_id', exmtrans("custom_view.kanban_badge_column"))
                ->options($badge_options)
                ->help(exmtrans("custom_view.help.kanban_badge_column"));
        }

        if (!is_nullorempty($number_options)) {
            $form->select('kanban_progress_column_id', exmtrans("custom_view.kanban_progress_column"))
                ->options($number_options)
                ->attribute(['data-filtertrigger' => true])
                ->help(exmtrans("custom_view.help.kanban_progress_column"));

            $form->number('kanban_progress_max', exmtrans("custom_view.kanban_progress_max"))
                ->min(1)
                ->max(1000000)
                ->default(100)
                ->attribute(['data-filter' => json_encode(['key' => 'kanban_progress_column_id', 'hasValue' => true])])
                ->help(exmtrans("custom_view.help.kanban_progress_max"));
        }

        if (!is_nullorempty($date_options)) {
            // sits with the rest of the card marks, even though the date column
            // it tunes is set in the basic block
            $form->number('kanban_limit_warn', exmtrans("custom_view.kanban_limit_warn"))
                ->min(0)
                ->max(9999)
                ->default(2)
                ->attribute(['data-filter' => json_encode(['key' => 'kanban_limit_column_id', 'hasValue' => true])])
                ->help(exmtrans("custom_view.help.kanban_limit_warn"));

            $form->select('kanban_age_column_id', exmtrans("custom_view.kanban_age_column"))
                ->options($date_options)
                ->attribute(['data-filtertrigger' => true])
                ->help(exmtrans("custom_view.help.kanban_age_column"));

            $form->text('kanban_age_steps', exmtrans("custom_view.kanban_age_steps"))
                ->default('1,2,3')
                ->rules(['nullable', 'regex:/^\s*\d+(\.\d+)?\s*(,\s*\d+(\.\d+)?\s*){2}$/'], [
                    'regex' => exmtrans('custom_view.message.kanban_age_steps_format'),
                ])
                ->attribute([
                    'data-filter' => json_encode(['key' => 'kanban_age_column_id', 'hasValue' => true]),
                    'placeholder' => '1,2,3',
                ])
                ->help(exmtrans("custom_view.help.kanban_age_steps"));
        }

        // -------------------------------------------- columns of the board --
        $form->exmheader(exmtrans('custom_view.kanban_column_setting'))->no(5);

        if (!is_nullorempty($swimlane_column_options)) {
            $form->select('kanban_swimlane_column_id', exmtrans("custom_view.kanban_swimlane_column"))
                ->options($swimlane_column_options)
                ->help(exmtrans("custom_view.help.kanban_swimlane_column"));
        }

        if (!is_nullorempty($value_options)) {
            // a board that has to show every value it can hold is a board nobody
            // reads: closed work is most of the table and none of the work
            $form->multipleSelect('kanban_hide_keys', exmtrans("custom_view.kanban_hide_keys"))
                ->options($value_options)
                ->help(exmtrans("custom_view.help.kanban_hide_keys"));

            $form->multipleSelect('kanban_done_keys', exmtrans("custom_view.kanban_done_keys"))
                ->options($value_options)
                ->help(exmtrans("custom_view.help.kanban_done_keys"));
        }

        // Work that has stopped looks exactly like work in flight until the
        // board is told which values mean stopped.
        if (!is_nullorempty($mark_options)) {
            $form->multipleSelect('kanban_blocked_keys', exmtrans("custom_view.kanban_blocked_keys"))
                ->options($mark_options)
                ->help(exmtrans("custom_view.help.kanban_blocked_keys"));

            $form->multipleSelect('kanban_expedite_keys', exmtrans("custom_view.kanban_expedite_keys"))
                ->options($mark_options)
                ->help(exmtrans("custom_view.help.kanban_expedite_keys"));
        }

        if (!is_nullorempty($number_options)) {
            // a running total is a display, not a limit: keeping it apart from
            // the WIP setting is what lets a board show yen and still cap cards
            $form->select('kanban_sum_column_id', exmtrans("custom_view.kanban_sum_column"))
                ->options($number_options)
                ->help(exmtrans("custom_view.help.kanban_sum_column"));
        }

        $form->switchbool('kanban_col_age', exmtrans("custom_view.kanban_col_age"))
            ->default(false)
            ->help(exmtrans("custom_view.help.kanban_col_age"));

        if (!is_nullorempty($value_options)) {
            // values are picked from the table itself, never typed by hand
            $form->hasManyJsonTable('kanban_wips', exmtrans("custom_view.kanban_wips"), function ($form) use ($value_options) {
                $form->select('kanban_wip_key', exmtrans("custom_view.kanban_wip_key"))
                    ->required()
                    ->options($value_options);
                $form->number('kanban_wip_limit', exmtrans("custom_view.kanban_wip_limit"))
                    ->required()
                    ->min(1)
                    // 999 for a count of cards, no upper limit for a total of a number column (#2184)
                    ->rules([new \Exceedone\Exment\Validator\KanbanWipLimitRule()])
                    ->default(5);
            })->setTableColumnWidth(8, 3, 1)
            ->help(exmtrans("custom_view.help.kanban_wips"));

            if (!is_nullorempty($number_options)) {
                $form->select('kanban_wip_column_id', exmtrans("custom_view.kanban_wip_column"))
                    ->options($number_options)
                    ->help(exmtrans("custom_view.help.kanban_wip_column"));
            }

            $form->select('kanban_wip_enforce', exmtrans("custom_view.kanban_wip_enforce"))
                ->options([
                    static::WIP_ENFORCE_OFF => exmtrans("custom_view.kanban_wip_enforce_options.off"),
                    static::WIP_ENFORCE_WARN => exmtrans("custom_view.kanban_wip_enforce_options.warn"),
                    static::WIP_ENFORCE_BLOCK => exmtrans("custom_view.kanban_wip_enforce_options.block"),
                ])
                ->default(static::WIP_ENFORCE_OFF)
                ->help(exmtrans("custom_view.help.kanban_wip_enforce"));

            // a rule written on the column is a rule the team reads every day
            $form->hasManyJsonTable('kanban_policies', exmtrans("custom_view.kanban_policies"), function ($form) use ($value_options) {
                $form->select('kanban_policy_key', exmtrans("custom_view.kanban_policy_key"))
                    ->required()
                    ->options($value_options);
                $form->text('kanban_policy_text', exmtrans("custom_view.kanban_policy_text"))
                    ->required();
            })->setTableColumnWidth(4, 7, 1)
            ->help(exmtrans("custom_view.help.kanban_policies"));
        }

        // ------------------------------------------------ board behaviour --
        $form->exmheader(exmtrans('custom_view.kanban_board_setting'))->no(5);

        if (!is_nullorempty($people_options)) {
            // Left empty the panel builds itself from every column the board
            // reads, which on a wide table is a dozen selects nobody uses.
            $form->multipleSelect('kanban_filter_column_ids', exmtrans("custom_view.kanban_filter_columns"))
                ->options($people_options)
                ->help(exmtrans("custom_view.help.kanban_filter_columns"));

            // "mine" is not always "assigned to me": on a board of requests the
            // person who raised the work follows it, not the one carrying it out
            $form->select('kanban_mine_column_id', exmtrans("custom_view.kanban_mine_column"))
                ->options($people_options + [static::MINE_CREATED_USER => exmtrans('common.created_user')])
                ->help(exmtrans("custom_view.help.kanban_mine_column"));
        }

        if (!is_nullorempty($ai_column_options)) {
            $form->select('kanban_ai_column_id', exmtrans("custom_view.kanban_ai_column"))
                ->options($ai_column_options)
                ->help(exmtrans("custom_view.help.kanban_ai_column"));
        }

        $form->switchbool('kanban_kpi', exmtrans("custom_view.kanban_kpi"))
            ->default(true)
            ->help(exmtrans("custom_view.help.kanban_kpi"));

        $form->switchbool('kanban_quickadd', exmtrans("custom_view.kanban_quickadd"))
            ->default(true)
            ->help(exmtrans("custom_view.help.kanban_quickadd"));

        $form->switchbool('kanban_bulk', exmtrans("custom_view.kanban_bulk"))
            ->default(true)
            ->help(exmtrans("custom_view.help.kanban_bulk"));

        $form->switchbool('kanban_editform', exmtrans("custom_view.kanban_editform"))
            ->default(true)
            ->help(exmtrans("custom_view.help.kanban_editform"));

        $form->switchbool('kanban_drawer', exmtrans("custom_view.kanban_drawer"))
            ->default(true)
            ->attribute(['data-filtertrigger' => true])
            ->help(exmtrans("custom_view.help.kanban_drawer"));

        if ($has_workflow) {
            $form->switchbool('kanban_history', exmtrans("custom_view.kanban_history"))
                ->default(true)
                ->attribute(['data-filter' => json_encode(['key' => 'kanban_drawer', 'value' => '1'])])
                ->help(exmtrans("custom_view.help.kanban_history"));
        }

        // ----------------------------------------------- how much to load --
        // The two caps work together and are read wrong apart, so they are set
        // side by side: per column first, whole board second.
        $form->exmheader(exmtrans('custom_view.kanban_load_setting'))->no(5);

        $form->number('kanban_col_count', exmtrans("custom_view.kanban_col_count"))
            ->min(0)
            ->max(500)
            ->default(0)
            ->help(exmtrans("custom_view.help.kanban_col_count"));

        $form->number('kanban_max_count', exmtrans("custom_view.kanban_max_count"))
            ->min(1)
            ->max(2000)
            ->default(config('exment.kanban_max_size_count', 300))
            ->help(exmtrans("custom_view.help.kanban_max_count"));

        // --------------------------------------------------- view infobox --
        $form->exmheader(exmtrans('custom_view.view_infobox_setting'))->no(5);

        static::setViewInfoboxFields($form);

        static::closeFoldSection($form);

        // sort setting
        static::setSortFields($form, $custom_table, false, $custom_view);

        // filter setting
        static::setFilterFields($form, $custom_table, false, $custom_view);
    }

    /**
     * Whether this view already uses something out of the folded block.
     *
     * A setting the user cannot see is a setting they think they have lost, so
     * a view carrying any of these opens with the block already unfolded. A
     * brand new view carries none of them and opens folded.
     *
     * @param CustomView|null $custom_view
     * @return bool
     */
    protected static function hasKanbanAdvancedSetting($custom_view): bool
    {
        if (!isset($custom_view) || !isset($custom_view->id)) {
            return false;
        }

        // options whose default is "nothing chosen"
        $keys = [
            'kanban_swimlane_column_id', 'kanban_cover_column_id', 'kanban_labels_column_id',
            'kanban_badge_column_id', 'kanban_progress_column_id', 'kanban_age_column_id',
            'kanban_mine_column_id', 'kanban_ai_column_id', 'kanban_sum_column_id',
            'kanban_wip_column_id', 'kanban_wips', 'kanban_policies', 'kanban_done_keys',
            'kanban_hide_keys', 'kanban_blocked_keys', 'kanban_expedite_keys',
            'kanban_filter_column_ids', 'kanban_wip_enforce',
        ];
        foreach ($keys as $key) {
            if (!is_nullorempty($custom_view->{$key})) {
                return true;
            }
        }

        // a count of 0 means "not used", and is_nullorempty() reads 0 as a value
        if (intval($custom_view->kanban_col_count) > 0) {
            return true;
        }

        if (boolval($custom_view->kanban_col_age) || boolval($custom_view->use_view_infobox)) {
            return true;
        }

        // switches that start on: turned off is a setting too
        foreach (['kanban_kpi', 'kanban_quickadd', 'kanban_bulk', 'kanban_editform', 'kanban_drawer', 'kanban_history'] as $key) {
            $value = $custom_view->{$key};
            if (!is_null($value) && !boolval($value)) {
                return true;
            }
        }

        return false;
    }
}
