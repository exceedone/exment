<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Dashboard;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\FeaturePacks;
use Exceedone\Exment\Services\Features;

/**
 * The amounts of the lines of the sales documents and the totals of the documents, computed by
 * the server however they are saved (here: the API): the amount of a line is the quantity × the
 * unit price (an amount sent that differs is replaced), and the subtotal, the tax and the total of
 * the document follow its lines (added, changed, deleted). The pack is made and removed again.
 */
class SalesAmountsApiTest extends ApiTestBase
{
    protected const TABLES = ['sales_customer', 'sales_customer_contact', 'sales_deal', 'sales_quote', 'sales_quote_detail', 'sales_contract',
        'sales_activity', 'sales_item', 'sales_order', 'sales_delivery', 'sales_invoice', 'sales_receipt', 'sales_order_detail',
        'sales_delivery_detail', 'sales_invoice_detail', 'sales_invoice_schedule', 'sales_invoice_schedule_detail'];

    /** @var mixed the setting of the features before the test */
    protected $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->removePack();
        $this->features = System::features();
        config(['exment.features_locked' => '']);
        Features::reset();
        FeaturePacks::turnOn(Features::SALES);
        System::clearCache();
    }

    protected function tearDown(): void
    {
        $this->removePack();
        System::features($this->features);
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    protected function removePack(): void
    {
        System::clearCache();
        foreach (array_reverse(static::TABLES) as $name) {
            CustomTable::query()->where('table_name', $name)->get()->each(function ($table) {
                $table->delete();
            });
        }
        Dashboard::query()->where('dashboard_name', 'exment_sales_dashboard')->get()->each(function ($dashboard) {
            $dashboard->dashboard_boxes()->delete();
            $dashboard->delete();
        });
        RoleGroup::query()->where('role_group_name', 'sales_member_group')->get()->each(function ($group) {
            RoleGroupPermission::query()->where('role_group_id', $group->id)->delete();
            $group->delete();
        });
        Menu::query()->whereIn('menu_name', ['sales', 'sales_dashboard'])->delete();
        Notify::query()->where('suuid', 'e5967aaf67c9ae4b4398')->delete();
        System::clearCache();
    }

    /**
     * Laravel keeps the controller of a route after its first request, and the controller of the
     * data takes its table when it is made: made again for each request of a test.
     */
    protected function freshControllers(): void
    {
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    protected function create(string $token, string $table, array $body): array
    {
        $this->freshControllers();
        $response = $this->withHeaders(['Authorization' => "Bearer $token"])
            ->post(exment_api_urls('api', 'data', $table), $body);
        $this->assertSame(201, $response->getStatusCode(), $table . ': ' . json_encode($body) . ' => ' . strval($response->getContent()));
        return (array)json_decode(strval($response->getContent()), true);
    }

    /**
     * @return array<string, mixed>
     */
    protected function invoice(int $id): array
    {
        System::clearRequestSession();
        $invoice = CustomTable::getEloquent('sales_invoice')->getValueModel($id);
        return ['subtotal' => intval($invoice->getValue('subtotal')), 'tax' => intval($invoice->getValue('tax')), 'total' => intval($invoice->getValue('total'))];
    }

    public function testTheAmountsAndTheTotalsFollowTheLines(): void
    {
        $token = $this->getAdminAccessToken([ApiScope::VALUE_WRITE, ApiScope::VALUE_READ]);
        $customer = $this->create($token, 'sales_customer', ['value' => ['customer_name' => '株式会社お客様', 'customer_type' => 'customer']]);
        $invoice = $this->create($token, 'sales_invoice', ['value' => ['customer' => $customer['id'], 'invoice_date' => '2026-12-01', 'subject' => '保守']]);
        $line = fn (array $value) => $this->create($token, 'sales_invoice_detail', ['parent_id' => $invoice['id'], 'parent_type' => 'sales_invoice', 'value' => $value]);

        // the quantity and the unit price only: the amount is computed
        $first = $line(['item_name' => '保守', 'quantity' => 1, 'unit_price' => 50000, 'tax_rate' => '10']);
        $this->assertSame(50000, intval(array_get($first, 'value.amount')));
        $this->assertSame(['subtotal' => 50000, 'tax' => 5000, 'total' => 55000], $this->invoice($invoice['id']));

        // a wrong amount sent: the quantity × the unit price is kept
        $second = $line(['item_name' => 'お弁当', 'quantity' => 3, 'unit_price' => 1080, 'amount' => 999, 'tax_rate' => '8']);
        $this->assertSame(3240, intval(array_get($second, 'value.amount')));
        // 50,000 at 10% → 5,000; 3,240 at 8% → 259 (rounded down once for the rate)
        $this->assertSame(['subtotal' => 53240, 'tax' => 5259, 'total' => 58499], $this->invoice($invoice['id']));

        // a quantity with decimals: rounded toward zero
        $line(['item_name' => '作業', 'quantity' => 1.5, 'unit_price' => 333, 'tax_rate' => '10']);
        $this->assertSame(['subtotal' => 53739, 'tax' => 5308, 'total' => 59047], $this->invoice($invoice['id']));

        // changed and deleted through the API: the totals follow
        $this->freshControllers();
        $this->withHeaders(['Authorization' => "Bearer $token"])
            ->put(exment_api_urls('api', 'data', 'sales_invoice_detail', $second['id']), ['value' => ['quantity' => 1]])
            ->assertStatus(200);
        $this->assertSame(['subtotal' => 51579, 'tax' => 5135, 'total' => 56714], $this->invoice($invoice['id']));
        $this->freshControllers();
        $this->withHeaders(['Authorization' => "Bearer $token"])
            ->delete(exment_api_urls('api', 'data', 'sales_invoice_detail', $second['id']))
            ->assertStatus(204);
        $this->assertSame(['subtotal' => 50499, 'tax' => 5049, 'total' => 55548], $this->invoice($invoice['id']));

        // the total sent with the document is not kept either: it is the one of its lines
        $this->freshControllers();
        $this->withHeaders(['Authorization' => "Bearer $token"])
            ->put(exment_api_urls('api', 'data', 'sales_invoice', $invoice['id']), ['value' => ['total' => 1, 'subject' => '保守（直した）']])
            ->assertStatus(200);
        $this->assertSame(['subtotal' => 50499, 'tax' => 5049, 'total' => 55548], $this->invoice($invoice['id']));
    }

    public function testTheTaxIncludedOnAnInvoice(): void
    {
        $token = $this->getAdminAccessToken([ApiScope::VALUE_WRITE, ApiScope::VALUE_READ]);
        $customer = $this->create($token, 'sales_customer', ['value' => ['customer_name' => '株式会社お客様', 'customer_type' => 'customer']]);
        $invoice = $this->create($token, 'sales_invoice', ['value' => ['customer' => $customer['id'], 'invoice_date' => '2026-12-01', 'price_mode' => 'inclusive']]);
        $this->create($token, 'sales_invoice_detail', ['parent_id' => $invoice['id'], 'parent_type' => 'sales_invoice',
            'value' => ['item_name' => '保守', 'quantity' => 1, 'unit_price' => 11000, 'tax_rate' => '10']]);
        // 11,000 with the tax: 1,000 of it is the tax
        $this->assertSame(['subtotal' => 10000, 'tax' => 1000, 'total' => 11000], $this->invoice($invoice['id']));
    }
}
