<?php

namespace Exceedone\Exment\Services\Notify;

use Exceedone\Exment\Enums\NotifySavedType;
use Exceedone\Exment\Jobs\NotifyUserJob;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\Notify;

/**
 * When the notifications of a saved record are made (ISS02906).
 *
 * A notification to many users made them one by one while the save waited (379 users: about 2
 * seconds). A save now only leaves the notification to be made; the recipients are found and
 * told after it:
 * - queue: by the queue worker (a site with QUEUE_CONNECTION other than sync already needs one
 *   for its mails and bells)
 * - after_response: in the same PHP process after the answer is sent (QUEUE_CONNECTION=sync)
 * - sync: at once, as before (and always for a command: it has no answer to send first, and an
 *   import must not keep every record in memory)
 *
 * EXMENT_NOTIFY_MODE=queue|after_response|sync; not set (auto): queue when the queue is not
 * sync, else after_response in a request and sync in a command.
 */
class NotifyRunner
{
    public const QUEUE = 'queue';
    public const AFTER_RESPONSE = 'after_response';
    public const SYNC = 'sync';

    /** @var array<int, array{0: Notify, 1: CustomValue, 2: array<string, mixed>}> made after the response */
    protected static $waiting = [];

    /** @var array<string, mixed>|null keep(), while notifications are made */
    protected static $kept = null;

    public static function mode(): string
    {
        $mode = strtolower(strval(config('exment.notify_mode', 'auto')));
        if (in_array($mode, [static::QUEUE, static::AFTER_RESPONSE, static::SYNC], true)) {
            return $mode;
        }

        if (strval(config('queue.default')) !== 'sync') {
            return static::QUEUE;
        }
        return app()->runningInConsole() ? static::SYNC : static::AFTER_RESPONSE;
    }

    /**
     * Whether this notification of a saved record is made later. Only what can be made the
     * same later: the record and texts (not the share, whose targets are models of the moment,
     * nor the delete, after which the record may be gone).
     *
     * @param mixed $notifySavedType
     * @param array<string, mixed> $options
     */
    public static function defers($notifySavedType, array $options): bool
    {
        if (static::mode() === static::SYNC) {
            return false;
        }
        $type = NotifySavedType::getEnum($notifySavedType);
        $value = isset($type) ? strval($type->getValue()) : strval($notifySavedType);
        if (!in_array($value, [NotifySavedType::CREATE, NotifySavedType::UPDATE, NotifySavedType::COMMENT, NotifySavedType::ATTACHMENT], true)) {
            return false;
        }
        return !isset($options['targetUserOrgs']);
    }

    /**
     * Make the notification after the response, or by the queue.
     *
     * @param array<string, mixed> $options the options of Notify::notifyUser (texts only)
     */
    public static function later(Notify $notify, CustomValue $custom_value, array $options): void
    {
        $actorId = \Exment::getUserId();

        if (static::mode() === static::QUEUE) {
            dispatch(new NotifyUserJob(
                intval($notify->id),
                strval($custom_value->custom_table->table_name),
                intval($custom_value->id),
                static::texts($options),
                is_null($actorId) ? null : intval($actorId)
            ));
            return;
        }

        // after the response: the same models, the same login user (the guard keeps it). All of the
        // request together: a save of many rows leaves one for each
        static::$waiting[] = [$notify, $custom_value, $options];
        if (count(static::$waiting) === 1) {
            app()->terminating(function () {
                $waiting = static::$waiting;
                static::$waiting = [];
                static::run($waiting);
            });
        }
    }

    /**
     * Make the notification now; a failure is logged (nothing to show it to after the response).
     *
     * @param array<string, mixed> $options
     */
    public static function runNow(Notify $notify, CustomValue $custom_value, array $options): void
    {
        static::run([[$notify, $custom_value, $options]]);
    }

    /**
     * Make the notifications in their order. What is the same for all of them (who may see the table,
     * the template) is read once, and their bells are written together (NotifyNavbarBatch).
     *
     * @param array<int, array{0: Notify, 1: CustomValue, 2: array<string, mixed>}> $waiting
     */
    protected static function run(array $waiting): void
    {
        static::$kept = [];
        NotifyNavbarBatch::start();
        try {
            foreach ($waiting as [$notify, $custom_value, $options]) {
                try {
                    $notify->notifyUser($custom_value, $options);
                } catch (\Throwable $ex) {
                    \Log::error('[Exment] a notification of a saved record failed (notify ' . $notify->id . ', ' . $custom_value->custom_table->table_name . ' ' . $custom_value->id . '): ' . $ex->getMessage(), ['exception' => $ex]);
                }
                // the users told before a failure keep their bells, as before
                NotifyNavbarBatch::writeFull();
            }
        } finally {
            static::$kept = null;
            NotifyNavbarBatch::flush();
        }
    }

    /**
     * A value that is the same for all the notifications made now: made once. Outside of them: made
     * each time.
     *
     * @return mixed
     */
    public static function keep(string $key, \Closure $make)
    {
        if (is_null(static::$kept)) {
            return $make();
        }
        if (!array_key_exists($key, static::$kept)) {
            static::$kept[$key] = $make();
        }
        return static::$kept[$key];
    }

    /**
     * The options that go into the queue: texts only.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    protected static function texts(array $options): array
    {
        $texts = [];
        foreach (['comment', 'attachment'] as $key) {
            if (isset($options[$key])) {
                $texts[$key] = strval($options[$key]);
            }
        }
        $prms = [];
        foreach ((array)($options['prms'] ?? []) as $key => $value) {
            if (is_scalar($value) || is_null($value)) {
                $prms[$key] = $value;
            }
        }
        $texts['prms'] = $prms;
        return $texts;
    }
}
