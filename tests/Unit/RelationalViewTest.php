<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\RelationalView\Catalog;
use Exceedone\Exment\Services\RelationalView\Query;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class RelationalViewTest extends UnitTestBase
{
    public function testAutomaticHeadingsFollowTheCurrentLanguage(): void
    {
        $query = $this->viewQuery();
        $definition = ['branches' => [[
            'table' => 1,
            'columns' => [
                ['aggregate' => 'count_all'],
                ['aggregate' => 'avg', 'field' => 'n0_c1'],
                ['aggregate' => 'sum', 'field' => 'n0_c1', 'label' => 'My heading'],
            ],
        ]]];
        $original = app()->getLocale();
        try {
            foreach (['ja', 'en', 'de', 'es', 'ko', 'vi', 'zh_CN'] as $locale) {
                app()->setLocale($locale);
                $lines = require dirname(__DIR__, 2) . "/resources/lang/{$locale}/exment.php";
                $messages = $lines['relational_view'];
                $this->assertDoesNotMatchRegularExpression(
                    '/\b(SQL|SELECT|JOIN|UNION|DISTINCT|WHERE|HAVING|ORDER BY|NULL|LIKE|COUNT|AVG)\b/i',
                    implode("\n", $messages),
                    $locale
                );
                $query->build(1, $definition);
                $this->assertSame([$messages['count_all'], $messages['avg'] . ' Table 1 · Value', 'My heading'], $query->labels);
            }
        } finally {
            app()->setLocale($original);
        }
    }

    private function viewQuery(): Query
    {
        // The duplicate key, null keys and rows without a match distinguish
        // FULL from a distinct union, and equality from null-safe equality.
        $catalog = new class () extends Catalog {
            public function __construct()
            {
                foreach ([1, 2] as $id) {
                    $this->schema[$id] = ['label' => 'Table ' . $id, 'fields' => [
                        'id' => ['label' => 'ID', 'number' => true], 'c1' => ['label' => 'Value', 'number' => true],
                    ]];
                }
            }

            public function source(int $id, string $prefix, array $needed): Builder
            {
                $values = $id === 1 ? [1, 1, null, 2] : [1, 1, null, 3];
                $source = null;
                foreach ($values as $i => $value) {
                    $row = DB::query()->selectRaw(match ($prefix) {
                        'n0_' => '? as n0_id, ? as n0_c1',
                        'n1_' => '? as n1_id, ? as n1_c1',
                        'n2_' => '? as n2_id, ? as n2_c1',
                        default => throw new InvalidArgumentException(),
                    }, [$i + 1, $value]);
                    $source = $source ? $source->unionAll($row) : $row;
                }
                return $source;
            }
        };
        return new Query($catalog);
    }

    /** @return array<string, mixed> */
    private function branch(string $type): array
    {
        return [
            'table' => 1,
            'joins' => [['table' => 2, 'type' => $type, 'keys' => [['left' => 'n0_c1', 'right' => 'n1_c1']]]],
            'columns' => [['field' => 'n0_id'], ['field' => 'n1_id']],
        ];
    }

    public function testOuterJoinsAndNulls(): void
    {
        foreach (['inner' => 4, 'left' => 6, 'right' => 6, 'full' => 8, 'cross' => 16] as $type => $count) {
            $rows = $this->viewQuery()->build(1, ['branches' => [$this->branch($type)]])->get();
            $this->assertCount($count, $rows, $type);
            $this->assertCount(in_array($type, ['right', 'full'], true) ? 2 : 0, $rows->whereNull('v0'));
            $this->assertCount(in_array($type, ['left', 'full'], true) ? 2 : 0, $rows->whereNull('v1'));
        }
        $branch = $this->branch('right');
        $branch['joins'][] = ['table' => 1, 'type' => 'full', 'keys' => [['left' => 'n1_id', 'right' => 'n2_id']]];
        $this->assertCount(6, $this->viewQuery()->build(1, ['branches' => [$branch]])->get());
    }

    public function testCompoundKeysGroupingAndSets(): void
    {
        $branch = $this->branch('inner');
        $branch['joins'][0]['keys'][] = ['left' => 'n0_id', 'right' => 'n1_id'];
        $query = $this->viewQuery();
        $this->assertCount(2, $query->build(1, ['branches' => [$branch, $branch]])->get());
        $branch['all'] = true;
        $this->assertCount(4, $query->build(1, ['branches' => [$branch, $branch]])->get());
        $branch = $this->branch('full');
        $branch['columns'] = [['field' => 'n0_c1']];
        $branch['distinct'] = true;
        $this->assertCount(3, $query->build(1, ['branches' => [$branch]])->get());
        $branch['columns'][] = ['field' => 'n1_id', 'aggregate' => 'sum', 'label' => 'Total'];
        $branch['having'] = [['index' => 1, 'op' => '>', 'value' => '2']];
        $branch['filters'] = [['field' => 'n0_id', 'op' => 'not null']];
        $rows = $query->build(1, ['branches' => [$branch]])->get();
        $this->assertCount(1, $rows);
        $this->assertSame(6, (int)$rows->first()->v1);
        $this->assertSame('Total', $query->labels[1]);
        $branch['having'] = [['index' => 1, 'op' => 'null']];
        $this->assertNull($query->build(1, ['branches' => [$branch]])->first()->v1);
    }

    public function testUnknownOrForwardReferencesAreRefused(): void
    {
        foreach (['n0_c99', 'n1_id', 'n2_id', 'n0_id desc', 'n0_id,1', ['id']] as $bad) {
            $branch = $this->branch('inner');
            $branch['joins'][0]['keys'][0]['left'] = $bad;
            try {
                $this->viewQuery()->build(1, ['branches' => [$branch]]);
                $this->fail('Unexpected reference accepted');
            } catch (InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
