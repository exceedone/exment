<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\ChangeSet;
use Exceedone\Exment\Model\ChangeSetItem;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\ChangeApproval\ChangeApproval;
use Exceedone\Exment\Services\ChangeApproval\ChangeSetDecisions;
use Exceedone\Exment\Services\ChangeApproval\ChangeSets;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The change sets (ISS03149): the list (the drafts first), a change set with what it changes and
 * the decision (approve, reject, withdraw, undo), and the rules of stage 1. Only on the pages,
 * signed in: there is no route of the API, and every decision checks again that it is not a
 * request with a token or a key. While the feature is off, the URLs are not there (Features).
 */
class ChangeSetController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('change_set.header'), exmtrans('change_set.header'), exmtrans('change_set.description'), 'fa-check-square-o');
    }

    protected static function me(): LoginUser
    {
        $user = \Exment::user();
        if (!($user instanceof LoginUser) || !ChangeApproval::enabled() || !ChangeSetDecisions::isApprover($user)) {
            abort(403);
        }
        return $user;
    }

    protected static function find(string $id): ChangeSet
    {
        /** @var ChangeSet $set */
        $set = ChangeSet::query()->findOrFail(intval($id));
        return $set;
    }

    public function index(Request $request, Content $content): Content
    {
        $user = static::me();
        ChangeSets::expire();
        $status = $request->get('status');
        $query = ChangeSet::query()->orderByRaw("CASE WHEN status IN ('draft', 'conflict') THEN 0 ELSE 1 END")->orderByDesc('id')->limit(200);
        if (is_string($status) && in_array($status, ChangeSet::STATUSES, true)) {
            $query->where('status', $status);
        } else {
            $status = null;
        }
        $sets = $query->get();
        $all = ChangeApproval::aiRule();
        $this->AdminContent($content);
        $content->row(view('exment::change_set.index', [
            'sets' => $sets,
            'status' => $status,
            'users' => static::users($sets->pluck('author_user_id')->merge($sets->pluck('decided_by'))->all()),
            // the drafts of the same table: told, the one applied later is in conflict
            'sameTable' => static::sameTable($sets),
            'me' => $user,
            'rule' => $all,
            'tables' => CustomTable::filterList()->filter(fn ($t) => !in_array($t->table_name, SystemTableName::arrays(), true))->values(),
            'exempt' => \Exceedone\Exment\Model\ChangeApprovalRule::query()->where('scope', 'table')->where('required', false)->pluck('custom_table_id')->map(fn ($id) => intval($id))->all(),
        ]));
        return $content;
    }

    public function detail(Request $request, Content $content, string $id): Content
    {
        $user = static::me();
        ChangeSets::expire();
        $set = static::find($id);
        $items = $set->items()->orderBy('seq')->get();
        $this->AdminContent($content);
        $content->row(view('exment::change_set.show', [
            'set' => $set,
            'items' => $items,
            'byTable' => $items->groupBy(fn (ChangeSetItem $item) => strval($item->table_name)),
            'users' => static::users([$set->author_user_id, $set->decided_by]),
            'whyNot' => ChangeSetDecisions::whyNotApprove($set, $user),
            'canWithdraw' => $set->isOpen() && intval($set->author_user_id) === intval($user->base_user_id),
            'canUndo' => ChangeSetDecisions::canUndo($set),
            'sameTable' => static::sameTable(collect([$set]))[$set->id] ?? [],
            'undoOf' => isset($set->undo_of) ? ChangeSet::query()->find($set->undo_of) : null,
        ]));
        return $content;
    }

    public function approve(Request $request, string $id): \Illuminate\Http\RedirectResponse
    {
        $user = static::me();
        $set = static::find($id);
        try {
            $status = ChangeSetDecisions::approve($set, $user, strval($request->get('note', '')));
            admin_toastr(exmtrans('change_set.message.' . $status), $status === ChangeSet::APPLIED ? 'success' : 'warning');
        } catch (\RuntimeException $e) {
            admin_toastr($e->getMessage(), 'error');
        }
        return redirect()->to(ChangeSets::url($set));
    }

    /**
     * Approve the drafts chosen, from the oldest (the order they were asked in).
     */
    public function bulk(Request $request): \Illuminate\Http\RedirectResponse
    {
        $user = static::me();
        $ids = array_values(array_filter(array_map('intval', (array) $request->get('ids', []))));
        sort($ids);
        $applied = 0;
        $other = 0;
        foreach ($ids as $id) {
            $set = ChangeSet::query()->find($id);
            if (!$set instanceof ChangeSet) {
                continue;
            }
            try {
                $status = ChangeSetDecisions::approve($set, $user);
                $status === ChangeSet::APPLIED ? $applied++ : $other++;
            } catch (\RuntimeException $e) {
                $other++;
            }
        }
        admin_toastr(exmtrans('change_set.message.bulk_done', ['applied' => $applied, 'other' => $other]), $other === 0 ? 'success' : 'warning');
        return redirect()->to(admin_url('change_sets'));
    }

    public function reject(Request $request, string $id): \Illuminate\Http\RedirectResponse
    {
        $user = static::me();
        $set = static::find($id);
        try {
            ChangeSetDecisions::reject($set, $user, strval($request->get('note', '')));
            admin_toastr(exmtrans('change_set.message.rejected'));
        } catch (\RuntimeException $e) {
            admin_toastr($e->getMessage(), 'error');
        }
        return redirect()->to(ChangeSets::url($set));
    }

    public function withdraw(Request $request, string $id): \Illuminate\Http\RedirectResponse
    {
        $user = static::me();
        $set = static::find($id);
        try {
            ChangeSetDecisions::withdraw($set, $user);
            admin_toastr(exmtrans('change_set.message.withdrawn'));
        } catch (\RuntimeException $e) {
            admin_toastr($e->getMessage(), 'error');
        }
        return redirect()->to(ChangeSets::url($set));
    }

    public function undo(Request $request, string $id): \Illuminate\Http\RedirectResponse
    {
        $user = static::me();
        $set = static::find($id);
        try {
            $result = ChangeSetDecisions::undo($set, $user);
            admin_toastr(exmtrans('change_set.message.undone', ['removed' => count($result['removed']), 'kept' => count($result['kept'])]), count($result['kept']) > 0 ? 'warning' : 'success');
        } catch (\RuntimeException $e) {
            admin_toastr($e->getMessage(), 'error');
        }
        return redirect()->to(ChangeSets::url($set));
    }

    /**
     * The rules of stage 1: the changes of AI need an approval (all the tables), whether the one
     * who asked may approve too, and the tables let through.
     */
    public function settings(Request $request): \Illuminate\Http\RedirectResponse
    {
        static::me();
        $rule = ChangeApproval::aiRule();
        $rule->active = boolval($request->get('require_ai'));
        $rule->required = true;
        $rule->self_approve = boolval($request->get('self_approve'));
        $rule->save();
        // the rules of the tables follow the choice of who approves
        \Exceedone\Exment\Model\ChangeApprovalRule::query()->where('scope', 'table')->update(['self_approve' => $rule->self_approve]);
        $exempt = array_map('intval', (array) $request->get('exempt', []));
        foreach (CustomTable::filterList() as $table) {
            if (in_array($table->table_name, SystemTableName::arrays(), true)) {
                continue;
            }
            ChangeApproval::setTableRequired($table, !in_array(intval($table->id), $exempt, true));
        }
        admin_toastr(exmtrans('common.message.success_execute'));
        return redirect()->to(admin_url('change_sets'));
    }

    /**
     * The users by id (their names).
     *
     * @param array<int, mixed> $ids
     * @return \Illuminate\Support\Collection<array-key, mixed>
     */
    protected static function users(array $ids): \Illuminate\Support\Collection
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (count($ids) === 0) {
            return collect();
        }
        return getModelName(SystemTableName::USER)::query()->withoutGlobalScopes()->whereIn('id', $ids)->get()->keyBy('id');
    }

    /**
     * For each open change set, the other open change sets on one of its tables.
     *
     * @param \Illuminate\Support\Collection<int, ChangeSet> $sets
     * @return array<int, array<int, int>>
     */
    protected static function sameTable(\Illuminate\Support\Collection $sets): array
    {
        $open = $sets->filter(fn (ChangeSet $set) => $set->isOpen())->pluck('id')->all();
        if (count($open) === 0) {
            return [];
        }
        $openIds = ChangeSet::query()->whereIn('status', [ChangeSet::DRAFT, ChangeSet::CONFLICT])->pluck('id')->all();
        $items = ChangeSetItem::query()->whereIn('change_set_id', $openIds)->whereNotNull('table_name')->get(['change_set_id', 'table_name']);
        $byTable = [];
        foreach ($items as $item) {
            $byTable[strval($item->table_name)][intval($item->change_set_id)] = true;
        }
        $out = [];
        foreach ($items as $item) {
            $id = intval($item->change_set_id);
            if (!in_array($id, $open, true)) {
                continue;
            }
            foreach (array_keys($byTable[strval($item->table_name)]) as $other) {
                if ($other !== $id) {
                    $out[$id][$other] = $other;
                }
            }
        }
        return array_map(fn ($list) => array_values($list), $out);
    }
}
