<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\Storage\ValueKey;
use ExmentAdminCore\Admin\Layout\Content;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\NotifyTrigger;
use Illuminate\Http\Request;

class NotifyController extends AdminControllerBase
{
    /**
     * @param Request $request
     */
    // @phpstan-ignore-next-line
    public function __construct(Request $request)
    {
        $this->setPageInfo(exmtrans("notify.header"), exmtrans("notify.header"), exmtrans("notify.description"), 'fa-bell');
    }

    public function index(Request $request, Content $content)
    {
        $this->AdminContent($content);
        // the message of the header shows its text as text: the links are in the view
        $content->row(view('exment::notify.moved', [
            'manual_url' => getManualUrl('notify') . '?id=' . \Exment::getManualAnchor('notify.notify_moved_tag'),
            'table_url' => admin_url('table'),
        ]));
        return $content;
    }


    // @phpstan-ignore-next-line
    public function getNotifyTriggerTemplate(Request $request)
    {
        $keyName = 'mail_template_id';
        $value = $request->input('value');

        // get mail key enum
        $enum = NotifyTrigger::getEnum($value);
        if (!isset($enum)) {
            return [$keyName => null];
        }

        // get mailKeyName
        $mailKeyName = $enum->getDefaultMailKeyName();
        if (!isset($mailKeyName)) {
            return [$keyName => null];
        }

        // get mail template
        $mail_template = CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE)
            ->getValueModel()
            ->where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), $mailKeyName)
            ->first();

        if (!isset($mail_template)) {
            return [$keyName => null];
        }

        return [
            $keyName => $mail_template->id
        ];
    }
}
