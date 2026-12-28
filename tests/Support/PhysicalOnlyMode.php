<?php

namespace Exceedone\Exment\Tests\Support;

/**
 * The tests listed in PhysicalOnlyTests, when the tables of the tests have no JSON copy: skipped with the reason, or
 * (a known fault of Exment) run and shown as incomplete - and failed when they pass, so that the list stays true.
 *
 * @mixin \PHPUnit\Framework\TestCase
 */
trait PhysicalOnlyMode
{
    /**
     * @param array<mixed> $testArguments
     */
    protected function invokeTestMethod(string $methodName, array $testArguments): mixed
    {
        $form = PhysicalOnlyTests::form();
        if ($form === null) {
            return parent::invokeTestMethod($methodName, $testArguments);
        }
        $name = $this->nameWithDataSet();
        foreach ([PhysicalOnlyTests::jsonOnly(), PhysicalOnlyTests::toAdapt()] as $list) {
            $reason = PhysicalOnlyTests::reason($list, $form, static::class, $name);
            if ($reason !== null) {
                $this->markTestSkipped("no JSON copy ($form): $reason");
            }
        }
        $fault = PhysicalOnlyTests::reason(PhysicalOnlyTests::knownFaults(), $form, static::class, $name);
        if ($fault === null) {
            return parent::invokeTestMethod($methodName, $testArguments);
        }
        try {
            parent::invokeTestMethod($methodName, $testArguments);
        } catch (\PHPUnit\Framework\SkippedTest $ex) {
            throw $ex;
        } catch (\Throwable $ex) {
            $this->markTestIncomplete("KNOWN FAULT without the JSON copy ($form): $fault\n" . mb_substr($ex->getMessage(), 0, 500));
        }
        $this->fail("$name passes now without the JSON copy: take it off PhysicalOnlyTests::knownFaults() ($fault)");
    }
}
