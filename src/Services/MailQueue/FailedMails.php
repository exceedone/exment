<?php

namespace Exceedone\Exment\Services\MailQueue;

use Carbon\Carbon;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Jobs\MailSendJob;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\MailFailedContent;
use Exceedone\Exment\Notifications\Mail\MailChannel;
use Exceedone\Exment\Notifications\Mail\MailHistory;
use Exceedone\Exment\Notifications\Mail\MailInfo;
use Exceedone\Exment\Notifications\Mail\MailMessage;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\LogManagement\LogPrivacy;
use Exceedone\Exment\Services\Storage\ValueKey;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

/**
 * The mails that could not be sent (the rows "failed" of the mail send log), and sending them
 * again from the page "Failed mails and queue".
 *
 * - While the feature is used, the last failure of a mail also keeps the mail itself (from, to,
 *   subject, body, the files attached), encrypted with the key of the application, so that it can
 *   be sent again as it was. Not kept: the body of a mail the send log does not keep (a code of the
 *   2-step verification, a password reset, or the log setting "no body"), and a mail with its files
 *   in a zip with a password (the password went in another mail).
 * - The mail is kept for keepDays() days (config exment.mail_queue.keep_days), and no more once it
 *   is sent again. The rows themselves are removed after a year.
 * - Sending again queues the same mail again (as the first time): it is logged again, as sent or as
 *   failed. The row keeps who sent it again and when.
 */
class FailedMails
{
    public const FEATURE = 'mail_queue';

    /** No mail kept for this row (it failed before the feature was used, or on another version). */
    public const REASON_NOT_KEPT = 'not_kept';
    /** The send log keeps no body for this mail. */
    public const REASON_NO_BODY = 'no_body';
    /** The files were in a zip with a password. */
    public const REASON_PASSWORD = 'password';
    /** Kept for keepDays() days only. */
    public const REASON_EXPIRED = 'expired';
    /** Encrypted with another key (APP_KEY changed). */
    public const REASON_UNREADABLE = 'unreadable';
    /** A file attached is no longer there. */
    public const REASON_ATTACHMENT = 'attachment_missing';
    /** Sent again already. */
    public const REASON_RESENT = 'resent';
    /** the mail could not be encrypted (the service of the keys of the columns not reached): kept without its body (ISS00152) */
    public const REASON_NO_KEY = 'no_key';

    public const PER_PAGE = 50;

    /** The most rows sent again at once. */
    public const MAX_RESEND = 100;

    public static function keepDays(): int
    {
        return max(1, intval(config('exment.mail_queue.keep_days', 30)));
    }

    /**
     * Keep the mail of a row "failed" of the send log (MailSendJob::failed).
     */
    public static function keep(?CustomValue $log, MailMessage $mailMessage, int $tries): void
    {
        if (!isset($log) || !Features::enabled(static::FEATURE)) {
            return;
        }

        $reason = null;
        $content = null;
        if (!$mailMessage->isSetHistoryBody() || !LogPrivacy::mailBody()) {
            $reason = static::REASON_NO_BODY;
        } elseif ($mailMessage->getUsePassword() && count($mailMessage->getAttachments()) > 0) {
            $reason = static::REASON_PASSWORD;
        } else {
            // with the keys of the columns when the site has them (ISS00152). Not encrypted (their
            // service not reached): the record is kept all the same, without the mail
            try {
                $content = \Exceedone\Exment\Services\Encryption\Secrets::encrypt(strval(json_encode(static::payload($mailMessage))));
            } catch (\RuntimeException $e) {
                $reason = static::REASON_NO_KEY;
            }
        }

        MailFailedContent::query()->create([
            'mail_send_log_id' => $log->id,
            'content' => $content,
            'reason' => $reason,
            'tries' => max(1, $tries),
        ]);

        static::prune();
    }

    /**
     * The mail as it is kept.
     *
     * @return array<string, mixed>
     */
    public static function payload(MailMessage $mailMessage): array
    {
        return [
            'from' => $mailMessage->getFrom(),
            'from_name' => $mailMessage->getFromName(),
            'to' => array_values($mailMessage->getTo()),
            'cc' => array_values($mailMessage->getCc()),
            'bcc' => array_values($mailMessage->getBcc()),
            'subject' => $mailMessage->getSubject(),
            'body' => $mailMessage->getBody(),
            'body_type' => $mailMessage->getBodyType(),
            'attachments' => collect($mailMessage->getAttachments())->map(function ($attachment) {
                return ['path' => $attachment->path, 'filename' => $attachment->filename];
            })->values()->all(),
            'user' => $mailMessage->getUserId(),
            'mail_template' => $mailMessage->getMailTemplateId(),
            'parent_id' => $mailMessage->getParentId(),
            'parent_type' => $mailMessage->getParentType(),
        ];
    }

    /**
     * The mails kept longer than keepDays() are removed (the row stays, with its tries).
     */
    public static function prune(?Carbon $now = null): int
    {
        $now = $now ?? Carbon::now();
        // the rows themselves (the tries, who sent it again) after a year
        MailFailedContent::query()
            ->where('created_at', '<', $now->copy()->subYear())
            ->delete();

        return MailFailedContent::query()
            ->whereNotNull('content')
            ->where('created_at', '<', $now->copy()->subDays(static::keepDays()))
            ->update(['content' => null, 'reason' => static::REASON_EXPIRED]);
    }

    /**
     * The rows "failed" of the send log, the newest first.
     *
     * @param array{from?: string|null, to?: string|null, template?: string|int|null} $filters
     * @return \Illuminate\Database\Eloquent\Builder<CustomValue>
     */
    public static function query(array $filters = [])
    {
        $query = getModelName(SystemTableName::MAIL_SEND_LOG)::query()
            ->where(ValueKey::of(SystemTableName::MAIL_SEND_LOG, 'send_result'), MailChannel::RESULT_FAILED);

        $from = static::date($filters['from'] ?? null);
        if (isset($from)) {
            $query->where(ValueKey::of(SystemTableName::MAIL_SEND_LOG, 'send_datetime'), '>=', $from . ' 00:00:00');
        }
        $to = static::date($filters['to'] ?? null);
        if (isset($to)) {
            $query->where(ValueKey::of(SystemTableName::MAIL_SEND_LOG, 'send_datetime'), '<=', $to . ' 23:59:59');
        }
        $template = $filters['template'] ?? null;
        if (!is_nullorempty($template) && is_numeric($template)) {
            $query->where(ValueKey::of(SystemTableName::MAIL_SEND_LOG, 'mail_template'), strval(intval($template)));
        }

        return $query->orderByDesc('id');
    }

    /**
     * A date of a filter (Y-m-d), or null.
     *
     * @param mixed $value
     */
    public static function date($value): ?string
    {
        if (!is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) !== 1) {
            return null;
        }
        try {
            $date = Carbon::createFromFormat('Y-m-d', $value);
            // a day that is not one (2020-13-45) is no filter, not another day
            return $date && $date->format('Y-m-d') === $value ? $value : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The kept mail of each row of the send log (the last one).
     *
     * @param array<int, int|string> $logIds
     * @return \Illuminate\Support\Collection<int, MailFailedContent> by the id of the row of the send log
     */
    public static function contents(array $logIds)
    {
        if (count($logIds) === 0) {
            return collect();
        }
        return MailFailedContent::query()
            ->whereIn('mail_send_log_id', $logIds)
            ->orderBy('id')
            ->get()
            ->keyBy('mail_send_log_id');
    }

    /**
     * Kept longer than keepDays() (from its created_at), as prune() sees it.
     */
    public static function expired(MailFailedContent $content, ?Carbon $now = null): bool
    {
        if (!isset($content->created_at)) {
            return false;
        }
        $now = $now ?? Carbon::now();
        return $content->created_at->lt($now->copy()->subDays(static::keepDays()));
    }

    /**
     * Why the row cannot be sent again (REASON_*), or null when it can.
     */
    public static function unavailable(?MailFailedContent $content): ?string
    {
        if (!isset($content)) {
            return static::REASON_NOT_KEPT;
        }
        if (isset($content->resent_at)) {
            return static::REASON_RESENT;
        }
        if (!is_nullorempty($content->reason)) {
            return strval($content->reason);
        }
        // past keepDays(): not sent again, also before the nightly prune removed the mail
        if (static::expired($content)) {
            return static::REASON_EXPIRED;
        }
        $mail = $content->mail();
        if (!isset($mail)) {
            return is_nullorempty($content->content) ? static::REASON_NOT_KEPT : static::REASON_UNREADABLE;
        }
        foreach ((array)($mail['attachments'] ?? []) as $attachment) {
            $path = is_array($attachment) ? strval($attachment['path'] ?? '') : '';
            if ($path === '' || !\Storage::disk(Define::DISKNAME_ADMIN)->exists($path)) {
                return static::REASON_ATTACHMENT;
            }
        }
        return null;
    }

    public static function unavailableText(string $reason): string
    {
        return strval(exmtrans('mail_queue.unavailable.' . $reason, ['days' => static::keepDays()]));
    }

    /**
     * An address list as the page shows it: masked as in the logs, unless the logs keep the input.
     */
    public static function address(?string $text): string
    {
        $text = strval($text);
        return LogPrivacy::storeInput() ? $text : LogPrivacy::maskText($text);
    }

    /**
     * The job of the kept mail, as the first time (MailSender): the user who sends it again is the
     * one told when it fails again.
     *
     * @param array<string, mixed> $mail
     * @param string|int|null $userId
     */
    public static function makeJob(array $mail, $userId): MailSendJob
    {
        $mailInfo = (new MailInfo())
            ->setFrom($mail['from'] ?? null)
            ->setFromName($mail['from_name'] ?? null)
            ->setTo((array)($mail['to'] ?? []))
            ->setCc((array)($mail['cc'] ?? []))
            ->setBcc((array)($mail['bcc'] ?? []))
            ->setSubject($mail['subject'] ?? null)
            ->setBody($mail['body'] ?? null)
            ->setBodyType($mail['body_type'] ?? 'text/plain');
        $attachments = array_values(array_filter((array)($mail['attachments'] ?? []), 'is_array'));
        if (count($attachments) > 0) {
            $mailInfo->setAttachments($attachments);
        }

        $mailHistory = (new MailHistory())
            ->setUser(isset($mail['user']) ? strval($mail['user']) : null)
            ->setMailTemplate(isset($mail['mail_template']) ? strval($mail['mail_template']) : null)
            ->setParent($mail['parent_id'] ?? null, $mail['parent_type'] ?? null);

        return (new MailSendJob($userId))
            ->setMailInfo($mailInfo)
            ->setMailHistory($mailHistory);
    }

    /**
     * Send the rows of the send log again.
     *
     * @param array<int, mixed> $logIds
     * @param string|int|null $userId who sends them again
     * @return array{resent: int, skipped: int, failed: int}
     */
    public static function resend(array $logIds, $userId): array
    {
        $ids = collect($logIds)->filter(function ($id) {
            return is_numeric($id);
        })->map(function ($id) {
            return intval($id);
        })->unique()->take(static::MAX_RESEND)->values()->all();

        $result = ['resent' => 0, 'skipped' => 0, 'failed' => 0];
        if (count($ids) === 0) {
            return $result;
        }

        // only the rows "failed"
        $failedIds = getModelName(SystemTableName::MAIL_SEND_LOG)::query()
            ->whereIn('id', $ids)
            ->where(ValueKey::of(SystemTableName::MAIL_SEND_LOG, 'send_result'), MailChannel::RESULT_FAILED)
            ->pluck('id')
            ->map(function ($id) {
                return intval($id);
            })->all();
        $contents = static::contents($failedIds);

        foreach ($ids as $id) {
            /** @var MailFailedContent|null $content */
            $content = in_array($id, $failedIds, true) ? $contents->get($id) : null;
            if (!isset($content) || !is_null(static::unavailable($content))) {
                $result['skipped']++;
                continue;
            }
            $mail = $content->mail();
            if (!isset($mail)) {
                $result['skipped']++;
                continue;
            }

            // marked first: a second click does not send it twice
            $kept = $content->content;
            $content->forceFill([
                'content' => null,
                'reason' => static::REASON_RESENT,
                'resent_at' => Carbon::now(),
                'resent_by' => is_null($userId) ? null : strval($userId),
            ])->save();

            try {
                Notification::send(new AnonymousNotifiable(), static::makeJob($mail, $userId));
                $result['resent']++;
            } catch (\Throwable $e) {
                \Log::warning('[Exment] a mail sent again failed: ' . MailSendJob::errorReason($e));
                $result['failed']++;
                // not queued (the queue could not be written): the mail stays to be sent again.
                // Sent at once (sync): the job logged the failure, a new row "failed" with the mail
                if (QueueStatus::used()) {
                    $content->forceFill(['content' => $kept, 'reason' => null, 'resent_at' => null, 'resent_by' => null])->save();
                }
            }
        }

        return $result;
    }
}
