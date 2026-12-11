<?php

namespace Exceedone\Exment\Tests;

/**
 * For a test that changes the static registrations (CoreExtensions, ScreenExtensions,
 * TablePolicy ...): remember them before, and put back exactly what was there after, in place
 * of a reset that would also forget what an application built on Exment registered when it
 * booted (its system settings, menus, screens, policies).
 */
trait KeepsRegistrations
{
    /** @var array<class-string, array<string, mixed>> what rememberRegistrations() gave in setUp() */
    protected array $registrations = [];

    /**
     * The static properties of these classes, as they are now.
     *
     * @param array<class-string, array<int, string>|null> $classes class => the names of its
     *        properties (null: all the static properties the class declares itself)
     * @return array<class-string, array<string, mixed>>
     */
    protected function rememberRegistrations(array $classes): array
    {
        $snapshot = [];
        foreach ($classes as $class => $names) {
            $reflection = new \ReflectionClass($class);
            foreach ($reflection->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
                if ($property->getDeclaringClass()->getName() !== $reflection->getName()) {
                    continue;
                }
                if (!is_null($names) && !in_array($property->getName(), $names, true)) {
                    continue;
                }
                $snapshot[$class][$property->getName()] = $property->getValue();
            }
        }
        return $snapshot;
    }

    /**
     * Put back what rememberRegistrations() gave.
     *
     * @param array<class-string, array<string, mixed>> $snapshot
     */
    protected function putBackRegistrations(array $snapshot): void
    {
        foreach ($snapshot as $class => $values) {
            foreach ($values as $name => $value) {
                (new \ReflectionProperty($class, $name))->setValue(null, $value);
            }
        }
    }
}
