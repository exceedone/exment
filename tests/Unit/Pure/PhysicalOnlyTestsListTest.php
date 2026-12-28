<?php

namespace Exceedone\Exment\Tests\Unit\Pure;

use Exceedone\Exment\Tests\Support\PhysicalOnlyMode;
use Exceedone\Exment\Tests\Support\PhysicalOnlyTests;

/**
 * PhysicalOnlyTests (the tests that do not count on tables without the JSON copy): every test named there exists, is
 * in one list only, and is of a class that reads the lists. A test that was renamed would otherwise run again without
 * anybody knowing why it is red, or its line would stay for ever.
 */
class PhysicalOnlyTestsListTest extends PureTestBase
{
    public function testEveryTestOfTheListsExists(): void
    {
        $wrong = [];
        $seen = [];
        foreach (['jsonOnly', 'toAdapt', 'knownFaults'] as $kind) {
            foreach (PhysicalOnlyTests::$kind() as $form => $reasons) {
                $this->assertContains($form, [PhysicalOnlyTests::FORCED, PhysicalOnlyTests::NEW_SITE]);
                foreach ($reasons as $reason => $classes) {
                    $this->assertNotSame('', trim(strval($reason)));
                    foreach ($classes as $short => $names) {
                        $class = 'Exceedone\\Exment\\Tests\\' . $short;
                        if (!class_exists($class)) {
                            $wrong[] = "$kind: there is no class $short";
                            continue;
                        }
                        if (!in_array(PhysicalOnlyMode::class, class_uses_recursive($class), true)) {
                            $wrong[] = "$kind: $short does not read the lists (PhysicalOnlyMode)";
                        }
                        foreach ($names as $name) {
                            $method = (string)preg_replace('/ with data set .*$/s', '', $name);
                            if (!method_exists($class, $method)) {
                                $wrong[] = "$kind: there is no $short::$method";
                            }
                            if (isset($seen["$form $short::$name"])) {
                                $wrong[] = "$short::$name is in the lists twice ($form)";
                            }
                            $seen["$form $short::$name"] = true;
                        }
                    }
                }
            }
        }
        $this->assertSame([], $wrong);
    }

    public function testATestIsFoundByItsNameAndByOneOfItsDataSets(): void
    {
        $list = ['forced' => ['why' => ['Unit\\FooTest' => ['testA', 'testB with data set "x"']]]];
        $class = 'Exceedone\\Exment\\Tests\\Unit\\FooTest';
        $this->assertSame('why', PhysicalOnlyTests::reason($list, 'forced', $class, 'testA'));
        $this->assertSame('why', PhysicalOnlyTests::reason($list, 'forced', $class, 'testA with data set "y"'));
        $this->assertSame('why', PhysicalOnlyTests::reason($list, 'forced', $class, 'testB with data set "x"'));
        $this->assertNull(PhysicalOnlyTests::reason($list, 'forced', $class, 'testB with data set "y"'));
        $this->assertNull(PhysicalOnlyTests::reason($list, 'new_site', $class, 'testA'));
        $this->assertNull(PhysicalOnlyTests::reason($list, 'forced', $class . 's', 'testA'));
    }
}
