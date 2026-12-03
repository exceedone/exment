<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomCopy;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\Dashboard;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\FeaturePacks;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Form\Tools\CopyMenuButton;
use Exceedone\Exment\Services\NameLocales;
use Exceedone\Exment\Services\Sales\SalesConversions;
use Exceedone\Exment\Services\TemplateImportExport\TemplateNames;
use Exceedone\Exment\Tests\TestDefine;

/**
 * A sales document copied into the next one (ISS02990, S4): the copies of the sales pack (quote →
 * order, quote → invoice, order → delivery note, order → invoice, delivery note → invoice, invoice
 * → receipt), each with its lines through the copy of the lines named by its suuid; the reference
 * to where it came from, and the totals of the new one; a site that has the pack of 7.3.0 gets the
 * copies once; a template names the copy of the lines by its suuid. The pack is made and removed.
 */
class SalesConversionsTest extends FeatureTestBase
{
    protected const TABLES = ['sales_customer', 'sales_customer_contact', 'sales_deal', 'sales_quote', 'sales_quote_detail', 'sales_contract',
        'sales_activity', 'sales_item', 'sales_order', 'sales_delivery', 'sales_invoice', 'sales_receipt', 'sales_order_detail',
        'sales_delivery_detail', 'sales_invoice_detail', 'sales_invoice_schedule', 'sales_invoice_schedule_detail'];

    /** @var mixed */
    protected $features;

    /** @var array<int, array<string, mixed>> */
    protected array $sequences = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->removePack();
        $this->sequences = \DB::table('document_number_sequences')->get()->map(fn ($row) => (array) $row)->all();
        $this->features = System::features();
        config(['exment.features_locked' => '']);
        Features::reset();
        FeaturePacks::turnOn(Features::SALES);
        System::clearCache();
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        $this->removePack();
        \DB::table('document_number_sequences')->delete();
        foreach ($this->sequences as $row) {
            \DB::table('document_number_sequences')->insert($row);
        }
        System::features($this->features);
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    protected function removePack(): void
    {
        System::clearCache();
        CustomCopy::query()->whereIn('suuid', SalesConversions::SUUIDS)->get()->each(function ($copy) {
            $copy->custom_copy_columns()->delete();
            $copy->delete();
        });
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

    protected function copy(string $from, string $to): CustomCopy
    {
        $fromTable = CustomTable::getEloquent($from);
        $toTable = CustomTable::getEloquent($to);
        /** @var CustomCopy $copy */
        $copy = CustomCopy::query()->where('from_custom_table_id', $fromTable->id)->where('to_custom_table_id', $toTable->id)
            ->whereIn('suuid', SalesConversions::SUUIDS)->firstOrFail();
        return $copy;
    }

    protected function quote(): CustomValue
    {
        $customer = CustomTable::getEloquent('sales_customer')->getValueModel();
        $customer->setValue(['customer_name' => '株式会社お客様', 'customer_type' => 'customer']);
        $customer->save();
        $quote = CustomTable::getEloquent('sales_quote')->getValueModel();
        $quote->setValue(['quote_title' => 'システム導入', 'customer' => $customer->id, 'quote_date' => '2026-12-01']);
        $quote->save();
        foreach ([['導入', 1, 100000, 10], ['お弁当', 3, 1000, 8]] as $i => [$name, $qty, $price, $rate]) {
            $line = CustomTable::getEloquent('sales_quote_detail')->getValueModel();
            $line->parent_id = $quote->id;
            $line->parent_type = 'sales_quote';
            $line->setValue(['sort_no' => $i + 1, 'item_name' => $name, 'quantity' => $qty, 'unit_price' => $price, 'tax_rate' => $rate]);
            $line->save();
        }
        return CustomTable::getEloquent('sales_quote')->getValueModel($quote->id);
    }

    /**
     * @return \Illuminate\Support\Collection<int, mixed>
     */
    protected function linesOf(string $table, CustomValue $value)
    {
        return CustomTable::getEloquent($table)->getValueQuery()->withoutGlobalScopes()
            ->where('parent_id', $value->id)->where('parent_type', $value->custom_table->table_name)->orderBy('id')->get();
    }

    public function testFromAQuoteToAReceipt(): void
    {
        // the copies of the pack, the lines named by their suuid
        $this->assertSame(count(SalesConversions::SUUIDS), CustomCopy::query()->whereIn('suuid', SalesConversions::SUUIDS)->count());
        $toOrder = $this->copy('sales_quote', 'sales_order');
        $this->assertNotNull($toOrder->childCopy());
        $this->assertSame('受注にする', $toOrder->getOption('label'));

        $quote = $this->quote();
        // quote → order: the customer, the subject, where it came from, the lines, the totals
        $order = CustomTable::getEloquent('sales_order')->getValueModel(array_get($this->execute($toOrder, $quote), 'id'));
        $this->assertSame(strval(array_get($quote->value, 'customer')), strval(array_get($order->value, 'customer')));
        $this->assertSame(strval($quote->id), strval(array_get($order->value, 'quote_ref')));
        $this->assertSame('システム導入', strval(array_get($order->value, 'subject')));
        $lines = $this->linesOf('sales_order_detail', $order);
        $this->assertCount(2, $lines);
        $this->assertSame(['導入', 'お弁当'], $lines->map(fn ($line) => strval(array_get($line->value, 'item_name')))->all());
        // 100000 at 10% + 3000 at 8%: 110000 + 3240
        $this->assertSame(113240, intval(array_get($order->value, 'total')));

        // order → delivery note → invoice: the order kept on the invoice
        $delivery = CustomTable::getEloquent('sales_delivery')->getValueModel(array_get($this->execute($this->copy('sales_order', 'sales_delivery'), $order), 'id'));
        $this->assertCount(2, $this->linesOf('sales_delivery_detail', $delivery));
        $invoice = CustomTable::getEloquent('sales_invoice')->getValueModel(array_get($this->execute($this->copy('sales_delivery', 'sales_invoice'), $delivery), 'id'));
        $this->assertSame(strval($delivery->id), strval(array_get($invoice->value, 'delivery_ref')));
        $this->assertSame(strval($order->id), strval(array_get($invoice->value, 'order_ref')));
        $this->assertCount(2, $this->linesOf('sales_invoice_detail', $invoice));
        $this->assertSame(113240, intval(array_get($invoice->value, 'total')));

        // invoice → receipt: its amount, what it is for
        $receipt = CustomTable::getEloquent('sales_receipt')->getValueModel(array_get($this->execute($this->copy('sales_invoice', 'sales_receipt'), $invoice), 'id'));
        $this->assertSame(strval($invoice->id), strval(array_get($receipt->value, 'invoice_ref')));
        $this->assertSame(113240, intval(array_get($receipt->value, 'amount')));
        $this->assertSame('システム導入', strval(array_get($receipt->value, 'receipt_for')));

        // a quote straight into an invoice, with its lines
        $direct = CustomTable::getEloquent('sales_invoice')->getValueModel(array_get($this->execute($this->copy('sales_quote', 'sales_invoice'), $quote), 'id'));
        $this->assertCount(2, $this->linesOf('sales_invoice_detail', $direct));
    }

    public function testASiteOfThePackOf730GetsTheCopiesOnce(): void
    {
        // a site that has the pack of 7.3.0 (without the copies, without the versions after it)
        CustomCopy::query()->whereIn('suuid', SalesConversions::SUUIDS)->get()->each(function ($copy) {
            $copy->custom_copy_columns()->delete();
            $copy->delete();
        });
        $settings = Features::settings();
        $settings[FeaturePacks::ADDED] = [Features::SALES => ['7.3.0']];
        System::features($settings);
        System::clearCache();
        Features::reset();

        // the update to 7.3.1 (its migration)
        $migration = require dirname(__DIR__, 2) . '/database/migrations/2027_01_15_000001_add_the_731_items_of_the_sales_pack.php';
        $migration->up();
        System::clearCache();
        $this->assertSame(count(SalesConversions::SUUIDS), CustomCopy::query()->whereIn('suuid', SalesConversions::SUUIDS)->count());
        $this->assertContains('7.3.1', FeaturePacks::addedVersions(Features::SALES));
        $this->assertNotNull($this->copy('sales_order', 'sales_invoice')->childCopy());
        // with the labels of the other languages
        $this->assertSame('Make an invoice', $this->copy('sales_order', 'sales_invoice')->getOption('label_locale_en'));
        // once
        FeaturePacks::addNewTables(Features::SALES);
        $this->assertSame(count(SalesConversions::SUUIDS), CustomCopy::query()->whereIn('suuid', SalesConversions::SUUIDS)->count());
    }

    public function testATemplateNamesTheCopyOfTheLinesByItsSuuid(): void
    {
        $toOrder = $this->copy('sales_quote', 'sales_order');
        $child = $toOrder->childCopy();
        $this->assertNotNull($child);
        // by its id on this site, written as its suuid in a template
        $toOrder->setOption('child_copy', $child->id);
        $toOrder->save();
        $exported = $toOrder->getTemplateExportItems();
        $this->assertSame($child->suuid, array_get($exported, 'options.child_copy_suuid'));
        $this->assertNull(array_get($exported, 'options.child_copy'));
    }

    public function testTheLabelsOfTheCopiesInTheLanguageOfTheUser(): void
    {
        $toReceipt = $this->copy('sales_invoice', 'sales_receipt');
        // the pack gives them on its import
        $this->assertSame('Make a receipt', $toReceipt->getOption('label_locale_en'));
        $this->assertSame('Tạo biên nhận', $toReceipt->getOption('label_locale_vi'));
        $stored = strval($toReceipt->getOption('label'));
        try {
            \App::setLocale('vi');
            NameLocales::reset();
            $this->assertSame('Tạo biên nhận', $toReceipt->label());
            $button = (new CopyMenuButton($toReceipt, $toReceipt->from_custom_table, 1))->render();
            $this->assertStringContainsString('Tạo biên nhận', strval($button));
            // stored as it is, and as stored where it is edited
            $this->assertSame($stored, $toReceipt->getOption('label'));
            NameLocales::raw(fn () => $this->assertSame($stored, $toReceipt->label()));
        } finally {
            \App::setLocale('ja');
            NameLocales::reset();
        }
    }

    public function testALabelChangedOnTheSettingsIsShownInEveryLanguage(): void
    {
        $toReceipt = $this->copy('sales_invoice', 'sales_receipt');
        $this->assertNotNull($toReceipt->getOption('label_locale_vi'));
        // the administrator changes the label: the old labels of the other languages go
        $toReceipt->setOption('label', '領収証を発行');
        $toReceipt->save();
        $toReceipt->refresh();
        $this->assertNull($toReceipt->getOption('label_locale_vi'));
        $this->assertNull($toReceipt->getOption('label_locale_en'));
        try {
            \App::setLocale('vi');
            NameLocales::reset();
            $this->assertSame('領収証を発行', $toReceipt->label());
        } finally {
            \App::setLocale('ja');
            NameLocales::reset();
        }

        // a new label given with its languages (a template imported again) keeps them
        $toReceipt->setOption('label', 'Receipt');
        $toReceipt->setOption('label_locale_vi', 'Biên nhận');
        $toReceipt->save();
        $this->assertSame('Biên nhận', $toReceipt->refresh()->getOption('label_locale_vi'));
        // saving something else keeps them
        $toReceipt->setOption('showing_type', $toReceipt->getOption('showing_type'));
        $toReceipt->save();
        $this->assertSame('Biên nhận', $toReceipt->refresh()->getOption('label_locale_vi'));
    }

    public function testASiteImportedBeforeGetsTheLabels(): void
    {
        $toReceipt = $this->copy('sales_invoice', 'sales_receipt');
        $toInvoice = $this->copy('sales_order', 'sales_invoice');
        foreach ([$toReceipt, $toInvoice] as $copy) {
            $options = (array) $copy->options;
            $copy->options = array_filter($options, fn ($key) => !str_starts_with(strval($key), 'label_locale_'), ARRAY_FILTER_USE_KEY);
            $copy->save();
        }
        // a label the site changed is left as it is
        $toInvoice->setOption('label', '請求へ');
        $toInvoice->save();

        $path = strval(FeaturePacks::path(Features::SALES));
        TemplateNames::applyCopies($path);
        $this->assertSame('Make a receipt', $toReceipt->refresh()->getOption('label_locale_en'));
        $this->assertNull($toInvoice->refresh()->getOption('label_locale_en'));
        // again: nothing more
        $this->assertSame(0, TemplateNames::applyCopies($path));
    }

    /**
     * @return array<string, mixed>
     */
    protected function execute(CustomCopy $copy, CustomValue $from): array
    {
        $result = $copy->execute($from);
        $this->assertTrue(boolval(array_get($result, 'result')), json_encode($result) ?: '');
        $url = strval(array_get($result, 'redirect'));
        return ['id' => intval(substr($url, strrpos($url, '/') + 1))];
    }
}
