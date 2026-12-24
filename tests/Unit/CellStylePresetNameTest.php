<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\CellStylePreset;

/**
 * A shipped preset is stored with its name in the language of the install. It is shown in the
 * language of the user while the name is still one Exment gave it; a name an administrator
 * changed, and a preset made by hand, are shown as stored. Nothing is saved.
 */
class CellStylePresetNameTest extends UnitTestBase
{
    protected function preset(string $suuid, string $name): CellStylePreset
    {
        $preset = new CellStylePreset();
        $preset->suuid = $suuid;
        $preset->preset_name = $name;
        return $preset;
    }

    /**
     * @param callable(): void $callback
     */
    protected function inLocale(string $locale, callable $callback): void
    {
        $current = app()->getLocale();
        app()->setLocale($locale);
        try {
            $callback();
        } finally {
            app()->setLocale($current);
        }
    }

    public function testAShippedPresetInTheLanguageOfTheUser(): void
    {
        $ja = strval(trans('exment::exment.cell_style_preset.builtins.status_pill', [], 'ja'));
        $en = strval(trans('exment::exment.cell_style_preset.builtins.status_pill', [], 'en'));
        $this->assertNotSame($ja, $en);

        $preset = $this->preset(CellStylePreset::BUILTIN_PREFIX . 'status_pill', $ja);
        $this->inLocale('en', function () use ($preset, $en) {
            $this->assertSame($en, $preset->shownName());
            $this->assertSame($en, $preset->definition()['name']);
        });
        $this->inLocale('ja', function () use ($preset, $ja) {
            $this->assertSame($ja, $preset->shownName());
        });

        // stored in English (a site installed in English), shown in Japanese
        $preset = $this->preset(CellStylePreset::BUILTIN_PREFIX . 'status_pill', $en);
        $this->inLocale('ja', function () use ($preset, $ja) {
            $this->assertSame($ja, $preset->shownName());
        });
    }

    public function testANameSomebodyGaveIsKept(): void
    {
        // a shipped preset renamed by an administrator
        $preset = $this->preset(CellStylePreset::BUILTIN_PREFIX . 'status_pill', '受注の状態');
        $this->inLocale('en', function () use ($preset) {
            $this->assertSame('受注の状態', $preset->shownName());
        });

        // a preset made by hand, even with the name of a shipped one
        $ja = strval(trans('exment::exment.cell_style_preset.builtins.status_pill', [], 'ja'));
        $preset = $this->preset('abcdefghij0123456789', $ja);
        $this->inLocale('en', function () use ($preset, $ja) {
            $this->assertSame($ja, $preset->shownName());
        });
    }
}
