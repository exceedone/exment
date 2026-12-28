<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\MailBodyType;
use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Enums\NotifyAction;
use Exceedone\Exment\Enums\NotifyTrigger;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\PublicForm;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\WorkflowStatus;
use Exceedone\Exment\Model\WorkflowValue;
use Exceedone\Exment\Notifications\MailSender;
use Exceedone\Exment\Notifications\Mail\MailChannel;
use Exceedone\Exment\Services\NotifyService;
use Exceedone\Exment\Services\ReplaceFormat\ReplaceValue;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\HtmlString;

/**
 * The values in the body of an HTML mail are text: a value does not make tags. The template stays as
 * it is, and so do the subject, a text mail and the messages of the other actions.
 */
class MailBodyValuesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST;
    protected const BAD = '<b>A & B</b> "x" \'y\' <img src="http://example.invalid/a.png">';
    protected const BAD_ESCAPED = '&lt;b&gt;A &amp; B&lt;/b&gt; &quot;x&quot; &#039;y&#039; &lt;img src=&quot;http://example.invalid/a.png&quot;&gt;';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        Notification::fake();
        System::system_mail_body_type(MailBodyType::HTML);
    }

    protected function tearDown(): void
    {
        System::clearCache();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $value
     */
    protected function record(array $value, string $table = self::TABLE): CustomValue
    {
        $record = CustomTable::getEloquent($table)->getValueModel();
        $record->setValue($value);
        $record->saved_notify(false);
        $record->save();
        return $record->refresh();
    }

    /**
     * @param array<string, mixed> $params
     */
    protected function mail(string $body, ?CustomValue $record = null, array $params = []): MailSender
    {
        $sender = NotifyService::notifyMail(array_merge([
            'subject' => 'S', 'body' => $body, 'to' => 'foobar@example.com', 'custom_value' => $record,
        ], $params));
        $this->assertInstanceOf(MailSender::class, $sender);
        return $sender;
    }

    /** a column becomes an editor column, for the tables that have none */
    protected function makeEditor(string $table, string $column = 'text'): void
    {
        CustomColumn::where('custom_table_id', CustomTable::getEloquent($table)->id)->where('column_name', $column)->update(['column_type' => ColumnType::EDITOR]);
        System::clearCache();
        System::clearRequestSession();
    }

    public function testATextValueMakesNoTags(): void
    {
        $record = $this->record(['text' => static::BAD, 'textarea' => "<i>1</i>\r\n2 &amp; 3", 'url' => 'https://example.com/?a=1&b=2']);
        $mail = $this->mail("<p style=\"color:red\">\${value:text}</p>\n<div>\${value:textarea}</div><a href=\"\${value:url}\">x &amp; y</a>", $record, ['subject' => '${value:text}']);
        $this->assertSame(
            '<p style="color:red">' . static::BAD_ESCAPED . '</p><br/><div>&lt;i&gt;1&lt;/i&gt;<br/>2 &amp;amp; 3</div><a href="https://example.com/?a=1&amp;b=2">x &amp; y</a>',
            $mail->getBody()
        );
        // the subject is text
        $this->assertSame(static::BAD, $mail->getSubject());
        $this->assertStringNotContainsString('&amp;amp;', $this->mail('${value:text}', $record)->getBody());
        // what the text part of the mail has is the value again
        $channel = new \ReflectionClass(MailChannel::class);
        if ($channel->hasMethod('htmlToText')) {
            $this->assertSame(static::BAD, $channel->getMethod('htmlToText')->invoke(null, $this->mail('${value:text}', $record)->getBody()));
        }
    }

    public function testTheOtherWordsOfARecord(): void
    {
        $child_table = TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE;
        $parent_table = TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE;
        $parent = $this->record(['text' => static::BAD], $parent_table);
        $child = CustomTable::getEloquent($child_table)->getValueModel();
        $child->setValue(['text' => static::BAD]);
        $child->parent_id = $parent->id;
        $child->parent_type = $parent_table;
        $child->save();
        $child->refresh();
        $edit = $this->record(['text' => static::BAD], TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL);
        $record = $this->record(['text' => 'a', 'select_table' => $edit->id]);

        $this->assertSame('<b>' . static::BAD_ESCAPED . '</b>', $this->mail('<b>${parent:text}</b>', $child)->getBody());
        $this->assertSame('<b>' . static::BAD_ESCAPED . '</b>', $this->mail('<b>${child:' . $child_table . ':text:0}</b>', $parent)->getBody());
        $this->assertSame('<b>' . static::BAD_ESCAPED . '</b>', $this->mail('<b>${select_table:select_table.text}</b>', $record)->getBody());
        $this->assertSame('<b>' . static::BAD_ESCAPED . '</b>', $this->mail('<b>${value:select_table:text}</b>', $record)->getBody());
        foreach (['${value:select_table}' => $record, '${value}' => $parent, '${parent}' => $child] as $word => $target) {
            $body = $this->mail($word, $target)->getBody();
            $this->assertStringNotContainsString('<', $body, $word);
        }
        // the label of a record
        $label = $this->record(['text' => static::BAD]);
        $this->assertStringContainsString(static::BAD_ESCAPED, $this->mail('${value}', $label)->getBody());
        // several values
        $many = $this->record(['text' => 'a', 'select_table_multiple' => [$edit->id, $edit->id + 0]]);
        $this->assertStringNotContainsString('<', $this->mail('${value:select_table_multiple}', $many)->getBody());

        // the same words of an editor column: HTML, cleaned
        $html = '<p><strong>A &amp; B</strong><script>alert(1)</script><img src="x" onerror="alert(1)" alt="i" /></p>';
        $this->makeEditor($child_table);
        $this->makeEditor($parent_table);
        $this->makeEditor(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL);
        foreach ([$parent, $child, $edit] as $row) {
            \DB::table(getDBTableName($row->custom_table))->where('id', $row->id)->update(['value->text' => $html]);
        }
        $find = function (CustomValue $row) {
            return $row->custom_table->getValueModel($row->id);
        };
        System::clearRequestSession();
        foreach ([
            '${parent:text}' => $child, '${child:' . $child_table . ':text:0}' => $parent, '${value:text}' => $parent,
            '${select_table:select_table.text}' => $record, '${value:select_table:text}' => $record,
        ] as $word => $target) {
            $body = $this->mail($word, $find($target))->getBody();
            $this->assertStringContainsString('<strong>A &amp; B</strong>', $body, $word);
            $this->assertStringNotContainsString('script', $body, $word);
            $this->assertStringNotContainsString('onerror', $body, $word);
        }
    }

    public function testAnEditorValueIsCleanedAndNotEscaped(): void
    {
        $record = $this->record(['text' => 'a', 'editor' => '<p>1 &lt; 2 <a href="https://example.com/">L</a></p><script>alert(1)</script>']);
        $body = $this->mail('<div>${value:editor}</div>', $record)->getBody();
        $this->assertStringContainsString('<p>1 &lt; 2 <a href="https://example.com/">L</a></p>', $body);
        $this->assertStringNotContainsString('script', $body);
    }

    public function testLinks(): void
    {
        $record = $this->record(['text' => static::BAD, 'url' => 'https://example.com/?a=1&b=2']);
        $url = $record->getUrl(['record_url' => true]);
        $this->assertSame('<a href="' . $url . '">x</a>', $this->mail('<a href="${value_url}">x</a>', $record)->getBody());
        // the tag Exment makes, with the label escaped once
        $body = $this->mail('${value_url/link=1}', $record)->getBody();
        $this->assertSame(1, preg_match('~^<a [^>]*href=[\'"]' . preg_quote($url, '~') . '[\'"][^>]*>(.*)</a>$~s', $body, $match), $body);
        $this->assertStringNotContainsString('<b>', $match[1] ?? '');
        $this->assertStringNotContainsString('&amp;lt;', $match[1] ?? '');
        // the tag of a value
        $this->assertSame(
            "<a href='https://example.com/?a=1&amp;b=2'>https://example.com/?a=1&amp;b=2</a>",
            $this->mail('${value:url/link=1}', $record)->getBody()
        );
        $this->assertStringNotContainsString('<b>', $this->mail('${value:text/link=1}', $record)->getBody());
        // a link after a word of the parameters is of its own word
        $this->assertSame('P', $this->mail('${p}', $record, ['prms' => ['p' => 'P']])->getBody());
    }

    public function testParameters(): void
    {
        $prms = ['p' => static::BAD, 'a' => ['b' => '1 < 2'], 'tag' => new HtmlString('<u>U &amp; V</u>'), 'two' => new ReplaceValue('T & <t>', '<i>T &amp; t</i>')];
        $mail = $this->mail('<b>${p}</b> ${a:b} ${tag} ${two}', null, ['prms' => $prms, 'subject' => '${p} ${two}']);
        $this->assertSame('<b>' . static::BAD_ESCAPED . '</b> 1 &lt; 2 <u>U &amp; V</u> <i>T &amp; t</i>', $mail->getBody());
        $this->assertSame(static::BAD . ' T & <t>', $mail->getSubject());
    }

    public function testATextMailHasTheValuesAsTheyAre(): void
    {
        System::system_mail_body_type(MailBodyType::PLAIN);
        $record = $this->record(['text' => static::BAD]);
        $mail = $this->mail("\${value:text}<br />\${two}", $record, ['prms' => ['two' => new ReplaceValue('T & <t>', '<i>T</i>')]]);
        $this->assertSame(static::BAD . "\nT & <t>", $mail->getBody());
        $this->assertSame('text/plain', $mail->getBodyType());
    }

    /** the chats, the page, the documents: no entity comes in */
    public function testTheOtherActionsHaveTheValuesAsTheyAre(): void
    {
        $record = $this->record(['text' => static::BAD]);
        $this->assertSame(static::BAD, NotifyService::replaceWord('${value:text}', $record));
        $this->assertSame(static::BAD, replaceTextFromFormat('${value:text}', $record));
        $this->assertSame('T & <t>', NotifyService::replaceWord('${two}', $record, ['two' => new ReplaceValue('T & <t>', '<i>T</i>')]));
    }

    public function testTheWordsOfAWorkflow(): void
    {
        $workflow_value = WorkflowValue::orderBy('id', 'desc')->firstOrFail();
        $action = $workflow_value->workflow_action;
        $record = CustomTable::getEloquent($workflow_value->morph_type)->getValueModel($workflow_value->morph_id);
        WorkflowStatus::query()->update(['status_name' => 'A & <B>']);
        \DB::table('workflows')->update(['start_status_name' => 'A & <B>']);
        System::clearCache();
        $workflow_value->comment = "<b>c</b>\nd";
        $options = ['workflow_action' => $action, 'workflow_value' => $workflow_value];
        $format = '<p>${workflow:status_name}|${workflow:status_from_name}|${workflow:comment}</p>';
        $this->assertSame(
            '<p>A &amp; &lt;B&gt;|A &amp; &lt;B&gt;|&lt;b&gt;c&lt;/b&gt;<br/>d</p>',
            $this->mail($format, $record, ['replaceOptions' => $options])->getBody()
        );
        // a chat
        $this->assertSame("<p>A & <B>|A & <B>|<b>c</b>\nd</p>", NotifyService::replaceWord($format, $record, [], $options));
    }

    /** the mail of a public form: what a visitor typed */
    public function testTheInputsOfAPublicForm(): void
    {
        $custom_table = CustomTable::getEloquent(static::TABLE);
        $form = PublicForm::whereIn('custom_form_id', $custom_table->custom_forms()->pluck('id'))->firstOrFail();
        $this->makeEditorItem($form);
        $record = $custom_table->getValueModel();
        $record->setValue(['text' => static::BAD, 'editor' => '<p><strong>E</strong></p><script>alert(1)</script>']);
        $prms = $form->getNotifyParams($record, []);

        $mail = $this->mail('<div>${publicform:inputs}</div>', $record, ['prms' => $prms, 'subject' => '${publicform:inputs}']);
        $this->assertStringContainsString(static::BAD_ESCAPED, $mail->getBody());
        $this->assertStringNotContainsString('<b>', $mail->getBody());
        $this->assertStringNotContainsString('<img', $mail->getBody());
        $this->assertStringNotContainsString('script', $mail->getBody());
        $this->assertStringContainsString('<strong>E</strong>', $mail->getBody());
        $this->assertStringContainsString('<br/>', $mail->getBody());
        // as text elsewhere
        $this->assertStringContainsString(static::BAD, $mail->getSubject());
        $this->assertStringContainsString(static::BAD, strval(NotifyService::replaceWord('${publicform:inputs}', $record, $prms)));
    }

    /**
     * The template of the receipt goes to the address a visitor types: sent by a visitor, the mail as
     * it goes to the mail server. The template to the staff too.
     */
    public function testTheReceiptOfAPublicForm(): void
    {
        $custom_table = CustomTable::getEloquent(static::TABLE);
        $form = PublicForm::whereIn('custom_form_id', $custom_table->custom_forms()->pluck('id'))->firstOrFail();
        foreach (['use_recaptcha', 'use_confirm'] as $key) {
            $form->setOption($key, '0');
        }
        $form->save();
        Notify::where('target_id', $form->id)->whereIn('notify_trigger', NotifyTrigger::PUBLIC_FORMS())->delete();
        $email = CustomColumn::where('custom_table_id', $custom_table->id)->where('column_name', 'email')->firstOrFail();
        foreach ([
            [NotifyTrigger::PUBLIC_FORM_COMPLETE_USER, MailKeyName::PUBLICFORM_COMPLETE_USER],
            [NotifyTrigger::PUBLIC_FORM_COMPLETE_ADMIN, MailKeyName::PUBLICFORM_COMPLETE_ADMIN],
        ] as [$trigger, $key]) {
            $notify = new Notify();
            $notify->notify_view_name = $key;
            $notify->notify_trigger = $trigger;
            $notify->target_id = $form->id;
            $notify->active_flg = true;
            $notify->mail_template_id = CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE)->getValueModel()->where('value->mail_key_name', $key)->firstOrFail()->id;
            $notify->action_settings = [['notify_action' => NotifyAction::EMAIL, 'notify_action_target' => [strval($email->id)]]];
            $notify->save();
        }

        // sent for real, and stopped before the mail server
        config(['mail.default' => 'array', 'queue.default' => 'sync', 'mail.from.address' => 'exment-from@example.com']);
        Notification::swap(new \Illuminate\Notifications\ChannelManager(app()));
        $mails = [];
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, function ($event) use (&$mails) {
            $mails[] = $event->message;
            return false;
        });
        auth()->guard('admin')->logout();
        System::clearCache();
        System::clearRequestSession();
        // what the browser sends: the hidden fields of the page, and what is typed
        preg_match_all('/<input[^>]*type="hidden"[^>]*>/', strval($this->get($form->getUrl())->assertOk()->getContent()), $inputs);
        $data = [];
        foreach ($inputs[0] as $input) {
            if (preg_match('/name="([^"]+)"/', $input, $name) && strpos($name[1], 'value[') !== 0) {
                preg_match('/value="([^"]*)"/', $input, $value);
                $data[html_entity_decode($name[1])] = html_entity_decode($value[1] ?? '');
            }
        }
        $data['value'] = ['text' => static::BAD, 'email' => 'visitor@example.com'];
        $this->post($form->getUrl('create'), $data)->assertOk();

        $this->assertCount(2, $mails);
        foreach ($mails as $mail) {
            $this->assertSame('visitor@example.com', $mail->getTo()[0]->getAddress());
            $html = strval($mail->getHtmlBody());
            $this->assertStringContainsString(static::BAD_ESCAPED, $html);
            $this->assertStringNotContainsString('<b>', $html);
            $this->assertStringNotContainsString('<img', $html);
            $this->assertStringNotContainsString('&amp;lt;', $html);
            // the source of the mail, the HTML part of it decoded
            $raw = quoted_printable_decode(strval(preg_replace('~^.*Content-Type: text/html~s', '', $mail->toString())));
            $this->assertStringContainsString('&lt;img src=', $raw);
            $this->assertStringNotContainsString('<img', $raw);
        }
    }

    /** the template of an error of a public form */
    public function testTheErrorOfAPublicForm(): void
    {
        $form = PublicForm::whereIn('custom_form_id', CustomTable::getEloquent(static::TABLE)->custom_forms()->pluck('id'))->firstOrFail();
        $record = CustomTable::getEloquent(static::TABLE)->getValueModel();
        $record->setValue(['text' => static::BAD]);
        $body = $this->mail('', null, [
            'body' => null, 'mail_template' => MailKeyName::PUBLICFORM_ERROR,
            'prms' => array_merge(['error:message' => static::BAD, 'error:stacktrace' => "#0 <x>\n#1"], $form->getNotifyParams($record, [])),
        ])->getBody();
        $this->assertStringContainsString(static::BAD_ESCAPED, $body);
        $this->assertStringNotContainsString('<b>', $body);
        $this->assertStringNotContainsString('<img', $body);
    }

    protected function makeEditorItem(PublicForm $form): void
    {
        $column = CustomColumn::where('custom_table_id', CustomTable::getEloquent(static::TABLE)->id)->where('column_name', 'editor')->firstOrFail();
        $ids = $form->custom_form->custom_form_blocks()->pluck('id');
        $this->assertTrue(\DB::table('custom_form_columns')->whereIn('custom_form_block_id', $ids)->where('form_column_type', 0)->where('form_column_target_id', $column->id)->exists());
    }

    /** the mail of a new password */
    public function testTheMailOfAPassword(): void
    {
        $user = CustomTable::getEloquent(SystemTableName::USER)->getValueModel(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $sender = MailSender::make(MailKeyName::RESET_PASSWORD_ADMIN, $user)
            ->prms(['user' => ['user_code' => 'u', 'user_name' => 'O\'Brien & <Co>', 'password' => 'a<b&c"1']])->user($user)->disableHistoryBody();
        $sender->body('${user:user_name} ${user.password} ${system:login_url}');
        $sender->send();
        $this->assertSame('O&#039;Brien &amp; &lt;Co&gt; a&lt;b&amp;c&quot;1 ' . admin_url('auth/login'), $sender->getBody());
    }

    /** the dialog "send mail": the body is the source of the mail, and text for the other actions */
    public function testTheDialogOfTheMail(): void
    {
        $this->assertSame('A & B O&#039;Brien &lt;b&gt; &quot;', NotifyService::toMailSource('A & B O\'Brien <b> "'));
        $this->assertSame('A & B O\'Brien <b> "', NotifyService::fromMailSource(NotifyService::toMailSource('A & B O\'Brien <b> "')));

        $record = $this->record(['text' => static::BAD]);
        $template = CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE)->getValueModel()->where('value->mail_key_name', 'test_template_1')->firstOrFail();
        $template->setValue(['mail_subject' => '${value:text}', 'mail_body' => '<u>U</u> ${value:text}']);
        $template->save();
        $notify = Notify::where('active_flg', 1)->firstOrFail();
        $notify->mail_template_id = $template->id;
        $notify->action_settings = [['notify_action' => NotifyAction::EMAIL]];
        $service = new NotifyService($notify, $notify->suuid, static::TABLE, $record->id);
        $targets = collect([\Exceedone\Exment\Model\NotifyTarget::getModelAsUser(CustomTable::getEloquent(SystemTableName::USER)->getValueModel(1))]);
        // a request to the admin pages: the fields of the forms are made known there
        $this->get(admin_url('data/' . static::TABLE))->assertOk();
        view()->share('errors', new \Illuminate\Support\ViewErrorBag());
        $body = function () use (&$service, $targets): string {
            $form = (new \ReflectionMethod(NotifyService::class, 'getSendForm'))->invoke($service, $targets);
            preg_match('~<textarea[^>]*name="mail_message"[^>]*>(.*?)</textarea>~s', strval($form->render()), $match);
            return trim(html_entity_decode($match[1] ?? '', ENT_QUOTES | ENT_HTML5));
        };
        $source = $body();
        $this->assertStringContainsString('<u>U</u> &lt;b&gt;A & B&lt;/b&gt;', $source);
        // sent as it is: no tag of the value
        $sent = $this->mail($source, $record)->getBody();
        $this->assertStringContainsString('<u>U</u>', $sent);
        $this->assertStringNotContainsString('<b>', $sent);
        $this->assertStringNotContainsString('<img', $sent);
        // a value in the attribute of a link stays in it
        $linked = $this->record(['text' => "https://example.com/' onmouseover='alert(1)"]);
        $template->setValue(['mail_body' => '${value:text/link=1}']);
        $template->save();
        $service = new NotifyService($notify, $notify->suuid, static::TABLE, $linked->id);
        $link = $body();
        $this->assertStringContainsString("<a href='https://example.com/&#039; onmouseover=&#039;alert(1)'>", $link);
        $this->assertStringNotContainsString("' onmouseover", $this->mail($link, $linked)->getBody());
        $template->setValue(['mail_body' => '<u>U</u> ${value:text}']);
        $template->save();
        $service = new NotifyService($notify, $notify->suuid, static::TABLE, $record->id);
        // a text mail
        System::system_mail_body_type(MailBodyType::PLAIN);
        $this->assertStringContainsString('<u>U</u> ' . static::BAD, $body());
        $this->assertSame('&lt;', NotifyService::fromMailSource('&lt;'));
    }
}
