<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Services\MailQueue\FailedMails;
use Exceedone\Exment\Services\MailQueue\QueueStatus;
use Exceedone\Exment\Services\QueueWorker;
use Exceedone\Exment\Services\UserTimezone;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * Failed mails and queue: the mails that could not be sent (the rows "failed" of the mail send
 * log) with "Send again", and the state of the queue (the jobs waiting, the failed jobs with
 * "Retry" and "Forget", the worker). Only system administrators (Auth\Permission, "mail_queue"),
 * only when the feature is used (Features, "mail_queue").
 */
class MailQueueController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('mail_queue.header'), exmtrans('mail_queue.header'), exmtrans('mail_queue.description'), 'fa-envelope');
    }

    /**
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        static::onlyAdministrators();
        $this->AdminContent($content);

        $filters = [
            'from' => FailedMails::date($request->get('from')),
            'to' => FailedMails::date($request->get('to')),
            'template' => is_numeric($request->get('template')) ? strval(intval($request->get('template'))) : null,
        ];
        $page = max(1, intval($request->get('page', 1)));

        $query = FailedMails::query($filters);
        $total = (clone $query)->count();
        $logs = $query->skip(($page - 1) * FailedMails::PER_PAGE)->take(FailedMails::PER_PAGE)->get();
        $contents = FailedMails::contents($logs->pluck('id')->all());

        $users = [];
        $userName = function ($id) use (&$users): string {
            $id = strval($id);
            if ($id === '') {
                return '';
            }
            if (!array_key_exists($id, $users)) {
                $user = getModelName(SystemTableName::USER)::find(intval($id));
                $users[$id] = isset($user) ? strval($user->getLabel()) : $id;
            }
            return $users[$id];
        };

        $templates = getModelName(SystemTableName::MAIL_TEMPLATE)::query()->get()->mapWithKeys(function ($template) {
            return [strval($template->id) => strval($template->getLabel())];
        })->all();

        $rows = [];
        foreach ($logs as $log) {
            $failedContent = $contents->get($log->id);
            $reason = FailedMails::unavailable($failedContent);
            $value = (array)$log->value;
            $rows[] = [
                'id' => $log->id,
                'datetime' => static::local(array_get($value, 'send_datetime')),
                'to' => FailedMails::address(strval(array_get($value, 'mail_to'))),
                'subject' => strval(array_get($value, 'mail_subject')),
                'template' => $templates[strval(array_get($value, 'mail_template'))] ?? '',
                'error' => strval(array_get($value, 'send_error')),
                'tries' => isset($failedContent) ? $failedContent->tries : null,
                'reason' => $reason,
                'reason_text' => is_null($reason) ? null : FailedMails::unavailableText($reason),
                'resent_at' => isset($failedContent, $failedContent->resent_at) ? static::local($failedContent->resent_at) : null,
                'resent_by' => isset($failedContent) ? $userName($failedContent->resent_by) : '',
            ];
        }

        $query = array_filter($filters, function ($value) {
            return !is_null($value);
        });
        $pages = intval(ceil($total / FailedMails::PER_PAGE));

        $content->row(view('exment::mail_queue.index', [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'prevUrl' => $page > 1 ? admin_urls_query('mail_queue', $query + ['page' => $page - 1]) : null,
            'nextUrl' => $page < $pages ? admin_urls_query('mail_queue', $query + ['page' => $page + 1]) : null,
            'filters' => $filters,
            'templates' => $templates,
            'keepDays' => FailedMails::keepDays(),
            'connection' => QueueStatus::connection(),
            'driver' => QueueStatus::driver(),
            'queueUsed' => QueueStatus::used(),
            'pending' => QueueStatus::pending(),
            'failedCount' => QueueStatus::failedCount(),
            'failedJobs' => QueueStatus::failedJobs() ?? [],
            'workerState' => QueueStatus::workerState(),
            'lastHeartbeat' => ($last = QueueStatus::lastHeartbeat()) ? static::local($last) : null,
            'staleMinutes' => QueueWorker::STALE_MINUTES,
            'workerCommand' => 'php artisan queue:work --tries=3 --max-time=3600',
            'local' => function ($value): string {
                return static::local($value);
            },
            'indexUrl' => admin_url('mail_queue'),
            'resendUrl' => admin_urls('mail_queue', 'resend'),
            'retryUrl' => admin_urls('mail_queue', 'failed_jobs', 'retry'),
            'forgetUrl' => admin_urls('mail_queue', 'failed_jobs', 'forget'),
        ]));
        return $content;
    }

    /**
     * Send again one row ("id") or the rows chosen ("ids[]").
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function resend(Request $request)
    {
        static::onlyAdministrators();
        // the button of a row sends its row only, the chosen rows aside
        $ids = !is_nullorempty($request->get('id')) ? [$request->get('id')] : (array)$request->get('ids', []);

        $result = FailedMails::resend($ids, \Exment::getUserId());
        if ($result['resent'] + $result['failed'] === 0) {
            admin_toastr(exmtrans('mail_queue.message.nothing_resent'), 'warning');
        } elseif ($result['failed'] > 0) {
            admin_toastr(exmtrans('mail_queue.message.resend_failed', $result), 'error');
        } else {
            admin_toastr(exmtrans('mail_queue.message.resent', $result));
        }
        return redirect()->back(302, [], admin_url('mail_queue'));
    }

    /**
     * Put a failed job of the queue back (php artisan queue:retry).
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function retryJob(Request $request)
    {
        static::onlyAdministrators();
        if (QueueStatus::retry(strval($request->get('id')))) {
            admin_toastr(exmtrans('mail_queue.message.job_retried'));
        } else {
            admin_toastr(exmtrans('mail_queue.message.job_not_found'), 'error');
        }
        return redirect(admin_url('mail_queue'));
    }

    /**
     * Remove a failed job of the queue (php artisan queue:forget).
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function forgetJob(Request $request)
    {
        static::onlyAdministrators();
        if (QueueStatus::forget(strval($request->get('id')))) {
            admin_toastr(exmtrans('mail_queue.message.job_forgotten'));
        } else {
            admin_toastr(exmtrans('mail_queue.message.job_not_found'), 'error');
        }
        return redirect(admin_url('mail_queue'));
    }

    /**
     * The system administrators only: also on a site where the roles are not used
     * (Auth\Permission lets everyone in then).
     */
    protected static function onlyAdministrators(): void
    {
        $user = \Exment::user();
        if (!isset($user) || !$user->isAdministrator()) {
            abort(403);
        }
    }

    /**
     * A date and time of the site in the time zone of the user.
     *
     * @param mixed $value
     */
    public static function local($value): string
    {
        return strval(UserTimezone::display($value, 'Y-m-d H:i:s') ?? '');
    }
}
