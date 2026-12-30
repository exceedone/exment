<?php

namespace App\Plugins\TestPluginDashboard;

use Exceedone\Exment\Services\Plugin\PluginDashboardBase;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;

class Plugin extends PluginDashboardBase
{
    /**
     * @return \Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|string|null
     */
    public function body()
    {
        $data = $this->getData();

        return $this->pluginView('sample', [
            // @phpstan-ignore-next-line
            'id' => $data->id,
            'params' => $this->getParams($data),
            'action' => admin_url($this->getDashboardUri('post')),
        ]);
    }

    /**
     * 送信
     *
     * @return \Illuminate\Http\RedirectResponse
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    public function post()
    {
        $id = request()->get('id');
        $data = $this->getData($id);

        $now = \Carbon\Carbon::now();

        // @phpstan-ignore-next-line
        $integer = $data->getValue('integer');
        switch (request()->get('action')) {
            case 'add':
                // @phpstan-ignore-next-line
                $data->setValue('integer', $integer + 1);
                break;
            case 'minus':
                // @phpstan-ignore-next-line
                $data->setValue('integer', $integer - 1);
                break;
        }
        // @phpstan-ignore-next-line
        $data->save();

        admin_toastr(trans('admin.save_succeeded'));
        return back();
    }

    /**
     * 現在のデータを取得
     *
     * @param null|mixed $id
     * @return \Exceedone\Exment\Database\Eloquent\ExtendedBuilder|CustomValue|\Illuminate\Database\Eloquent\Model|object|null
     */
    protected function getData($id = null)
    {
        if (isset($id)) {
            return CustomTable::getEloquent('custom_value_edit_all')
                ->getValueModel($id);
        } else {
            return CustomTable::getEloquent('custom_value_edit_all')
            ->getValueModel()->where(\Exceedone\Exment\Services\Storage\ValueKey::of('custom_value_edit_all', 'user'), \Exment::user()->base_user->id)->first();
        }
    }

    /**
     * @param mixed $data
     * @return array<string, mixed>
     */
    protected function getParams($data)
    {
        return
        [
            'integer' => $data->getValue('integer'),
            'buttons' => [
                [
                    'button_text' => '加算',
                    'action_name' => 'add',
                ],
                [
                    'button_text' => '減算',
                    'action_name' => 'minus',
                ],
            ]
        ];
    }
}
