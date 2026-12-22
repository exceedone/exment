<?php

namespace Exceedone\Exment\Controllers;

use ExmentAdminCore\Admin\Facades\Admin;
use ExmentAdminCore\Admin\Grid;
use ExmentAdminCore\Admin\Layout\Content;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Jobs\SafetyCheckSendJob;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\SafetyCheck\SafetyCheckDefine;
use Exceedone\Exment\Services\SafetyCheck\SafetyCheckSendLock;
use Exceedone\Exment\Services\SafetyCheck\SafetyCheckSender;
use Illuminate\Http\Request;

class SafetyCheckController extends AdminControllerBase
{
    /** @var array<int|string, int> */
    protected $answeredCounts = [];

    public function __construct()
    {
        $this->setPageInfo(exmtrans('safety.menu_title'), exmtrans('safety.menu_title'), exmtrans('safety.description'), 'fa-heartbeat');
    }

    /**
     * System-admin gate, called first in every action.
     *
     * Deliberately NOT constructor middleware: Exment controllers extend the host
     * app's App\Http\Controllers\Controller, which on the Laravel 11/12 skeleton is
     * an empty class without middleware(), so $this->middleware() there is a fatal
     * "Call to undefined method" on every request of this controller.
     */
    protected function authorizeSystemAdmin(): void
    {
        $user = \Exment::user();
        if (!$user || !$user->hasPermission(Permission::SYSTEM)) {
            abort(403);
        }
    }

    public function index(Request $request, Content $content)
    {
        $this->authorizeSystemAdmin();
        $content = $this->AdminContent($content);
        if (!$this->isInstalled()) {
            return $content->withError(exmtrans('safety.menu_title'), exmtrans('safety.message_not_installed'));
        }
        return $content
            ->body(view('exment::safety.index', ['targetSummary' => SafetyCheckSender::targetSummary()]))
            ->body($this->grid());
    }

    protected function isInstalled(): bool
    {
        $eventTable = CustomTable::getEloquent(SafetyCheckDefine::TABLE_EVENT);
        $answerTable = CustomTable::getEloquent(SafetyCheckDefine::TABLE_ANSWER);
        if (!$eventTable || !$answerTable) {
            return false;
        }
        foreach (['title', 'trigger_type', 'event_status', 'triggered_at'] as $name) {
            if (!CustomColumn::getEloquent($name, $eventTable)) {
                return false;
            }
        }
        foreach (['event', 'answer_status'] as $name) {
            if (!CustomColumn::getEloquent($name, $answerTable)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return \Illuminate\Http\RedirectResponse
     */
    protected function notInstalledResponse()
    {
        admin_toastr(exmtrans('safety.message_not_installed'), 'error');
        return redirect(admin_url('safety_check'));
    }

    /**
     * @return Grid
     */
    protected function grid()
    {
        $eventTable = CustomTable::getEloquent(SafetyCheckDefine::TABLE_EVENT);
        $answerTable = CustomTable::getEloquent(SafetyCheckDefine::TABLE_ANSWER);

        $classname = getModelName(SafetyCheckDefine::TABLE_EVENT);
        $grid = new Grid(new $classname());

        $grid->model()->orderBy('id', 'desc');

        $grid->model()->collection(function ($collection) use ($answerTable) {
            $this->answeredCounts = $this->answeredCounts($answerTable, $collection);
            return $collection;
        });

        // the key in a query. Its name in the page (the column of the grid, the field of the filter) is the plain one: the key
        // of a text without the search index has a COLLATE on a table with typed columns only, and a blank in the name of a
        // field does not come back in the request
        $columnKey = function ($name) use ($eventTable) {
            return CustomColumn::getEloquent($name, $eventTable)->getQueryKey();
        };
        $columnName = function ($name) use ($eventTable, $columnKey) {
            return \Exceedone\Exment\Services\Storage\ShadowlessQuery::key(CustomColumn::getEloquent($name, $eventTable), true) ?? $columnKey($name);
        };

        // a table without the JSON copy of the single-valued columns: the key is the typed column, which the row does
        // not show (an internal attribute): the cells read the value of the row instead (ShadowlessQuery)
        $shadowless = \Exceedone\Exment\Services\Storage\ShadowlessQuery::appliesTo($eventTable);
        $cell = function ($value, $row, string $name) use ($shadowless) {
            return $shadowless && $row instanceof CustomValue ? $row->getValue($name) : $value;
        };

        $title = $grid->column($columnName('title'), exmtrans('safety.col_title'))->sortName($columnKey('title'));
        $title->sortable();
        if ($shadowless) {
            $title->display(function ($value, $column, CustomValue $row) use ($cell) {
                return esc_html(strval($cell($value, $row, 'title')));
            })->escape(false);
        }
        // sortable() is typed Column|string in exment-admin-core, so a column
        // that also gets a display callback is kept in a variable.
        $triggerType = $grid->column($columnName('trigger_type'), exmtrans('safety.col_trigger_type'))->sortName($columnKey('trigger_type'));
        $triggerType->sortable();
        // the callback escapes the label itself, so the grid must not escape it again
        $triggerType->display(function ($value, $column, CustomValue $row) use ($cell) {
            $value = $cell($value, $row, 'trigger_type');
            return esc_html(exmtrans('safety.trigger_type_' . $value));
        })->escape(false);
        $eventStatus = $grid->column($columnName('event_status'), exmtrans('safety.col_event_status'))->sortName($columnKey('event_status'));
        $eventStatus->sortable();
        $eventStatus->display(function ($value, $column, CustomValue $row) use ($cell) {
            $value = $cell($value, $row, 'event_status');
            $class = $value === SafetyCheckDefine::EVENT_CLOSED ? 'bg-secondary' : 'bg-success';
            return '<span class="badge ' . $class . '">' . esc_html(exmtrans('safety.event_status_' . $value)) . '</span>';
        })->escape(false);
        $triggeredAt = $grid->column($columnName('triggered_at'), exmtrans('safety.col_triggered_at'))->sortName($columnKey('triggered_at'));
        $triggeredAt->sortable();
        if ($shadowless) {
            $triggeredAt->display(function ($value, $column, CustomValue $row) use ($cell) {
                return esc_html(strval($cell($value, $row, 'triggered_at')));
            })->escape(false);
        }
        // The grid passes the row as the third argument; $this is bound to the
        // row as well, but would read as this controller.
        $grid->column('sent_count', exmtrans('safety.col_sent_count'))->display(function ($value, $column, CustomValue $row) {
            return (int) $row->getValue('sent_count');
        });
        $grid->column('target_count', exmtrans('safety.col_target_count'))->display(function ($value, $column, CustomValue $row) {
            return (int) $row->getValue('target_count');
        });
        $controller = $this;
        $grid->column('answered_count', exmtrans('safety.col_answered_count'))->display(function ($value, $column, CustomValue $row) use ($controller) {
            return $controller->getAnsweredCount($row->id);
        });

        $grid->disableCreateButton();
        $grid->disableExport();
        $grid->disableRowSelector();

        $grid->actions(function (Grid\Displayers\Actions $actions) use ($controller) {
            $actions->disableView();
            $actions->disableEdit();
            $actions->disableDelete();

            if ($actions->row->getValue('event_status') === SafetyCheckDefine::EVENT_CLOSED) {
                return;
            }

            $id = $actions->getKey();
            $actions->append($controller->rowActionHtml(
                admin_urls('safety_check', $id, 'resend'),
                'safety-resend-' . $id,
                exmtrans('safety.button_resend'),
                exmtrans('safety.confirm_resend')
            ));
            $actions->append($controller->rowActionHtml(
                admin_urls('safety_check', $id, 'close'),
                'safety-close-' . $id,
                exmtrans('safety.button_close'),
                exmtrans('safety.confirm_close')
            ));
        });

        $grid->filter(function ($filter) use ($columnKey, $columnName) {
            $filter->disableIdFilter();
            $filterBy = function (string $name, string $operator) use ($filter, $columnKey, $columnName) {
                $key = $columnKey($name);
                $label = exmtrans('safety.col_' . $name);
                if ($key === $columnName($name)) {
                    return $filter->{$operator}($key, $label);
                }
                return $filter->where(function ($query) use ($key, $operator) {
                    // $this is the filter here (Grid\Filter\Where binds the closure to itself)
                    // @phpstan-ignore-next-line
                    $input = $this->input;
                    $operator === 'like' ? $query->where($key, 'like', '%' . $input . '%') : $query->where($key, $input);
                }, $label, $columnName($name));
            };
            $filterBy('title', 'like');
            $filterBy('trigger_type', 'equal')->select([
                SafetyCheckDefine::TRIGGER_MANUAL   => exmtrans('safety.trigger_type_manual'),
                SafetyCheckDefine::TRIGGER_DRILL    => exmtrans('safety.trigger_type_drill'),
                SafetyCheckDefine::TRIGGER_JMA_AUTO => exmtrans('safety.trigger_type_jma_auto'),
            ]);
            $filterBy('event_status', 'equal')->select([
                SafetyCheckDefine::EVENT_OPEN   => exmtrans('safety.event_status_open'),
                SafetyCheckDefine::EVENT_CLOSED => exmtrans('safety.event_status_closed'),
            ]);
        });

        Admin::script($this->rowActionScript());

        return $grid;
    }

    /**
     * @param int|string $eventId
     */
    public function getAnsweredCount($eventId): int
    {
        return (int) ($this->answeredCounts[$eventId] ?? 0);
    }

    public function rowActionHtml(string $url, string $formId, string $label, string $confirm): string
    {
        return sprintf(
            '<form id="%1$s" method="POST" action="%2$s" style="display:none;">%3$s</form>'
            . '<a href="javascript:void(0);" class="btn btn-sm btn-default me-1"'
            . ' data-safety-submit="%1$s" data-safety-title="%4$s" data-safety-text="%5$s">%4$s</a>',
            esc_html($formId),
            esc_html($url),
            csrf_field(),
            esc_html($label),
            esc_html($confirm)
        );
    }

    protected function rowActionScript(): string
    {
        $confirm = trans('admin.confirm');
        $cancel = trans('admin.cancel');
        // the words as JavaScript strings: a quote in a translation or a name must not end the string
        $confirmJs = esc_js_string($confirm);
        $cancelJs = esc_js_string($cancel);
        return <<<EOT
$('a[data-safety-submit]').off('click.safety').on('click.safety', function () {
    var formId = $(this).data('safety-submit');
    swal({
        title: $(this).data('safety-title'),
        text: $(this).data('safety-text'),
        type: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#DD6B55',
        confirmButtonText: {$confirmJs},
        cancelButtonText: {$cancelJs}
    }).then(function (result) {
        if (result.value) {
            document.getElementById(formId).submit();
        }
    });
});
EOT;
    }

    /**
     * @return \Illuminate\Http\RedirectResponse
     */
    public function send(Request $request)
    {
        $this->authorizeSystemAdmin();
        if (!$this->isInstalled()) {
            return $this->notInstalledResponse();
        }

        $title = trim((string) $request->get('title'));
        if ($title === '') {
            admin_toastr(exmtrans('safety.message_title_required'), 'error');
            return redirect(admin_url('safety_check'));
        }

        $triggerType = $request->get('trigger_type');
        if (!in_array($triggerType, [SafetyCheckDefine::TRIGGER_MANUAL, SafetyCheckDefine::TRIGGER_DRILL], true)) {
            $triggerType = SafetyCheckDefine::TRIGGER_MANUAL;
        }


        // one 送信 per admin at a time, so a double click does not start two events
        $sendLock = SafetyCheckSendLock::acquireKey(static::sendLockKey());
        if (!$sendLock) {
            admin_toastr(exmtrans('safety.message_send_in_progress'), 'error');
            return redirect(admin_url('safety_check'));
        }

        try {
            $eventTable = CustomTable::getEloquent(SafetyCheckDefine::TABLE_EVENT);
            $event = $eventTable->getValueModel();
            $event->setValue([
                'title' => $title,
                'trigger_type' => $triggerType,
                'event_status' => SafetyCheckDefine::EVENT_OPEN,
                'triggered_at' => now()->format('Y-m-d H:i:s'),
            ])->save();
        } catch (\Throwable $e) {
            $sendLock->release();
            throw $e;
        }

        // A new event, so nobody else can hold its lock yet. The admin's lock rides along with it:
        // both are kept while sending and released by SafetyCheckSendJob once the send is done.
        $eventLock = SafetyCheckSendLock::acquire($event->id);
        $this->broadcast($event, false, $eventLock ? $eventLock->with($sendLock) : $sendLock);

        admin_toastr(exmtrans('safety.message_send_succeeded'));
        return redirect(admin_url('safety_check'));
    }

    public static function sendLockKey(): string
    {
        return 'safety_check_send.' . \Exment::getUserId();
    }

    /**
     * Sending takes a while: a row, a mail and a LINE message for every user. It runs after the
     * response, so a proxy timeout cannot make it look failed and invite a second send.
     *
     * @param SafetyCheckSendLock|null $lock kept while sending, released once the send is done
     */
    protected function broadcast(CustomValue $event, bool $onlyUnanswered, ?SafetyCheckSendLock $lock): void
    {
        SafetyCheckSendJob::dispatchAfterResponse($event, $onlyUnanswered, $lock);
    }

    /**
     * @param int|string $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function resend(Request $request, $id)
    {
        $this->authorizeSystemAdmin();
        if (!$this->isInstalled()) {
            return $this->notInstalledResponse();
        }

        $eventTable = CustomTable::getEloquent(SafetyCheckDefine::TABLE_EVENT);
        $event = $this->findEventOrFail($eventTable, $id);

        if ($event->getValue('event_status') === SafetyCheckDefine::EVENT_CLOSED) {
            admin_toastr(exmtrans('safety.resend_closed_error'), 'error');
            return redirect(admin_url('safety_check'));
        }

        // taken before the throttle: a 再送 refused here must not use the throttle up
        $eventLock = SafetyCheckSendLock::acquire($event->id);
        if (!$eventLock) {
            admin_toastr(exmtrans('safety.message_send_in_progress'), 'error');
            return redirect(admin_url('safety_check'));
        }

        try {
            $throttle = (int) System::safety_check_resend_throttle_minutes();
            if ($throttle > 0) {
                $cutoff = now()->subMinutes($throttle)->format('Y-m-d H:i:s');
                $eventDbTable = getDBTableName($eventTable);
                // hybrid storage (ISS00064): a converted table keeps resent_at in its typed column too;
                // the JSON statement runs under the storage write protocol and the column follows it
                $reserved = \Exceedone\Exment\Services\Storage\StorageBulkWrite::run(
                    $eventDbTable,
                    function () use ($eventDbTable, $event, $cutoff) {
                        return \DB::table($eventDbTable)
                            ->where('id', $event->id)
                            ->where(function ($query) use ($cutoff) {
                                $query->whereNull('value->resent_at')
                                    ->orWhere('value->resent_at', '<=', $cutoff);
                            })
                            ->update(['value->resent_at' => now()->format('Y-m-d H:i:s')]);
                    },
                    null,
                    function ($storageTable) use ($eventDbTable, $event) {
                        \Exceedone\Exment\Services\Storage\StorageBulkWrite::projectKey($storageTable, $eventDbTable, $event->id, 'resent_at');
                    },
                    // a table without the JSON copy of the single-valued columns: resent_at is read and written in its
                    // typed column (the JSON has no resent_at there)
                    function ($storageTable) use ($eventDbTable, $event, $cutoff) {
                        $key = \Exceedone\Exment\Services\Storage\ValueKey::of($storageTable, 'resent_at');
                        $due = \DB::table($eventDbTable)
                            ->where('id', $event->id)
                            ->where(function ($query) use ($key, $cutoff) {
                                $query->whereNull($key)
                                    ->orWhere($key, '<=', $cutoff);
                            })
                            ->lockForUpdate()
                            ->exists();
                        if (!$due) {
                            return 0;
                        }
                        $now = now()->format('Y-m-d H:i:s');
                        return \Exceedone\Exment\Services\Storage\StorageBulkWrite::writeKey($storageTable, $eventDbTable, $event->id, 'resent_at', $now, function () use ($eventDbTable, $event, $now) {
                            return \DB::table($eventDbTable)->where('id', $event->id)->update(['value->resent_at' => $now]);
                        });
                    }
                );
                if (!$reserved) {
                    $eventLock->release();
                    admin_toastr(exmtrans('safety.message_resend_throttled', ['minutes' => $throttle]), 'error');
                    return redirect(admin_url('safety_check'));
                }
            }
        } catch (\Throwable $e) {
            $eventLock->release();
            throw $e;
        }

        $this->broadcast($event, true, $eventLock);

        admin_toastr(exmtrans('safety.message_resend_succeeded'));
        return redirect(admin_url('safety_check'));
    }

    /**
     * @param int|string $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function close(Request $request, $id)
    {
        $this->authorizeSystemAdmin();
        if (!$this->isInstalled()) {
            return $this->notInstalledResponse();
        }

        $eventTable = CustomTable::getEloquent(SafetyCheckDefine::TABLE_EVENT);
        $event = $this->findEventOrFail($eventTable, $id);

        // a send finishing meanwhile writes its counts onto the event; saving the copy read above would wipe them
        SafetyCheckSender::updateEvent($event, ['event_status' => SafetyCheckDefine::EVENT_CLOSED]);

        admin_toastr(exmtrans('safety.message_close_succeeded'));
        return redirect(admin_url('safety_check'));
    }

    /**
     * @param int|string $id
     * @return CustomValue
     */
    protected function findEventOrFail(CustomTable $eventTable, $id)
    {
        /** @var CustomValue|null $event */
        $event = $eventTable->getValueQuery()->find($id);
        if (!$event) {
            abort(404);
        }
        return $event;
    }

    /**
     * @param CustomTable $answerTable
     * @param \Illuminate\Support\Collection<int, CustomValue> $events
     * @return array<int|string, int>
     */
    protected function answeredCounts(CustomTable $answerTable, $events): array
    {
        $indexEvent  = CustomColumn::getEloquent('event', $answerTable)->getIndexQueryKey();
        $indexStatus = CustomColumn::getEloquent('answer_status', $answerTable)->getIndexQueryKey();

        $counts = $answerTable->getValueQuery()
            ->whereIn($indexEvent, $events->pluck('id')->map('strval')->all())
            ->where($indexStatus, '<>', SafetyCheckDefine::ANSWER_NOT_ANSWERED)
            ->groupBy($indexEvent)
            ->selectRaw($indexEvent . ' as event_id, count(*) as answered')
            ->pluck('answered', 'event_id');

        $answeredCounts = [];
        foreach ($events as $event) {
            $answeredCounts[$event->id] = (int) $counts->get($event->id, 0);
        }
        return $answeredCounts;
    }
}
