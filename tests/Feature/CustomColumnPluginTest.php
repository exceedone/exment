<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\CustomColumnTypes;
use Exceedone\Exment\Services\Plugin\PluginInstaller;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * A plugin of the type "column" (ISS02874, PR 2): installed as a zip, its column type is
 * registered when the types are first needed; a column of it works; once the plugin is not
 * active the type is no longer offered and the values stay.
 */
class CustomColumnPluginTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const NAME = 'TestColumnSample';

    protected string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Storage::fake(Define::DISKNAME_ADMIN);
        $this->dir = sys_get_temp_dir() . '/exment_column_plugin_' . uniqid();
        File::makeDirectory($this->dir, 0777, true);
        CustomColumnTypes::reset(false);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        foreach ([Define::DISKNAME_PLUGIN_LOCAL, Define::DISKNAME_PLUGIN_SYNC] as $disk) {
            try {
                Storage::disk($disk)->deleteDirectory(static::NAME);
            } catch (\Throwable $e) {
                // not there
            }
        }
        CustomColumnTypes::reset(false);
        parent::tearDown();
    }

    protected function zip(): string
    {
        $name = static::NAME;
        $path = $this->dir . '/' . $name . '.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('Plugin.php', "<?php\nnamespace App\\Plugins\\{$name};\n\nuse Exceedone\\Exment\\Services\\Plugin\\PluginColumnBase;\n\n"
            . "class Plugin extends PluginColumnBase\n{\n    public function columnTypes(): array\n    {\n"
            . "        return ['sample_color' => ['class' => ColorItem::class, 'label' => ['ja' => '色', 'en' => 'Color'], 'icon' => 'fa-paint-brush']];\n    }\n}\n");
        $zip->addFromString('ColorItem.php', "<?php\nnamespace App\\Plugins\\{$name};\n\nuse Exceedone\\Exment\\ColumnItems\\CustomColumns\\Text;\n\n"
            . "class ColorItem extends Text\n{\n    protected function _text(\$v)\n    {\n        return is_null(\$v) ? null : strtoupper(strval(\$v));\n    }\n}\n");
        $zip->addFromString('config.json', strval(json_encode([
            'plugin_name' => $name, 'uuid' => '6f1f0d2e-6b9b-4f53-9c5f-0d3e8a2b7c41', 'plugin_view_name' => 'Test column sample',
            'description' => 'a column type for the test', 'author' => 'Exceed One', 'version' => '1.0.0', 'plugin_type' => 'column', 'uri' => 'test_column_sample',
        ])));
        $zip->close();
        return $path;
    }

    public function testAColumnPluginRegistersItsTypeAndItsColumnsKeepTheirValues(): void
    {
        session()->forget('errorMess');
        PluginInstaller::uploadPlugin(new \Illuminate\Http\UploadedFile($this->zip(), static::NAME . '.zip', 'application/zip', null, true));
        $plugin = Plugin::query()->where('plugin_name', static::NAME)->first();
        $this->assertNotNull($plugin, strval(session('errorMess')));
        $this->assertTrue($plugin->matchPluginType(\Exceedone\Exment\Enums\PluginType::COLUMN));
        System::clearCache();
        CustomColumnTypes::reset(false);

        // registered when the types are first needed
        $this->assertTrue(CustomColumnTypes::has('sample_color'));
        $this->assertSame('fa-paint-brush', \Exceedone\Exment\Enums\ColumnType::getFontAwesomeClass('sample_color'));

        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $column = new CustomColumn();
        $column->forceFill([
            'suuid' => short_uuid(), 'custom_table_id' => $table->id, 'column_name' => 'sample_color', 'column_view_name' => 'Color',
            'column_type' => 'sample_color', 'options' => [],
        ])->save();
        System::clearCache();
        $column = CustomColumn::getEloquent($column->id);
        $this->assertSame('App\\Plugins\\' . static::NAME . '\\ColorItem', get_class($column->column_item));
        $value = $table->getValueModel();
        $value->setValue('text', 'kept');
        $value->setValue('sample_color', '#ff8800<b>');
        $value->save();
        $html = strval($column->column_item->setCustomValue($value)->html());
        $this->assertStringContainsString('#FF8800', $html);
        $this->assertStringNotContainsString('<B>', $html, 'shown escaped');

        // the plugin stopped: the type is no longer offered, the value stays
        $plugin->active_flg = false;
        $plugin->save();
        System::clearCache();
        CustomColumnTypes::reset(false);
        \Exceedone\Exment\ColumnItems\CustomItem::$availableFields = array_diff_key(\Exceedone\Exment\ColumnItems\CustomItem::$availableFields, ['sample_color' => true]);
        $this->assertFalse(CustomColumnTypes::has('sample_color'));
        $this->assertArrayNotHasKey('sample_color', \Exceedone\Exment\Enums\ColumnType::labels());
        $row = $table->getValueModel()->query()->where('id', $value->id)->first();
        $this->assertNotNull($row);
        $this->assertSame('#ff8800<b>', array_get((array)$row->value, 'sample_color'));
    }
}
