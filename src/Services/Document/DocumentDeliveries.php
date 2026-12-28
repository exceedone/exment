<?php

namespace Exceedone\Exment\Services\Document;

use Carbon\Carbon;
use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\DocumentDelivery;
use Exceedone\Exment\Model\DocumentIssue;
use Exceedone\Exment\Model\DocumentLayout;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Notifications\MailSender;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Storage\ValueKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Sending an issued document by mail (ISS02990, S5), as the receivers of Misoca know it:
 * - the mail: "<company> より<title>が届いています", a button "<title>を開く" and a summary
 *   (to, from, the fields and the total of the document); no PDF in it
 * - the link opens a page with the document (A4) and its download; no sign-in, so the key of the
 *   link cannot be guessed (40 hex characters, kept as its SHA-256 only), it ends (30 days by
 *   default) and can be revoked; an opening is written when the page is shown in a browser (the
 *   page tells it: a scanner of mails that fetches the link is not counted), a download when it
 *   is pressed
 * - the summary is the one kept when the document was issued (DocumentIssue::summary): the mail,
 *   the page and the PDF agree; at most MAX_CC addresses in CC
 * - the PDF given is the one issued (document_issues, its SHA-256 checked), never made again
 * The feature document_delivery (off by default; with document_layout). Only a user who may change
 * the record sends it (as one who issues it).
 */
class DocumentDeliveries
{
    public const FEATURE = 'document_delivery';

    public const EVENTS_TABLE = 'document_delivery_events';

    /** the days a link may be used, by default */
    public const DAYS = 30;

    public const MAX_DAYS = 365;

    /** the CC of one sending at most: not a way to mail many */
    public const MAX_CC = 10;

    public static function enabled(): bool
    {
        return Features::enabled(static::FEATURE) && DocumentLayouts::enabled();
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** the path of the pages of the links: /{prefix}/{token} */
    public static function basePath(): string
    {
        return trim(strval(config('exment.document_receive_path', 'receive')), '/');
    }

    public static function url(string $token): string
    {
        return url()->to(url_join(static::basePath(), $token));
    }

    /**
     * Send an issued document.
     *
     * @param array<int, string> $cc
     * @return array{0: DocumentDelivery, 1: string} the delivery and the key of its link (for the mail only)
     * @throws DocumentRenderException
     * @throws \InvalidArgumentException a mail address that is not one
     */
    public static function send(DocumentIssue $issue, string $toEmail, ?string $toName = null, array $cc = [], ?string $subject = null, int $days = self::DAYS, bool $mail = true): array
    {
        if (!static::enabled()) {
            throw new DocumentRenderException('delivery_off');
        }
        [$layout, $value] = static::sourceOf($issue);
        if (!DocumentIssues::mayIssue($value)) {
            throw new DocumentRenderException('denied_issue');
        }
        $toEmail = trim($toEmail);
        $cc = array_values(array_unique(array_filter(array_map('trim', $cc), fn ($address) => $address !== '')));
        if (count($cc) > static::MAX_CC) {
            throw new \InvalidArgumentException(strval(exmtrans('document_delivery.too_many_cc', ['max' => static::MAX_CC])));
        }
        foreach (array_merge([$toEmail], $cc) as $address) {
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                throw new \InvalidArgumentException(strval(exmtrans('document_delivery.bad_email', ['email' => $address])));
            }
        }
        if (static::issuedFile($issue) === null) {
            throw new DocumentRenderException('not_found');
        }
        // the summary kept when the document was issued: the mail and the page show what the PDF
        // shows, even when the record was changed after (a document issued before it was kept: issue it again)
        $summary = is_array($issue->summary) ? $issue->summary : null;
        if (!isset($summary)) {
            throw new DocumentRenderException('issue_again');
        }
        $toName = isset($toName) && trim($toName) !== '' ? mb_substr(trim($toName), 0, 256) : strval($summary['addressee'] ?? '');
        $title = strval($summary['title'] ?? '') !== '' ? strval($summary['title']) : strval($issue->file_name);
        $subject = isset($subject) && trim($subject) !== ''
            ? trim($subject)
            : strval(exmtrans('document_delivery.mail_subject_default', ['issuer' => strval($summary['issuer'] ?? ''), 'title' => $title]));

        $token = bin2hex(random_bytes(20));
        $userId = \Exment::getUserId();
        /** @var DocumentDelivery $delivery */
        $delivery = DocumentDelivery::query()->create([
            'document_issue_id' => $issue->id,
            'token_hash' => static::hash($token),
            'to_email' => mb_substr($toEmail, 0, 256),
            'to_name' => $toName !== '' ? $toName : null,
            'cc' => $cc,
            'subject' => mb_substr($subject, 0, 512),
            'summary' => $summary,
            'expires_at' => Carbon::now()->addDays(max(1, min(static::MAX_DAYS, $days)))->endOfDay(),
            'sent_user_id' => is_numeric($userId) ? intval($userId) : null,
        ]);
        if ($mail) {
            static::mail($delivery, $token, $value);
        }
        return [$delivery, $token];
    }

    /**
     * The mail of a delivery: the template document_delivery (made the first time), its words
     * replaced. The key of the link is not kept in the history of the mails.
     */
    public static function mail(DocumentDelivery $delivery, string $token, ?CustomValue $value = null): void
    {
        static::ensureMailTemplate();
        $html = !isMatchString(System::system_mail_body_type(), \Exceedone\Exment\Enums\MailBodyType::PLAIN);
        $sender = MailSender::make(MailKeyName::DOCUMENT_DELIVERY, $delivery->to_email)
            ->subject($delivery->subject)
            ->prms($html ? static::htmlParameters(static::mailParameters($delivery, $token, true)) : static::mailParameters($delivery, $token, false))
            // the link is a key: not kept in the history of the mails
            ->disableHistoryBody();
        if (count((array)$delivery->cc) > 0) {
            $sender->cc((array)$delivery->cc);
        }
        $sender->send();
    }

    /** The honorifics a name may end with (the addressee of the document has one: 御中, 様). */
    public const HONORIFICS = ['御中', '様', 'さま', '殿', '各位', '先生', '님', '귀하'];

    /**
     * The name the mail is addressed to, with one honorific: the one of the document (「株式会社
     * サンプル 御中」 as the document shows it), else the one of the language of the mail (様 in
     * Japanese, 님 in Korean; the other languages greet with "Dear ..." and add none).
     */
    public static function addressee(string $name, ?string $locale = null): string
    {
        $name = trim($name);
        if ($name === '') {
            return '';
        }
        foreach (static::HONORIFICS as $honorific) {
            if (str_ends_with($name, $honorific)) {
                return $name;
            }
        }
        $locale = $locale ?? strval(app()->getLocale());
        $honorific = ['ja' => ' 様', 'ko' => ' 님'][$locale] ?? '';
        return $name . $honorific;
    }

    /**
     * The words put into the mail. In an HTML mail every value is escaped (a record may hold "<"
     * or "&"); the name of the sender (a header, not HTML) is given as it is.
     *
     * @return array<string, string>
     */
    public static function mailParameters(DocumentDelivery $delivery, string $token, bool $html): array
    {
        $summary = (array)($delivery->summary ?? []);
        $title = strval($summary['title'] ?? '');
        $issuer = strval($summary['issuer'] ?? '');
        $url = static::url($token);
        $open = strval(exmtrans('document_delivery.open', ['title' => $title]));
        $text = fn (string $value) => $html ? esc_html($value) : $value;
        return [
            'document_to' => $text(static::addressee(strval($delivery->to_name ?? ''))),
            'document_from' => $text($issuer),
            'document_from_name' => $issuer,
            'document_title' => $text($title),
            'document_url' => $text($url),
            'document_button' => $html
                ? '<a href="' . esc_html($url) . '" style="display:inline-block;padding:10px 24px;background:#3c8dbc;color:#ffffff;text-decoration:none;border-radius:4px;">' . esc_html($open) . '</a>'
                : $open . "\n" . $url,
            'document_summary' => static::summaryText($delivery, $html),
            'document_expires' => $text($delivery->expires_at->format('Y-m-d')),
        ];
    }

    /**
     * The parameters of an HTML mail (mailParameters()) marked as HTML: they are escaped already.
     *
     * @param array<string, string> $prms
     * @return array<string, string|\Illuminate\Support\HtmlString>
     */
    protected static function htmlParameters(array $prms): array
    {
        foreach ($prms as $key => $value) {
            // the name of the sender of the mail is a text
            if ($key !== 'document_from_name') {
                $prms[$key] = new \Illuminate\Support\HtmlString($value);
            }
        }
        return $prms;
    }

    /**
     * The summary of a delivery for the mail: a table (HTML) or lines (text), every value escaped.
     */
    public static function summaryText(DocumentDelivery $delivery, bool $html): string
    {
        $rows = static::summaryRows($delivery);
        if ($html) {
            $out = '<table style="border-collapse:collapse;">';
            foreach ($rows as $row) {
                $out .= '<tr><th style="text-align:left;padding:4px 12px 4px 0;border-bottom:1px solid #dddddd;font-weight:normal;color:#555555;">' . esc_html($row['label'])
                    . '</th><td style="padding:4px 0;border-bottom:1px solid #dddddd;">' . esc_html($row['value']) . '</td></tr>';
            }
            return $out . '</table>';
        }
        return implode("\n", array_map(fn ($row) => $row['label'] . '：' . $row['value'], $rows));
    }

    /**
     * The rows of the summary: to, from, then the rows of the document.
     *
     * @return array<int, array{label: string, value: string}>
     */
    public static function summaryRows(DocumentDelivery $delivery): array
    {
        $summary = (array)($delivery->summary ?? []);
        $rows = [];
        if (strval($summary['addressee'] ?? '') !== '') {
            $rows[] = ['label' => strval(exmtrans('document_delivery.to')), 'value' => strval($summary['addressee'])];
        }
        if (strval($summary['issuer'] ?? '') !== '') {
            $rows[] = ['label' => strval(exmtrans('document_delivery.from')), 'value' => strval($summary['issuer'])];
        }
        foreach ((array)($summary['rows'] ?? []) as $row) {
            if (is_array($row) && strval($row['label'] ?? '') !== '') {
                $rows[] = ['label' => strval($row['label']), 'value' => strval($row['value'] ?? '')];
            }
        }
        return $rows;
    }

    public static function ensureMailTemplate(): void
    {
        $model = getModelName(SystemTableName::MAIL_TEMPLATE);
        if ($model::withoutGlobalScopes()->where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), MailKeyName::DOCUMENT_DELIVERY)->exists()) {
            return;
        }
        CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE)->getValueModel()->setValue([
            'mail_key_name' => MailKeyName::DOCUMENT_DELIVERY,
            'mail_view_name' => exmtrans('document_delivery.mail_view_name'),
            'mail_template_type' => 'body',
            'mail_subject' => exmtrans('document_delivery.mail_subject'),
            'mail_body' => exmtrans('document_delivery.mail_body'),
            'mail_from_view_name' => '${document_from_name}',
        ])->save();
    }

    /**
     * The delivery of a key that can still be used, or null (a key not of the form, not known,
     * ended, revoked, the feature off).
     */
    public static function resolve(string $token): ?DocumentDelivery
    {
        if (!static::enabled() || preg_match('/^[0-9a-f]{40}$/', $token) !== 1) {
            return null;
        }
        /** @var DocumentDelivery|null $delivery */
        $delivery = DocumentDelivery::query()->where('token_hash', static::hash($token))->first();
        return isset($delivery) && $delivery->usable() ? $delivery : null;
    }

    /**
     * The PDF issued, when it is still the one issued (its SHA-256): the content, or null.
     */
    public static function issuedPdf(DocumentDelivery $delivery): ?string
    {
        $issue = $delivery->issue();
        $file = isset($issue) ? static::issuedFile($issue) : null;
        if (!isset($issue, $file)) {
            return null;
        }
        $content = Storage::disk(config('admin.upload.disk'))->get($file->path);
        if (!is_string($content) || !hash_equals($issue->sha256, hash('sha256', $content))) {
            return null;
        }
        return $content;
    }

    protected static function issuedFile(DocumentIssue $issue): ?ExmentFile
    {
        $file = $issue->file();
        if (!$file instanceof ExmentFile || !Storage::disk(config('admin.upload.disk'))->exists($file->path)) {
            return null;
        }
        return $file;
    }

    /**
     * Write an opening or a download (when, from where; the address as the log setting says).
     */
    public static function record(DocumentDelivery $delivery, string $event): void
    {
        $now = Carbon::now();
        $request = app()->runningInConsole() ? null : request();
        DB::transaction(function () use ($delivery, $event, $now, $request) {
            if ($event === 'download') {
                $delivery->download_count = intval($delivery->download_count) + 1;
                $delivery->first_downloaded_at = $delivery->first_downloaded_at ?? $now;
            } else {
                $delivery->open_count = intval($delivery->open_count) + 1;
                $delivery->first_opened_at = $delivery->first_opened_at ?? $now;
                $delivery->last_opened_at = $now;
            }
            $delivery->save();
            DB::table(static::EVENTS_TABLE)->insert([
                'document_delivery_id' => $delivery->id,
                'event' => $event === 'download' ? 'download' : 'open',
                'ip' => isset($request) ? mb_substr(strval(\Exceedone\Exment\Services\LogManagement\LogPrivacy::ip($request->ip())), 0, 45) : null,
                'user_agent' => isset($request) ? mb_substr(strval($request->userAgent()), 0, 255) : null,
                'created_at' => $now,
            ]);
        });
    }

    /**
     * Stop a link now (a user who may change the record).
     */
    public static function revoke(DocumentDelivery $delivery): void
    {
        if (isset($delivery->revoked_at)) {
            return;
        }
        $userId = \Exment::getUserId();
        $delivery->revoked_at = Carbon::now();
        $delivery->revoked_user_id = is_numeric($userId) ? intval($userId) : null;
        $delivery->save();
    }

    /**
     * The deliveries of the documents issued from a record, the newest first.
     *
     * @return \Illuminate\Support\Collection<int, DocumentDelivery>
     */
    public static function ofValue(CustomValue $value)
    {
        $issues = DocumentIssues::ofValue($value)->pluck('id')->all();
        return DocumentDelivery::query()->whereIn('document_issue_id', $issues)->orderByDesc('id')->get();
    }

    /**
     * The layout and the record of an issued document.
     *
     * @return array{0: DocumentLayout, 1: CustomValue}
     * @throws DocumentRenderException
     */
    public static function sourceOf(DocumentIssue $issue): array
    {
        /** @var DocumentLayout|null $layout */
        $layout = DocumentLayout::query()->find($issue->document_layout_id);
        $table = CustomTable::getEloquent($issue->custom_table_id);
        $value = isset($table) ? $table->getValueModel($issue->custom_value_id) : null;
        if (!isset($layout) || !$value instanceof CustomValue) {
            throw new DocumentRenderException('not_found');
        }
        return [$layout, $value];
    }
}
