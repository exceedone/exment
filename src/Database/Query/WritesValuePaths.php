<?php

namespace Exceedone\Exment\Database\Query;

use Exceedone\Exment\Services\Storage\ValuePath;

/**
 * The writes of a query that name a single-valued column by its JSON path (`update(['value->code' => 'A-1'])`) on a table whose JSON keeps no copy of the single-valued columns: written to the
 * typed columns (ValuePath). Every other write is the one of Laravel. An insert is not looked at.
 *
 * @mixin \Illuminate\Database\Query\Builder
 */
trait WritesValuePaths
{
    /**
     * @param array<mixed> $values
     * @return int
     */
    public function update(array $values)
    {
        $split = $this->writesValue($values) ? ValuePath::update($this, $values) : null;
        if ($split === null) {
            return parent::update($values);
        }
        return (int)ValuePath::write($split[0], fn () => parent::update($values), fn () => parent::update($split[1]));
    }

    /**
     * Whether an update names `value` (every update comes here: only the names are looked at).
     *
     * @param array<mixed> $values
     */
    private function writesValue(array $values): bool
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && str_contains($key, 'value->')) {
                return true;
            }
        }
        return false;
    }
}
