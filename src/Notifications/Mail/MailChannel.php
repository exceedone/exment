<?php

namespace Exceedone\Exment\Notifications\Mail;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Jobs\MailSendJob;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Services\ZipService;
use Illuminate\Notifications\Notification;
use Illuminate\Mail\Message;
use Carbon\Carbon;

class MailChannel
{
    /**
     * The values of the column send_result of the mail send log (ISS00161).
     */
    public const RESULT_SENT = 'sent';
    public const RESULT_FAILED = 'failed';

    /**
     * Send the given notification.
     *
     * @param  mixed  $notifiable
     * @param  \Illuminate\Notifications\Notification  $notification
     * @return void
     */
    public function send($notifiable, Notification $notification)
    {
        /** @var MailSendJob $notification */
        $mailMessage = $notification->toMail($notifiable);
        $this->sendMail($mailMessage);

        $this->saveHistory($mailMessage, self::RESULT_SENT, null, $notification instanceof MailSendJob ? $notification->getSenderUserId() : null);
    }


    /**
     * A connection to the SMTP server idle for this many seconds is checked (NOOP) before the next
     * mail, and opened again when the server closed it.
     */
    public const SMTP_PING_SECONDS = 10;

    /**
     * A queue worker keeps its connection to the SMTP server between the jobs. A server that
     * closes an idle connection (often after 30 seconds) made the next mail fail once ("421 ...
     * timeout") and go out only at the next try. The transport of Symfony checks the connection
     * with a NOOP when the last mail is older than its "ping threshold" (100 seconds by default)
     * and connects again when the check fails: the threshold is made shorter, so an idle
     * connection is checked before it is used. A connection in use (mails one after the other)
     * is not checked: nothing more for a batch of mails.
     */
    public static function checkIdleConnection(): void
    {
        try {
            $mailer = \Mail::mailer();
            $transport = method_exists($mailer, 'getSymfonyTransport') ? $mailer->getSymfonyTransport() : null;
            if ($transport instanceof \Symfony\Component\Mailer\Transport\Smtp\SmtpTransport) {
                $transport->setPingThreshold(static::SMTP_PING_SECONDS);
            }
        } catch (\Throwable $ex) {
            // the mail is sent as before
        }
    }

    /**
     * @param MailMessage $mailMessage
     * @return void
     */
    protected function sendMail(MailMessage $mailMessage)
    {
        // if use archive attachments, after sending, removing file
        $tmpZipPath = null;
        static::checkIdleConnection();

        try {
            \Mail::send([], [], function (Message $message) use ($mailMessage, &$tmpZipPath) {
                $subject = $mailMessage->getSubject();
                $body = $mailMessage->getBody();

                $message
                    ->from($mailMessage->getFrom(), $mailMessage->getFromName())
                    ->to($mailMessage->getTo())
                    ->cc($mailMessage->getCc())
                    ->bcc($mailMessage->getBcc())
                    ->subject($mailMessage->getSubject());

                if ($mailMessage->getBodyType() == 'text/plain') {
                    $message->text($mailMessage->getBody());
                } else {
                    $message->html($mailMessage->getBody());
                    // and the same as text, for a mail program that does not show HTML (ISS02863)
                    $message->text(static::htmlToText(strval($mailMessage->getBody())));
                }

                $this->setAttachments($message, $mailMessage, $tmpZipPath);
            });
        } finally {
            // remove file
            if (isset($tmpZipPath)) {
                \File::delete($tmpZipPath);
            }
        }
    }


    /**
     * @param Message $message
     * @param MailMessage $mailMessage
     * @param string|null $tmpZipPath
     * @return void
     */
    protected function setAttachments(Message $message, MailMessage $mailMessage, &$tmpZipPath)
    {
        if (collect($mailMessage->getAttachments())->count() == 0) {
            return;
        }

        // set password file
        if ($mailMessage->getUsePassword()) {
            list($filepath, $filename) = $this->archiveAttachments($mailMessage);
            $message->attach($filepath, ['as' => $filename]);
            $tmpZipPath = $filepath;
        } else {
            // attach each files
            foreach ($mailMessage->getAttachments() as $attachment) {
                $message->attachData($attachment->getFile(), $attachment->filename, ['as' => $attachment->filename]);
            }
        }
    }


    /**
     * Archive tmp attachment
     *
     * @param MailMessage $mailMessage
     * @return array<int, string> offset 0 : zip path, offset 1 : filename
     */
    protected function archiveAttachments(MailMessage $mailMessage)
    {
        $password = $mailMessage->getPassword();
        $filename = Carbon::now()->format('YmdHis') . '.zip';
        $zippath = getFullpath("tmp/attachments/$filename", Define::DISKNAME_ADMIN_TMP, true);
        $tmpFolderPath = getFullpath("tmp/attachments/" . make_randomstr(10), Define::DISKNAME_ADMIN_TMP, true);

        $files = collect($mailMessage->getAttachments())->map(function ($attachment) {
            return $attachment->path;
        })->toArray();

        ZipService::createPasswordZip($files, $zippath, $tmpFolderPath, $password, Define::DISKNAME_ADMIN);

        return [$zippath, $filename];
    }


    /**
     * Save mail template history
     *
     * @param MailMessage $mailMessage
     * @param string $result RESULT_SENT or RESULT_FAILED (ISS00161)
     * @param string|null $error the short reason of a failure
     * @param string|int|null $senderUserId the user who sent the mail (the user of MailSendJob); null: sent by the system
     * @return \Exceedone\Exment\Model\CustomValue|null the row of the send log
     */
    public function saveHistory(MailMessage $mailMessage, string $result = self::RESULT_SENT, ?string $error = null, $senderUserId = null)
    {
        if (!$mailMessage->isSetHistory()) {
            return null;
        }

        $modelname = getModelName(SystemTableName::MAIL_SEND_LOG);
        $model = new $modelname();

        // set mail info
        $model->setValue([
            'mail_from' => $mailMessage->getFrom(),
            'mail_to' => implode(",", $mailMessage->getTo()),
            'mail_cc' => implode(",", $mailMessage->getCc()),
            'mail_bcc' => implode(",", $mailMessage->getBcc()),
            'mail_subject' => $mailMessage->getSubject(),
            'send_datetime' => Carbon::now()->format('Y-m-d H:i:s'),
        ]);

        $model->setValue(
            'attachments',
            collect($mailMessage->getAttachments())
                ->implode('filename', ',')
        );

        // if security mail, set body
        // the body: unless the log management says the send log keeps no body (ISS02839)
        if ($mailMessage->isSetHistoryBody() && \Exceedone\Exment\Services\LogManagement\LogPrivacy::mailBody()) {
            $model->setValue('mail_body', replaceBrTag($mailMessage->getBody()));
        } else {
            $model->setValue('mail_body', exmtrans('mail_template.disable_body'));
        }

        // set Exment data
        $model->setValue([
            'user' => $mailMessage->getUserId(),
            'mail_template' => $mailMessage->getMailTemplateId(),
        ]);
        // parent_id and parent_type are columns of the table, not custom columns (setValue() drops them).
        // Notify::approvalSendUser() finds the mail sent to the record by them.
        $model->parent_id = $mailMessage->getParentId();
        $model->parent_type = $mailMessage->getParentType();

        // the result, and why it failed (ISS00161)
        $model->setValue('send_result', $result);
        if (!is_nullorempty($error)) {
            $model->setValue('send_error', $error);
        }

        // the user who sent the mail as the created and updated user (#2906): a queue worker has no
        // login user, so ModelBase::setUser() leaves them empty. A mail of the system (no user) stays
        // empty. The column "user" (the user who receives the mail) is not changed.
        if (!is_nullorempty($senderUserId)) {
            $model->created_user_id = $senderUserId;
            $model->updated_user_id = $senderUserId;
        }

        $model->save();

        return $model;
    }

    /**
     * The text of an HTML body: a line per paragraph, line break and list item (numbered for an
     * ordered list), a link as "text (address)".
     */
    public static function htmlToText(string $html): string
    {
        $text = preg_replace_callback('#<ol[^>]*>(.*?)</ol>#is', function ($m) {
            $n = 0;
            $items = preg_replace_callback('#<li[^>]*>#i', function () use (&$n) {
                $n++;
                return "\n" . $n . '. ';
            }, $m[1]);
            return "\n" . ($items ?? $m[1]) . "\n\n";
        }, $html) ?? $html;
        $text = preg_replace('#<li[^>]*>#i', "\n- ", $text) ?? $text;
        $text = preg_replace_callback('#<a\s[^>]*href=(["\x27])(.*?)\1[^>]*>(.*?)</a>#is', function ($m) {
            $label = trim(strip_tags($m[3]));
            $href = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return $label === '' || $label === $href ? $href : $label . ' (' . $href . ')';
        }, $text) ?? $text;
        $text = preg_replace('#<br\s*/?>#i', "\n", $text) ?? $text;
        $text = preg_replace('#</(p|div|h[1-6]|tr|ul|ol|table)>#i', "\n\n", $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
        return trim($text);
    }
}
