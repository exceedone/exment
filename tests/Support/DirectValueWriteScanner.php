<?php

namespace Exceedone\Exment\Tests\Support;

/**
 * Finds the code that writes the rows of a custom value table around the save of CustomValue (8.0, typed columns):
 * such a write changes the JSON `value` and leaves the typed columns as they were (or the other way round), unless it
 * goes through the code that keeps both (StorageBulkWrite, ValueBulkWriter, the conversion). Used by
 * DirectValueWriteScanTest: every finding must be in the allowlist with its reason.
 *
 * It reads the PHP tokens (comments left out) and cuts the code into statements (at ";" and at the braces of blocks,
 * never inside parentheses). A closure inside a statement is left in it as "{}" (so a chain such as
 * DB::table($t)->where(function ($q) {...})->update([...]) stays one statement) and its own statements are read apart.
 *
 *  - db-table-write    DB::table() / ->table() of a custom value table (getDBTableName(), "exm__", a variable set from
 *                      them or named like $dbTable / $db_table_name), or a query variable made from one, then
 *                      ->insert / insertOrIgnore / insertGetId / insertUsing / update / upsert / updateOrInsert
 *  - value-model-mass  ->getValueModel() / ->getValueQuery() ... ->update / upsert / insert (a mass write of Eloquent:
 *                      no model events, so no typed column)
 *  - value-key-update  ->update([ 'value' ... ]) / ->update([ 'value->x' ... ]) / ->update([ ...jsonValuePath(...) ])
 *  - json-function     JSON_SET / JSON_REPLACE / JSON_INSERT / JSON_REMOVE / JSON_MODIFY in a string of the statement
 *  - raw-update        an SQL "update <table> set ..." or "insert into ..." in the strings of the statement
 *  - where-raw-update  ->whereRaw(...) ... ->update( on a custom value table (a mass update by a raw condition)
 *
 * A finding is keyed by the file, the class::method around it and the kind (never a line number); the allowlist
 * gives how many of that key are known.
 */
class DirectValueWriteScanner
{
    public const KINDS = ['db-table-write', 'value-model-mass', 'value-key-update', 'json-function', 'raw-update', 'where-raw-update'];

    private const WRITE = '->(?:insert|insertOrIgnore|insertGetId|insertUsing|update|upsert|updateOrInsert)\(';

    /**
     * @param string $root the folder the paths of the findings are relative to
     * @param array<int, string> $dirs the folders (under $root) to scan
     * @return array<int, array{file: string, function: string, kind: string, statement: string}>
     */
    public function scan(string $root, array $dirs): array
    {
        $root = rtrim($root, '/\\');
        $findings = [];
        foreach ($dirs as $dir) {
            $base = $root . DIRECTORY_SEPARATOR . $dir;
            if (!is_dir($base)) {
                continue;
            }
            $files = [];
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $path => $file) {
                $path = strval($path);
                // the texts of the languages are words, not code
                if (is_file($path) && strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'php'
                    && strpos(str_replace('\\', '/', $path), '/resources/lang/') === false) {
                    $files[] = $path;
                }
            }
            sort($files);
            foreach ($files as $path) {
                $relative = str_replace('\\', '/', substr($path, strlen($root) + 1));
                $code = file_get_contents($path);
                if (!is_string($code)) {
                    continue;
                }
                foreach ($this->scanCode($code) as $finding) {
                    $findings[] = ['file' => $relative] + $finding;
                }
            }
        }
        return $findings;
    }

    /**
     * @return array<int, array{function: string, kind: string, statement: string}>
     */
    public function scanCode(string $code): array
    {
        $findings = [];
        // per function: the variables that hold the name of a custom value table, and the queries made from one
        $tableVars = [];
        $queryVars = [];
        foreach ($this->statements($code) as [$function, $text, $strings]) {
            $tableVars[$function] = $tableVars[$function] ?? [];
            $queryVars[$function] = $queryVars[$function] ?? [];
            foreach ($this->kindsOf($text, $strings, $tableVars[$function], $queryVars[$function]) as $kind) {
                $findings[] = ['function' => $function, 'kind' => $kind, 'statement' => self::short($text)];
            }
        }
        return $findings;
    }

    private static function short(string $text): string
    {
        return strlen($text) > 200 ? substr($text, 0, 200) . '...' : $text;
    }

    /**
     * The kinds of one statement; remembers the variables it sets.
     *
     * @param array<string, bool> $tableVars
     * @param array<string, bool> $queryVars
     * @return array<int, string>
     */
    private function kindsOf(string $text, string $strings, array &$tableVars, array &$queryVars): array
    {
        // a variable set to the name of a custom value table
        if (preg_match('/^\$(\w+)=(?:\(?strval\()?(?:\\\\?getDBTableName\(|\$\w+->getDBTableName\(|.*->getValueModel\(\)->getTable\(\)|[\'"]exm__|Sources::table\()/', $text, $m) === 1) {
            $tableVars[$m[1]] = true;
        }
        $customTable = $this->customTableRef($text, array_keys($tableVars));
        $write = preg_match('/' . self::WRITE . '/', $text) === 1;
        // a query variable made from a custom value table, written later
        if (!$write && $customTable && preg_match('/^\$(\w+)=/', $text, $m) === 1) {
            $queryVars[$m[1]] = true;
        }
        $fromQueryVar = $this->startsWithVar($text, array_keys($queryVars));
        $kinds = [];
        if ($write && ($customTable || $fromQueryVar)) {
            $kinds[] = 'db-table-write';
        }
        if (preg_match('/->(?:getValueModel|getValueQuery)\([^;]*' . self::WRITE . '/', $text) === 1) {
            $kinds[] = 'value-model-mass';
        }
        if (preg_match('/->update\(\[[^\]]*?(?:[\'"]value(?:[\'"]|->)|jsonValuePath\()/', $text) === 1) {
            $kinds[] = 'value-key-update';
        }
        if (preg_match('/\bJSON_(?:SET|REPLACE|INSERT|REMOVE|MODIFY)\s*\(/i', $strings) === 1) {
            $kinds[] = 'json-function';
        }
        // the strings are joined by NUL: "update <table> set <column>=" in one string, or in pieces ("update " . $t . " set " . $c)
        if (preg_match('/\bupdate\s+\S+\s+set\s+(?:[^\s=]+\s*=|\x00)/i', $strings) === 1 || preg_match('/\binsert\s+into\s/i', $strings) === 1) {
            $kinds[] = 'raw-update';
        }
        if (($customTable || $fromQueryVar) && preg_match('/->whereRaw\(.*->update\(/', $text) === 1) {
            $kinds[] = 'where-raw-update';
        }
        return $kinds;
    }

    /**
     * @param array<int, string> $tableVars
     */
    private function customTableRef(string $text, array $tableVars): bool
    {
        if (preg_match('/table\((?:\\\\?getDBTableName\(|\$\w+->getDBTableName\(|[\'"]exm__|[^()]*->getValueModel\(\)->getTable\(\))/', $text) === 1) {
            return true;
        }
        // table($x), table("$x as alias")
        if (preg_match_all('/table\((?:"\{?)?\$(\w+)/', $text, $m) > 0) {
            foreach ($m[1] as $name) {
                if (in_array($name, $tableVars, true) || preg_match('/^db_?table(_?name)?$/i', $name) === 1) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param array<int, string> $vars
     */
    private function startsWithVar(string $text, array $vars): bool
    {
        foreach ($vars as $var) {
            if (preg_match('/^(?:\$\w+(?:\[[^\]]*\])?\+?=|return)?\(?(?:\(int\)|\(clone)?\$' . preg_quote($var, '/') . '\)?->/', $text) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * The statements of the code: [class::method, the code without blanks around symbols, the text of its strings
     * (joined by NUL)]. A closure inside a statement is left as "{}" in it, and its own statements come on their own.
     *
     * @return array<int, array{0: string, 1: string, 2: string}>
     */
    public function statements(string $code): array
    {
        $tokens = token_get_all($code);
        $out = [];
        // one buffer per level of braces inside parentheses (closures): [text, strings, parentheses]
        $levels = [['', '', 0]];
        // the braces: what each one opened (a class, a function, a block, a closure, or "{$" in a string)
        $stack = [];
        $class = '';
        $function = '';
        $pendingClass = null;
        $pendingFunction = null;
        $expectName = null;
        $previous = null;
        $emit = function (string $class, string $function) use (&$out, &$levels) {
            $level = count($levels) - 1;
            $text = self::normalize($levels[$level][0]);
            if ($text !== '') {
                $out[] = [($class !== '' ? $class : '(file)') . '::' . ($function !== '' ? $function : '(body)'), $text, $levels[$level][1]];
            }
            $levels[$level][0] = '';
            $levels[$level][1] = '';
        };
        foreach ($tokens as $token) {
            $top = count($levels) - 1;
            if (is_array($token)) {
                [$id, $value] = $token;
                if ($id === T_COMMENT || $id === T_DOC_COMMENT) {
                    continue;
                }
                if ($id === T_WHITESPACE) {
                    $levels[$top][0] .= ' ';
                    continue;
                }
                $after = $previous;
                $previous = $id;
                if ($after === T_DOUBLE_COLON || $after === T_OBJECT_OPERATOR) {
                    // Foo::class, $x->function: not a declaration
                } elseif (in_array($id, [T_CLASS, T_TRAIT, T_INTERFACE, T_ENUM], true)) {
                    $expectName = 'class';
                } elseif ($id === T_FUNCTION) {
                    $expectName = 'function';
                } elseif ($id === T_STRING && $expectName !== null) {
                    if ($expectName === 'class') {
                        $pendingClass = $value;
                    } else {
                        $pendingFunction = $value;
                    }
                    $expectName = null;
                }
                if ($id === T_CONSTANT_ENCAPSED_STRING) {
                    $levels[$top][1] .= "\0" . substr($value, 1, -1);
                } elseif ($id === T_ENCAPSED_AND_WHITESPACE) {
                    $levels[$top][1] .= "\0" . $value;
                }
                if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                    // "{$x}" in a string: closed by "}", not a block
                    $stack[] = 'string';
                }
                $levels[$top][0] .= $value;
                continue;
            }
            // a single character
            $previous = $token;
            if ($token === '(' || $token === '[') {
                $levels[$top][2]++;
                // "function (" of a closure, "new class (" of an anonymous class: no name
                $expectName = null;
            } elseif ($token === ')' || $token === ']') {
                $levels[$top][2] = max(0, $levels[$top][2] - 1);
            }
            $paren = $levels[$top][2];
            if ($token === '{') {
                if ($pendingClass !== null && $paren === 0) {
                    $emit($class, $function);
                    $stack[] = ['class', $class];
                    $class = $pendingClass;
                    $pendingClass = null;
                    continue;
                }
                if ($pendingFunction !== null && $paren === 0) {
                    $emit($class, $function);
                    $stack[] = ['function', $function];
                    $function = $pendingFunction;
                    $pendingFunction = null;
                    continue;
                }
                if ($paren === 0) {
                    // a block (if, foreach, ...): the statement before it ends
                    $emit($class, $function);
                    $stack[] = 'block';
                    continue;
                }
                // a closure in a statement: "{}" in it, its body on a level of its own
                $levels[$top][0] .= '{}';
                $stack[] = 'closure';
                $levels[] = ['', '', 0];
                continue;
            }
            if ($token === '}') {
                $open = array_pop($stack);
                if (is_array($open)) {
                    $emit($class, $function);
                    if ($open[0] === 'class') {
                        $class = $open[1];
                    } else {
                        $function = $open[1];
                    }
                    continue;
                }
                if ($open === 'closure') {
                    $emit($class, $function);
                    if (count($levels) > 1) {
                        array_pop($levels);
                    }
                    continue;
                }
                if ($open === 'block') {
                    $emit($class, $function);
                    continue;
                }
                $levels[$top][0] .= '}';
                continue;
            }
            if ($token === ';') {
                // an abstract method or one of an interface: no body
                $pendingFunction = null;
                if ($paren === 0) {
                    $emit($class, $function);
                    continue;
                }
            }
            $levels[$top][0] .= $token;
        }
        while (count($levels) > 0) {
            $emit($class, $function);
            array_pop($levels);
        }
        return $out;
    }

    /** No blanks around the symbols: the patterns match the tokens, not the layout. */
    private static function normalize(string $text): string
    {
        $text = trim((string)preg_replace('/\s+/', ' ', $text));
        $text = (string)preg_replace('/\s*(->|::|\(|\)|\[|\]|,|=>|=|\.)\s*/', '$1', $text);
        return $text;
    }
}
