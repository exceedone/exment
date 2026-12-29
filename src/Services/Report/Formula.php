<?php

namespace Exceedone\Exment\Services\Report;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use InvalidArgumentException;

/** Only data, operators and the functions below can enter the expression tree. */
final class Formula
{
    public const FUNCTIONS = [
        'SUM' => 1, 'AVG' => 1, 'COUNT' => 1, 'COUNTDISTINCT' => 1, 'MIN' => 1, 'MAX' => 1,
        'ROUND' => 2, 'ROUNDUP' => 2, 'ROUNDDOWN' => 2, 'FLOOR' => 1, 'CEILING' => 1, 'ABS' => 1, 'MOD' => 2, 'POWER' => 2,
        'IF' => 3, 'IFS' => -2, 'AND' => -1, 'OR' => -1, 'NOT' => 1, 'ISNULL' => 1, 'COALESCE' => -1, 'SWITCH' => -3,
        'SUMIF' => 3, 'COUNTIF' => 2, 'CONCAT' => -1, 'LEFT' => 2, 'RIGHT' => 2, 'MID' => 3, 'LEN' => 1,
        'REPLACE' => 4, 'TRIM' => 1, 'UPPER' => 1, 'LOWER' => 1, 'SUBSTITUTE' => 3,
        'TODAY' => 0, 'NOW' => 0, 'YEAR' => 1, 'MONTH' => 1, 'DAY' => 1, 'DATE' => 3, 'DATEDIFF' => 2, 'DATEADD' => 2,
        'EOMONTH' => 2, 'WEEKDAY' => 1, 'PAGE' => 0, 'TOTALPAGES' => 0, 'ROWNUMBER' => 0,
        'GROUPSUM' => 1, 'GROUPCOUNT' => 1, 'PAGESUM' => 1, 'RUNNINGSUM' => 1, 'PREVIOUS' => 1, 'NEXT' => 1,
    ];

    private const PRIORITY = ['=' => 1, '<>' => 1, '<' => 1, '>' => 1, '>=' => 1, '<=' => 1, '+' => 2, '-' => 2, '*' => 3, '/' => 3];

    private int $index = 0;
    private int $steps = 0;
    /** @var list<string> */
    private array $tokens = [];
    /** @var list<string> */
    public array $fields = [];
    /** @var array<mixed> */
    private array $tree;

    public function __construct(string $source)
    {
        $source = trim($source);
        $this->check(strlen($source) <= 2048);
        for ($offset = 0; $offset < strlen($source); $offset += strlen($match[0])) {
            $this->check(preg_match('/\G\s*(\[[^\[\]\r\n]+\](?:\.\[[^\[\]\r\n]+\])*|"(?:[^"]|"")*"|[0-9]+(?:\.[0-9]+)?|[a-zA-Z]+|<>|<=|>=|[()+*\/,=<>-])/u', $source, $match, 0, $offset) === 1);
            $this->tokens[] = $match[1];
        }
        $this->check(count($this->tokens) <= 256);
        $this->tree = $this->parse(0, 0);
        $this->check($this->index === count($this->tokens));
    }

    /** @phpstan-assert true $ok */
    private function check(bool $ok): void
    {
        if (!$ok) {
            throw new InvalidArgumentException((string)($this->index + 1));
        }
    }

    private function peek(): string
    {
        return $this->tokens[$this->index] ?? '';
    }

    /** @return array<mixed> */
    private function parse(int $priority, int $depth): array
    {
        $this->check($depth < 24 && $this->peek() !== '');
        $token = $this->tokens[$this->index++];
        $name = strtoupper($token);
        if ($token[0] === '[') {
            $key = str_replace('].[', '.', substr($token, 1, -1));
            $this->fields[] = $key;
            $node = ['field', $key];
        } elseif ($token[0] === '"') {
            $node = ['value', str_replace('""', '"', substr($token, 1, -1))];
        } elseif (is_numeric($token)) {
            $node = ['value', (string)self::number($token)];
        } elseif ($token === '-') {
            $node = ['-', ['value', '0'], $this->parse(4, $depth + 1)];
        } elseif ($token === '(') {
            $node = $this->parse(0, $depth + 1);
            $this->check($this->peek() === ')');
            $this->index++;
        } else {
            $this->check(isset(self::FUNCTIONS[$name]) && $this->peek() === '(');
            $this->index++;
            $node = [$name];
            if ($this->peek() !== ')') {
                while (true) {
                    $node[] = $this->parse(0, $depth + 1);
                    if ($this->peek() !== ',') {
                        break;
                    }
                    $this->index++;
                }
            }
            $arity = self::FUNCTIONS[$name];
            $n = count($node) - 1;
            $this->check($this->peek() === ')' && ($arity < 0 ? $n >= -$arity : $n === $arity));
            $this->check($name !== 'IFS' || $n % 2 === 0);
            $this->index++;
        }
        while (($power = self::PRIORITY[$this->peek()] ?? 0) > $priority) {
            $op = $this->tokens[$this->index++];
            $node = [$op, $node, $this->parse($power, $depth + 1)];
        }
        return $node;
    }

    private static function number(mixed $v): BigDecimal
    {
        $s = (string)($v ?? 0);
        if (!preg_match('/^-?\d{1,60}(?:\.\d{1,32})?$/D', $s)) {
            throw new InvalidArgumentException();
        }
        return BigDecimal::of($s);
    }

    private static function compare(mixed $a, mixed $b): int
    {
        if (is_array($a) || is_array($b)) {
            throw new InvalidArgumentException();
        }
        return is_numeric($a) && is_numeric($b) ? self::number($a)->compareTo(self::number($b)) : strcmp((string)$a, (string)$b);
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $context
     */
    public function calculate(array $row, array $context = []): mixed
    {
        $this->steps = 0;
        return $this->evaluate($this->tree, $row, $context);
    }

    /**
     * @param array<mixed> $node
     * @param array<string,mixed> $row
     * @param array<string,mixed> $context
     */
    private function evaluate(array $node, array $row, array $context): mixed
    {
        $this->check(++$this->steps <= 50000);
        $op = array_shift($node);
        if ($op === 'value') {
            return $node[0];
        }
        if ($op === 'field') {
            return $row[$node[0]] ?? null;
        }
        $get = fn (int $i) => $this->evaluate($node[$i], $row, $context);
        if ($op === 'IF') {
            return $get($get(0) ? 1 : 2);
        }
        if ($op === 'IFS' || $op === 'SWITCH') {
            $switch = $op === 'SWITCH';
            $value = $switch ? $get(0) : null;
            for ($i = (int)$switch; $i < count($node); $i += 2) {
                if (!isset($node[$i + 1])) {
                    return $get($i);
                }
                if ($switch ? self::compare($value, $get($i)) === 0 : $get($i)) {
                    return $get($i + 1);
                }
            }
            return null;
        }
        if (in_array($op, ['GROUPSUM', 'GROUPCOUNT', 'PAGESUM', 'RUNNINGSUM', 'PREVIOUS', 'NEXT'], true)) {
            $rows = $context[$op] ?? [];
            if ($op === 'NEXT' || $op === 'PREVIOUS') {
                return $rows ? $this->evaluate($node[0], $rows, $context) : null;
            }
            $values = [];
            $seen = [];
            foreach ($rows as $item) {
                // Summing a parent or a sibling dataset in a detail band must
                // count each owning record once, even when its values repeat.
                if ($node[0][0] === 'field' && isset($item['_path'])) {
                    $lineage = [];
                    foreach ($item['_path'] as $path => $id) {
                        if ($path === '' || str_starts_with($node[0][1], $path.'.')) {
                            $lineage[] = $id;
                        }
                    }
                    $key = implode('/', $lineage);
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                }
                $value = $this->evaluate($node[0], $item, $context);
                if (is_array($value)) {
                    array_push($values, ...$value);
                } else {
                    $values[] = $value;
                }
            }
            return self::aggregate($op === 'GROUPCOUNT' ? 'COUNT' : 'SUM', $values);
        }
        $args = [];
        foreach ($node as $i => $_) {
            $v = $get($i);
            if (($op === 'COALESCE' && $v !== null) || ($op === 'AND' && !$v) || ($op === 'OR' && $v)) {
                return $op === 'COALESCE' ? $v : (bool)$v;
            }
            $args[] = $v;
        }
        $a = $args[0] ?? null;
        $b = $args[1] ?? null;
        $c = $args[2] ?? null;
        if (in_array($op, ['SUM', 'COUNT', 'AVG', 'MAX', 'MIN', 'COUNTDISTINCT'], true)) {
            return self::aggregate($op, (array)$a);
        }
        if ($op === 'COUNTIF' || $op === 'SUMIF') {
            $values = [];
            $amounts = (array)$c;
            $this->check($op !== 'SUMIF' || count((array)$a) === count($amounts));
            foreach ((array)$a as $i => $v) {
                if (self::compare($v, $b) === 0) {
                    $values[] = $op === 'COUNTIF' ? 1 : ($amounts[$i] ?? null);
                }
            }
            return self::aggregate('SUM', $values);
        }
        $this->check(!array_filter($args, 'is_array'));
        $date = static function ($s) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}(?: \d\d:\d\d(?::\d\d)?)?$/D', (string)$s)) {
                throw new InvalidArgumentException();
            }
            $date = new DateTimeImmutable($s);
            $errors = DateTimeImmutable::getLastErrors();
            if ($errors && ($errors['warning_count'] || $errors['error_count'])) {
                throw new InvalidArgumentException();
            }
            return $date;
        };
        $text = (string)$a;
        if (in_array($op, ['POWER', 'ROUND', 'ROUNDUP', 'ROUNDDOWN'], true)) {
            $this->check(is_numeric($b) && (int)$b >= 0 && (int)$b <= 16 && (float)$b === (float)(int)$b);
        }
        if ($op === 'SUBSTITUTE') {
            $this->check(strlen($text) * max(1, strlen((string)$c)) <= 65536);
        }
        $result = match ($op) {
            'PAGE','TOTALPAGES','ROWNUMBER' => $context[$op] ?? 1,
            'ISNULL' => $a === null, 'COALESCE' => null, 'AND' => true, 'OR' => false, 'NOT' => !$a,
            '+' => self::number($a)->plus(self::number($b)), '-' => self::number($a)->minus(self::number($b)),
            '*' => self::number($a)->multipliedBy(self::number($b)),
            '/' => self::number($a)->dividedBy(self::number($b), 12, RoundingMode::HalfUp),
            '=' => self::compare($a, $b) === 0, '<>' => self::compare($a, $b) !== 0,
            '<' => self::compare($a, $b) < 0, '<=' => self::compare($a, $b) <= 0,
            '>' => self::compare($a, $b) > 0, '>=' => self::compare($a, $b) >= 0,
            'MOD' => self::number($a)->remainder(self::number($b)), 'POWER' => self::number($a)->power(max(0, (int)$b)),
            'ABS' => self::number(ltrim($text, '-')),
            'ROUND','ROUNDUP','ROUNDDOWN','FLOOR','CEILING' => self::number($a)->toScale(in_array($op, ['FLOOR', 'CEILING'], true) ? 0 : max(0, (int)$b), match ($op) {
                'FLOOR' => RoundingMode::Floor, 'CEILING' => RoundingMode::Ceiling, 'ROUNDUP' => RoundingMode::Up,
                'ROUNDDOWN' => RoundingMode::Down, default => RoundingMode::HalfUp,
            }),
            'CONCAT' => implode('', $args), 'LEN' => mb_strlen($text), 'TRIM' => trim($text),
            'LEFT' => mb_substr($text, 0, max(0, (int)$b)), 'RIGHT' => (int)$b <= 0 ? '' : mb_substr($text, -(int)$b),
            'MID' => mb_substr($text, max(0, (int)$b - 1), max(0, (int)$c)),
            'REPLACE' => mb_substr($text, 0, (int)$b - 1).$args[3].mb_substr($text, (int)$b - 1 + (int)$c),
            'UPPER' => mb_strtoupper($text),'LOWER' => mb_strtolower($text),'SUBSTITUTE' => str_replace((string)$b, (string)$c, $text),
            'TODAY' => date('Y-m-d'),'NOW' => date('Y-m-d H:i:s'),
            'YEAR','MONTH','DAY','WEEKDAY' => (int)$date($a)->format(['YEAR' => 'Y', 'MONTH' => 'n', 'DAY' => 'j', 'WEEKDAY' => 'w'][$op]) + (int)($op === 'WEEKDAY'),
            'DATE' => $date(sprintf('%04d-%02d-%02d', $a, $b, $c))->format('Y-m-d'),
            'DATEDIFF' => (int)$date($a)->diff($date($b))->format('%r%a'),
            'DATEADD' => $date($a)->modify((int)$b.' days')->format('Y-m-d'),
            'EOMONTH' => $date($a)->modify('first day of this month')->modify((int)$b.' months')->format('Y-m-t'),
            default => throw new InvalidArgumentException(),
        };
        if ($result instanceof BigDecimal) {
            return (string)$result->strippedOfTrailingZeros();
        }
        $this->check(!is_string($result) || strlen($result) <= 65536);
        return $result;
    }

    /** @param array<mixed> $values */
    public static function aggregate(string $op, array $values): mixed
    {
        $values = array_values(array_filter($values, static fn ($v) => $v !== null));
        if ($op === 'COUNT' || $op === 'COUNTDISTINCT') {
            return count($op === 'COUNT' ? $values : array_unique($values));
        }
        $total = BigDecimal::of(0);
        $best = $values[0] ?? null;
        foreach ($values as $value) {
            if ($op === 'MIN' || $op === 'MAX') {
                if (self::compare($value, $best) * ($op === 'MIN' ? -1 : 1) > 0) {
                    $best = $value;
                }
            } else {
                $total = $total->plus(self::number($value));
            }
        }
        if ($op === 'MIN' || $op === 'MAX') {
            return $best;
        }
        if ($op === 'AVG') {
            if (!$values) {
                return null;
            }
            $total = $total->dividedBy(count($values), 12, RoundingMode::HalfUp);
        }
        return (string)$total->strippedOfTrailingZeros();
    }
}
