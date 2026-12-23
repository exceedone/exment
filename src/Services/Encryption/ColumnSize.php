<?php

namespace Exceedone\Exment\Services\Encryption;

use Illuminate\Database\Connection;

/**
 * Whether a text fits a column of the database: an encrypted text is longer than the plain one, and a database that is
 * not strict cuts it off without an error (it could not be read any more then). Read from the database, as a site may
 * have made the column larger.
 */
class ColumnSize
{
    /** @var array<string, array{chars: int, bytes: int}>|null */
    protected ?array $sizes = null;

    public function __construct(protected Connection $connection, protected string $table)
    {
    }

    public function fits(string $column, string $text): bool
    {
        $size = $this->sizes()[$column] ?? null;
        // bytes, not characters: the size of TEXT is in bytes
        return $size === null || (strlen($text) <= $size['bytes'] && mb_strlen($text) <= $size['chars']);
    }

    /**
     * @return array<string, array{chars: int, bytes: int}> only the columns with a size
     */
    protected function sizes(): array
    {
        if ($this->sizes === null) {
            $this->sizes = [];
            if (in_array($this->connection->getDriverName(), ['mysql', 'mariadb'], true)) {
                $columns = $this->connection->select(
                    'select column_name as c, character_maximum_length as chars, character_octet_length as bytes from information_schema.columns where table_schema = database() and table_name = ? and character_octet_length is not null',
                    [$this->connection->getTablePrefix() . $this->table]
                );
                foreach ($columns as $column) {
                    $this->sizes[strval($column->c)] = ['chars' => intval($column->chars), 'bytes' => intval($column->bytes)];
                }
            }
        }
        return $this->sizes;
    }
}
