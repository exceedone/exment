<?php

namespace Exceedone\Exment\Services\Chatwork;

use Exceedone\Exment\Jobs\ChatworkSendJob;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Encryption\EncryptedValue;
use Exceedone\Exment\Services\Encryption\Secrets;
use Exceedone\Exment\Services\Features;
use Illuminate\Support\Str;

/**
 * The notifications to Chatwork (NotifyAction::CHATWORK): a message to a room (its id in the
 * notification), with a mention ([To:id]) of each user notified who has a Chatwork account id
 * (the user column of the system setting).
 *
 * The API token: the one of the notification when it has one, else the one of the site (a
 * system setting). Both are kept encrypted and never shown again nor written to a log. Sent by a
 * job (ChatworkSendJob): tried again when it fails (after the wait Chatwork asks for on 429), and
 * a bell to the user who made the notification when it is not sent at last.
 *
 * Off until a system administrator turns it on (Features::CHATWORK_NOTIFY): the data leaves the
 * site.
 */
class Chatwork
{
    /** The body of a message at most (Chatwork: 65535 characters). */
    public const MAX_BODY = 65535;

    public static function featureEnabled(): bool
    {
        return Features::enabled(Features::CHATWORK_NOTIFY);
    }

    /**
     * The token of a notification as it is kept: encrypted (the keys of the encrypted columns when
     * the site has them, else APP_KEY). One already kept is returned as it is.
     */
    public static function encryptToken(?string $token): ?string
    {
        if (is_nullorempty($token)) {
            return null;
        }
        $token = trim(strval($token));
        if (static::isEncryptedToken($token)) {
            return $token;
        }
        return Secrets::encrypt($token);
    }

    public static function isEncryptedToken(?string $stored): bool
    {
        $stored = strval($stored);
        return EncryptedValue::isEncrypted($stored) || str_starts_with($stored, Secrets::APP_PREFIX);
    }

    /**
     * The token to post with: the notification's (kept encrypted), else the site's. Null: none,
     * or it cannot be read (the key changed).
     */
    public static function tokenOf(?string $storedNotifyToken): ?string
    {
        if (!is_nullorempty($storedNotifyToken)) {
            $stored = strval($storedNotifyToken);
            $plain = static::isEncryptedToken($stored) ? Secrets::decrypt($stored) : $stored;
            return is_nullorempty($plain) ? null : trim(strval($plain));
        }
        $site = trim(strval(System::system_chatwork_api_token()));
        return $site === '' ? null : $site;
    }

    /**
     * A text of a user or of the data, which must not make or end a tag of the notation of
     * Chatwork ([To:..], [info], [/info], [title], [code], [qt]...): a zero width space after
     * each "[" that would begin one. It reads as it was.
     */
    public static function escape(string $text): string
    {
        return preg_replace('/\[(?=\s*\/?\s*[A-Za-z])/u', "[\u{200B}", $text) ?? $text;
    }

    /**
     * The plain text of a body of a template (an HTML one loses its tags).
     */
    public static function plainText(string $body): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $body);
        if ($text !== strip_tags($text)) {
            $text = preg_replace('#<br\s*/?>|</p>|</div>|</li>|</tr>#i', "\n", $text) ?? $text;
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $text = implode("\n", array_map('rtrim', explode("\n", $text)));
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
        return trim($text);
    }

    /**
     * The mentions of the users: the Chatwork account ids (numbers only) and the names.
     *
     * @param iterable<mixed> $mentions [['id' => '123', 'name' => 'Name'], ...]
     * @return array<int, array{id: string, name: string}>
     */
    public static function normalizeMentions(iterable $mentions): array
    {
        $result = [];
        foreach ($mentions as $mention) {
            $id = trim(strval(array_get((array)$mention, 'id')));
            if (!preg_match('/\A[0-9]{1,20}\z/', $id) || isset($result[$id])) {
                continue;
            }
            $result[$id] = ['id' => $id, 'name' => trim(strval(array_get((array)$mention, 'name')))];
        }
        return array_values($result);
    }

    /**
     * The message: the mentions, then the subject and the body in an [info] box, and the link to
     * the data. At most MAX_BODY characters (the body is cut).
     *
     * @param iterable<mixed> $mentions
     */
    public static function message(string $subject, string $body, ?string $url = null, iterable $mentions = []): string
    {
        $lines = [];
        foreach (static::normalizeMentions($mentions) as $mention) {
            $name = static::escape(str_replace(["\r", "\n"], ' ', $mention['name']));
            $lines[] = '[To:' . $mention['id'] . ']' . ($name === '' ? '' : ' ' . exmtrans('notify.chatwork_mention_name', ['name' => $name]));
        }
        $head = empty($lines) ? '' : implode("\n", $lines) . "\n";
        $title = static::escape(trim(str_replace(["\r", "\n"], ' ', $subject)));
        $link = is_nullorempty($url) ? '' : "\n\n" . static::escape(strval($url));
        $open = $head . '[info]' . ($title === '' ? '' : '[title]' . $title . '[/title]');
        $close = $link . '[/info]';

        $text = static::escape(static::plainText($body));
        $room = static::MAX_BODY - mb_strlen($open) - mb_strlen($close);
        if (mb_strlen($text) > $room) {
            $text = mb_substr($text, 0, intval(max(0, $room - 1))) . '…';
        }
        if ($text === '' && $title === '') {
            $text = '-';
        }
        return $open . $text . $close;
    }

    /**
     * Send by a job. Nothing while the feature is off, without a room or a token.
     *
     * @param string|null $storedToken the token of the notification as it is kept (encrypted), or null
     */
    public static function send(string $roomId, string $body, ?string $storedToken, ?Notify $notify = null): ?ChatworkSendJob
    {
        $roomId = trim($roomId);
        if (!static::featureEnabled() || $roomId === '') {
            return null;
        }
        if (static::tokenOf($storedToken) === null) {
            \Log::warning('[Exment] a Chatwork message was not sent (notify ' . strval($notify->id ?? '') . '): no API token.');
            return null;
        }
        // the token is carried encrypted (a queue keeps its jobs)
        $job = new ChatworkSendJob($roomId, $body, static::encryptToken($storedToken), isset($notify) ? intval($notify->id) : null);
        dispatch($job);
        return $job;
    }

    /**
     * Not sent at last: logged, and a bell to the user who made the notification (the system
     * administrators when that user is not known). The room is told, not the token.
     */
    public static function failed(?int $notifyId, string $roomId, string $error): void
    {
        \Log::warning('[Exment] a Chatwork message was not sent (notify ' . $notifyId . ', room ' . $roomId . '): ' . $error);

        $notify = isset($notifyId) ? Notify::find($notifyId) : null;
        $userIds = [];
        if (isset($notify) && !is_nullorempty($notify->created_user_id)) {
            $userIds[] = intval($notify->created_user_id);
        }
        if (empty($userIds)) {
            $userIds = array_map(fn ($id) => intval($id), (array)(System::system_admin_users() ?? []));
        }
        foreach (array_unique($userIds) as $userId) {
            try {
                $bell = new NotifyNavbar();
                $bell->notify_id = $notifyId ?? 0;
                $bell->target_user_id = $userId;
                $bell->notify_subject = Str::limit(exmtrans('notify.chatwork_failed_subject', $notify->notify_view_name ?? ''), 190);
                $bell->notify_body = Str::limit(exmtrans('notify.chatwork_failed_body', $roomId, $error), 1990);
                $bell->save();
            } catch (\Throwable $ex) {
                \Log::error('[Exment] the bell of a Chatwork message not sent was not saved: ' . $ex->getMessage());
            }
        }
    }
}
