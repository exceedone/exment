<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Services\Plugin\PluginInstaller;
use Exceedone\Exment\Services\Storage\NewTableStorage;
use Exceedone\Exment\Tests\DatabaseTransactions;

/**
 * The installer keeps what the config.json of a plugin says of the storage of the tables it creates
 * ("storage_column_ready", "storage_mode"), so that the tables its code creates later (its setup, its upgrade)
 * follow it (NewTableStorage::forCallingPlugin). A version that no longer says it takes it away.
 */
class PluginInstallerStorageReadyTest extends UnitTestBase
{
    use DatabaseTransactions;

    protected const UUID = '3257c0de-8000-4a6d-8f3e-2b1c0d9e8f71';

    public function testTheFlagIsKept(): void
    {
        $plugin = $this->prepareData(['storage_column_ready' => true]);
        $this->assertTrue($plugin->getOption('storage_column_ready'));
        $this->assertSame(NewTableStorage::SITE_DEFAULT, NewTableStorage::forPluginConfig((array)$plugin->options));
    }

    public function testTheOptOutIsKept(): void
    {
        $plugin = $this->prepareData(['storage_column_ready' => true, 'storage_mode' => 'json']);
        $this->assertSame('json', $plugin->getOption('storage_mode'));
        $this->assertSame(\Exceedone\Exment\Enums\StorageMode::JSON, NewTableStorage::forPluginConfig((array)$plugin->options));
    }

    public function testAnUpdateWithoutTheFlagTakesItAway(): void
    {
        $this->prepareData(['storage_column_ready' => true])->save();

        $updated = $this->prepareData([], '1.1.0');
        $this->assertTrue($updated->exists);
        $updated->save();
        $updated = Plugin::query()->whereKey($updated->id)->first();
        $this->assertInstanceOf(Plugin::class, $updated);
        $this->assertNull($updated->getOption('storage_column_ready'));
        $this->assertSame(\Exceedone\Exment\Enums\StorageMode::JSON, NewTableStorage::forPluginConfig((array)$updated->options));
    }

    /**
     * @param array<string, mixed> $more
     */
    private function prepareData(array $more, string $version = '1.0.0'): Plugin
    {
        $method = new \ReflectionMethod(PluginInstaller::class, 'prepareData');
        $plugin = $method->invoke(null, array_merge([
            'plugin_name' => 'TestPluginStorageReady',
            'uuid' => static::UUID,
            'plugin_view_name' => 'Plugin storage ready',
            'description' => 'storage_column_ready',
            'author' => 'Exment',
            'version' => $version,
            'plugin_type' => 'page',
        ], $more));
        $this->assertInstanceOf(Plugin::class, $plugin);

        return $plugin;
    }
}
