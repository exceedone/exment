<?php

namespace Exceedone\Exment\Form\Tools;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Enums\Permission;

class SystemChangePageMenu extends ModalTileMenuButton
{
    public function __construct()
    {
        parent::__construct([
            'label' => exmtrans("system.system_header"),
            'icon' => 'fa-cog',
            'button_class' => 'btn-default',
        ]);
        $this->modal_title = exmtrans("system.system_header");
    }

    /**
     * @return string|null
     */
    public function render()
    {
        $items = $this->getMenuItems();

        // if no menu, return
        if (count($items) == 0) {
            return null;
        }

        $this->groups = [[
            'items' => $items
        ]];

        return parent::render();
    }

    // @phpstan-ignore-next-line
    protected function getMenuItems()
    {
        return collect([
            [
                'href' => admin_url('system'),
                'icon' => 'fa-cog',
                'header' => exmtrans('system.system_header'),
                'description' => exmtrans('system.system_description'),
                'permission' => \Exment::user()->hasPermission(Permission::SYSTEM),

                'buttons' => [
                    [
                        'icon' => 'fa-cog',
                        'label' => exmtrans('common.basic_setting'),
                        'href' => admin_url('system'),
                    ],
                    [
                        'icon' => 'fa-cogs',
                        'label' => exmtrans('common.detail_setting'),
                        'href' => admin_urls_query('system', ['advanced' => '1']),
                    ],
                ],
            ],
            [
                'href' => admin_url('table'),
                'icon' => 'fa-table',
                'header' => exmtrans('custom_table.header'),
                'description' => exmtrans('custom_table.description'),
                'permission' => \Exment::user()->hasPermission(Permission::CUSTOM_TABLE),
            ],
            [
                'href' => admin_url('role_group'),
                'icon' => 'fa-user-secret',
                'header' => exmtrans("role_group.header"),
                'description' => exmtrans('role_group.description'),
                'permission' => \Exment::user()->hasPermission(Permission::AVAILABLE_ACCESS_ROLE_GROUP),
            ],
            [
                'href' => admin_url('workflow'),
                'icon' => 'fa-share-alt',
                'header' => exmtrans('workflow.header'),
                'description' => exmtrans('workflow.description'),
                'permission' => \Exment::user()->hasPermission(Permission::WORKFLOW),
            ],
            [
                'href' => admin_url('api_setting'),
                'icon' => 'fa-code-fork',
                'header' => exmtrans('api.header'),
                'description' => exmtrans('api.description'),
                'permission' => System::api_available() && \Exment::user()->hasPermission(Permission::AVAILABLE_API),
            ],
            [
                'href' => admin_url('login_setting'),
                'icon' => 'fa-sign-in',
                'header' => exmtrans('login.header'),
                'description' => exmtrans('login.description'),
                'permission' => \Exment::user()->hasPermission(Permission::SYSTEM),
            ],
            // once on the detail page of the system settings (#2157)
            [
                'href' => admin_url('safety_check_setting'),
                'icon' => 'fa-sliders',
                'header' => exmtrans('system.safety_check'),
                'description' => exmtrans('system.safety_check_description'),
                'permission' => \Exment::user()->hasPermission(Permission::SYSTEM),
            ],
            [
                'href' => admin_url('meili_setting'),
                'icon' => 'fa-search',
                'header' => exmtrans('system.meili'),
                'description' => exmtrans('system.meili_description'),
                'permission' => \Exment::user()->hasPermission(Permission::SYSTEM),
            ],
            // mail with OAuth 2.0 (ISS02913), while it is used
            [
                'href' => admin_url('mail_oauth_setting'),
                'icon' => 'fa-envelope',
                'header' => exmtrans('system.mail_oauth.header'),
                'description' => exmtrans('system.mail_oauth.description'),
                'permission' => \Exceedone\Exment\Services\Features::enabled(\Exceedone\Exment\Services\Features::MAIL_OAUTH) && \Exment::user()->hasPermission(Permission::SYSTEM),
            ],
            // the postal code, the company search, the invoice number check, while one is used
            [
                'href' => admin_url('lookup_setting'),
                'icon' => 'fa-map-marker',
                'header' => exmtrans('lookup.setting.header'),
                'description' => exmtrans('lookup.setting.description'),
                'permission' => \Exceedone\Exment\Services\Lookup\Lookup::anyEnabled() && \Exment::user()->hasPermission(Permission::SYSTEM),
            ],
            [
                'href' => admin_url('report_designer'),
                'icon' => 'fa-file-pdf-o',
                'header' => trans('exment::report.title'),
                'description' => trans('exment::report.description'),
                'permission' => \Exceedone\Exment\Services\Features::allowed(\Exceedone\Exment\Services\Report\Reports::FEATURE),
            ],
            // the layouts of the documents, while they are used
            [
                'href' => admin_url('document_layout'),
                'icon' => 'fa-columns',
                'header' => exmtrans('document_layout.manage.header'),
                'description' => exmtrans('document_layout.manage.description'),
                'permission' => \Exceedone\Exment\Services\Document\DocumentLayouts::enabled() && \Exment::user()->hasPermission(Permission::SYSTEM),
            ],
            // the issuer printed on the documents, while the document layouts are used
            [
                'href' => admin_url('document_issuer'),
                'icon' => 'fa-address-card',
                'header' => exmtrans('document_layout.issuer.header'),
                'description' => exmtrans('document_layout.issuer.description'),
                'permission' => \Exceedone\Exment\Services\Document\DocumentLayouts::enabled() && \Exment::user()->hasPermission(Permission::SYSTEM),
            ],
        ])->filter(function ($item) {
            return $item['permission'];
        })->toArray();
    }

    public function __toString()
    {
        return $this->render();
    }
}
