<?php

namespace Exceedone\Exment\Tests\Support;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\Projection;
use Exceedone\Exment\Services\Storage\PublicValueResolver;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\Storage\ValueKey;
use Illuminate\Support\Facades\DB;

/**
 * What is stored of a record, and a value written past Exment (as an older version or an administrator left it), on
 * every kind of table: the JSON column, or the typed columns of a table without the JSON copy. A test that reads or
 * writes the column "value" by itself proves nothing on such a table.
 */
trait StoredValues
{
    /**
     * The stored values: column name => value as the JSON holds it (an encrypted one stays encrypted); a column without
     * a value is left out.
     *
     * @return array<string, mixed>
     */
    protected function storedValues(CustomTable $table, int $id): array
    {
        $row = (array)DB::table(getDBTableName($table))->where('id', $id)->first();
        if (ShadowlessQuery::appliesTo($table)) {
            return array_merge((array)json_decode(strval($row['value'] ?? ''), true), PublicValueResolver::copyOfStored($table, $row));
        }
        return (array)json_decode(strval($row['value'] ?? ''), true);
    }

    /** Everything the row holds, as one text: to check that something is nowhere in it. */
    protected function storedRowText(CustomTable $table, int $id): string
    {
        return strval(json_encode((array)DB::table(getDBTableName($table))->where('id', $id)->first(), JSON_UNESCAPED_UNICODE));
    }

    /**
     * Write values into the database without Exment (no event, no rule, no revision).
     *
     * @param array<string, mixed> $values column name => value as the JSON holds it
     */
    protected function writeStoredValues(CustomTable $table, int $id, array $values): void
    {
        $query = DB::table(getDBTableName($table))->where('id', $id);
        $row = (array)(clone $query)->first();
        if (!TableStorage::fromModel($table)->readsPhysical()) {
            $query->update(['value' => json_encode(array_merge((array)json_decode(strval($row['value'] ?? ''), true), $values))]);
            return;
        }
        $this->assertTrue(ShadowlessQuery::appliesTo($table), 'a JSON table, or one without the JSON copy');
        $update = [];
        $json = (array)json_decode(strval($row['value'] ?? ''), true);
        foreach ($values as $name => $value) {
            $column = CustomColumn::getEloquent($name, $table);
            $this->assertInstanceOf(CustomColumn::class, $column, $name);
            $projection = Projection::ofColumn($column, [$name => $value]);
            $this->assertSame([], $projection->original(), "$name: the typed column holds the value as it is");
            if ($projection->typed() === []) {
                $json[$name] = $value; // a column of several values stays in the JSON
                $update['value'] = json_encode($json);
            }
            $update = array_merge($update, $projection->typed());
        }
        $query->update($update);
    }

    /** The key to compare a column with a stored value in a query (value->name, or the typed column). */
    protected function storedKey(CustomTable $table, string $name): string
    {
        return ValueKey::of($table, $name);
    }
}
