<?php

namespace Exceedone\Exment\Tests\Support;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\PublicValueResolver;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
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
     * Write values into the database without the model (no event, no rule, no revision): each column by its path, as a
     * plugin writes it. On a table without the JSON copy it reaches the typed column (Database\Query\WritesValuePaths); a
     * value the column cannot hold is refused there. Never the whole "value" read and written back: on such a table it
     * does not hold the single-valued columns, and a write that leaves them out is refused (#3395).
     *
     * @param array<string, mixed> $values column name => value as the JSON holds it
     */
    protected function writeStoredValues(CustomTable $table, int $id, array $values): void
    {
        $update = [];
        foreach ($values as $name => $value) {
            $update["value->$name"] = $value;
        }
        DB::table(getDBTableName($table))->where('id', $id)->update($update);
    }

    /** The key to compare a column with a stored value in a query (value->name, or the typed column). */
    protected function storedKey(CustomTable $table, string $name): string
    {
        return ValueKey::of($table, $name);
    }
}
