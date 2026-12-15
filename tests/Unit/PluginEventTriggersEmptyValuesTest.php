<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Controllers\PluginController;

/**
 * Saving the settings of a plugin with events: the empty inputs of "event_triggers" arrive as
 * null. They were removed with array_filter(..., 'strlen'), and strlen(null) is deprecated.
 * PluginController::withoutEmptyValues() removes null and '' without measuring them.
 */
class PluginEventTriggersEmptyValuesTest extends UnitTestBase
{
    public function testNullAndEmptyStringAreRemovedAndKeysAreKept(): void
    {
        $this->assertSame(
            [0 => 'saved', 3 => 'deleted'],
            $this->filter(['saved', null, '', 'deleted'])
        );
    }

    public function testZeroStays(): void
    {
        $this->assertSame(['0', 0, 'saved'], $this->filter(['0', 0, 'saved']));
    }

    public function testOnlyEmptyValuesGiveAnEmptyArray(): void
    {
        $this->assertSame([], $this->filter([null, '']));
    }

    /**
     * Calls the filter and fails on any notice of PHP ("Passing null to parameter ... is deprecated").
     *
     * @param array<mixed> $values
     * @return array<mixed>
     */
    protected function filter(array $values): array
    {
        $notices = [];
        set_error_handler(function (int $no, string $message) use (&$notices) {
            $notices[] = $message;

            return true;
        });
        try {
            $result = PluginController::withoutEmptyValues($values);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $notices);

        return $result;
    }
}
