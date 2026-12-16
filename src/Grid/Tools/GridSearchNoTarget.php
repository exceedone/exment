<?php

namespace Exceedone\Exment\Grid\Tools;

use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\CustomTable;
use ExmentAdminCore\Admin\Grid;
use ExmentAdminCore\Admin\Grid\Tools\AbstractTool;

/**
 * One line next to the search box of the data list, when a word was searched on a table
 * that has nothing to search.
 *
 * The search box looks at the columns with "search index" and "freeword search target" both
 * on (CustomTable::getFreewordSearchColumns()), and at the text of the files when that
 * search is on. A table with none of these answers every word with an empty list
 * (CustomValue::setSearchQueryOrWhere(): `1 = 0`), which reads as "the data is not there".
 * The line says why, and gives a link to the column settings to a user who may change them.
 *
 * It writes nothing when no word was searched, or when the table has something to search:
 * the list and its query are not changed.
 */
class GridSearchNoTarget extends AbstractTool
{
    /** @var CustomTable */
    protected $custom_table;

    /** @var bool the link to the column settings is not put in a dialog */
    protected $withLink;

    /**
     * @param CustomTable $custom_table
     * @param bool $withLink
     */
    public function __construct(CustomTable $custom_table, bool $withLink = true)
    {
        $this->custom_table = $custom_table;
        $this->withLink = $withLink;
    }

    /**
     * Whether the search box of the list of this table has anything to search.
     *
     * @param CustomTable $custom_table
     * @return bool
     */
    public static function hasTarget(CustomTable $custom_table): bool
    {
        if (count($custom_table->getFreewordSearchColumns()) > 0) {
            return true;
        }
        // the same two additions as CustomValue::setSearchQueryOrWhere(): the documents, the text of the files
        if (boolval(config('exment.search_document', false))) {
            return true;
        }
        return \Exceedone\Exment\Services\Meili\FileTextDb::searched();
    }

    /**
     * @return string
     */
    public function render()
    {
        $word = request()->query(Grid::getSearchKey());
        if (!is_string($word) || trim($word) === '') {
            return '';
        }
        if (static::hasTarget($this->custom_table)) {
            return '';
        }

        $message = e(exmtrans('custom_value.search_no_target', [
            'index' => exmtrans('custom_column.options.index_enabled'),
            'freeword' => exmtrans('custom_column.options.freeword_search'),
        ]));

        $link = '';
        if ($this->withLink && $this->custom_table->hasPermission(Permission::CUSTOM_TABLE)) {
            $url = e(admin_urls('column', $this->custom_table->table_name));
            $label = e(exmtrans('custom_value.search_no_target_setting'));
            $link = "&nbsp;<a class=\"exm-search-no-target-setting\" href=\"{$url}\">{$label}</a>";
        }

        return <<<HTML
<span class="exm-search-no-target text-warning" role="status" style="display: inline-block; margin-left: 8px; vertical-align: middle;">
    <i class="fa fa-exclamation-triangle" aria-hidden="true"></i>&nbsp;{$message}{$link}
</span>
HTML;
    }
}
