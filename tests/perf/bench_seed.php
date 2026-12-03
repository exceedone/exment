<?php
/**
 * The data of the measurements of the storage of the values (JSON or plain columns).
 *
 * usage (in the php container, from the Laravel root, e.g. /var/www/exment):
 *   php bench_seed.php ROWS [index=0|1] [lines=0|1]
 *     ROWS   the rows of bench_order (100000, 1000000)
 *     index  1: the search index on 10 columns of bench_order (the virtual columns of today)
 *     lines  1: bench_order_line, 3 lines a row (only for 100000)
 *
 * Makes (again, dropping what an earlier run made):
 *   bench_customer  10,000 rows
 *   bench_order     ROWS rows, 20 columns of the usual types
 *   the views the measurements open (bench_views.json next to this file: name => view suuid)
 * The values come from a fixed seed, so every run has the same data.
 * Rows are written with INSERT in batches of 2,000 (not through the model: the
 * measurements are of reading, and the model would take hours for a million).
 */

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\SummaryCondition;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewColumn;
use Exceedone\Exment\Model\CustomViewFilter;
use Exceedone\Exment\Model\CustomViewSort;
use Exceedone\Exment\Model\CustomViewSummary;
use Exceedone\Exment\Model\System;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
\Auth::guard('admin')->login(\Exceedone\Exment\Model\LoginUser::findOrFail(1));

$rows = intval($argv[1] ?? 0);
$args = [];
foreach (array_slice($argv, 2) as $a) {
    [$k, $v] = array_pad(explode('=', $a, 2), 2, '1');
    $args[$k] = $v;
}
$withIndex = ($args['index'] ?? '0') === '1';
$withLines = ($args['lines'] ?? '0') === '1';
if ($rows < 1) {
    fwrite(STDERR, "usage: php bench_seed.php ROWS [index=0|1] [lines=0|1]\n");
    exit(2);
}
mt_srand(64);
$t0 = microtime(true);
$say = function (string $m) use ($t0) {
    echo sprintf("[%6.1fs] %s\n", microtime(true) - $t0, $m);
};

// ---- drop what an earlier run made
foreach (['bench_order_line', 'bench_order', 'bench_customer'] as $name) {
    $t = CustomTable::getEloquent($name);
    if ($t) {
        $t->delete();
        $say("dropped $name");
    }
}
System::clearCache();

// ---- tables and columns
$mkTable = function (string $name, string $view) {
    $t = new CustomTable();
    $t->table_name = $name;
    $t->table_view_name = $view;
    $t->options = ['search_enabled' => 1];
    $t->save();
    return CustomTable::getEloquent($name, true);
};
$mkColumn = function (CustomTable $t, string $name, string $type, array $options = [], bool $index = false) {
    if ($index) {
        $options['index_enabled'] = 1;
    }
    return CustomColumn::create([
        'custom_table_id' => $t->id,
        'column_name' => $name,
        'column_view_name' => $name,
        'column_type' => $type,
        'options' => $options,
    ]);
};

$customer = $mkTable('bench_customer', 'Bench customer');
$mkColumn($customer, 'name', ColumnType::TEXT, [], true);
$mkColumn($customer, 'pref', ColumnType::TEXT);
$order = $mkTable('bench_order', 'Bench order');

$statuses = ['new', 'quote', 'ordered', 'making', 'shipped', 'billed', 'paid', 'lost'];
$tags = array_map(fn ($i) => 'tag' . $i, range(1, 20));
$ix = $withIndex;
$C = [];
$C['order_no'] = $mkColumn($order, 'order_no', ColumnType::TEXT, ['unique' => 1], $ix);
$C['title'] = $mkColumn($order, 'title', ColumnType::TEXT, ['freeword_search' => 1], $ix);
$C['memo'] = $mkColumn($order, 'memo', ColumnType::TEXTAREA);
$C['amount'] = $mkColumn($order, 'amount', ColumnType::DECIMAL, ['decimal_digit' => 2], $ix);
$C['quantity'] = $mkColumn($order, 'quantity', ColumnType::INTEGER, [], $ix);
$C['order_date'] = $mkColumn($order, 'order_date', ColumnType::DATE, [], $ix);
$C['due_at'] = $mkColumn($order, 'due_at', ColumnType::DATETIME, [], $ix);
$C['status'] = $mkColumn($order, 'status', ColumnType::SELECT, ['select_item' => implode("\r\n", $statuses)], $ix);
$C['tags'] = $mkColumn($order, 'tags', ColumnType::SELECT, ['select_item' => implode("\r\n", $tags), 'multiple_enabled' => 1]);
$C['customer'] = $mkColumn($order, 'customer', ColumnType::SELECT_TABLE, ['select_target_table' => $customer->id, 'select_load_ajax' => 1], $ix);
$C['owner'] = $mkColumn($order, 'owner', ColumnType::USER, [], $ix);
$C['org'] = $mkColumn($order, 'org', ColumnType::ORGANIZATION);
$C['flag'] = $mkColumn($order, 'flag', ColumnType::YESNO);
$C['active'] = $mkColumn($order, 'active', ColumnType::BOOLEAN, ['true_value' => '1', 'true_label' => 'yes', 'false_value' => '0', 'false_label' => 'no']);
$C['rate'] = $mkColumn($order, 'rate', ColumnType::DECIMAL, ['decimal_digit' => 1]);
$C['email'] = $mkColumn($order, 'email', ColumnType::EMAIL);
$C['url'] = $mkColumn($order, 'url', ColumnType::URL);
$C['tel'] = $mkColumn($order, 'tel', ColumnType::TEXT);
$C['zip'] = $mkColumn($order, 'zip', ColumnType::TEXT);
$C['address'] = $mkColumn($order, 'address', ColumnType::TEXT);
$say('tables and columns' . ($withIndex ? ' (search index on 10 columns)' : ''));

if ($withLines) {
    $line = $mkTable('bench_order_line', 'Bench order line');
    $mkColumn($line, 'item', ColumnType::TEXT);
    $mkColumn($line, 'qty', ColumnType::INTEGER);
    $mkColumn($line, 'price', ColumnType::DECIMAL, ['decimal_digit' => 0]);
    CustomRelation::create(['parent_custom_table_id' => $order->id, 'child_custom_table_id' => $line->id, 'relation_type' => 1]);
}
System::clearCache();

// ---- rows
$users = DB::table(getDBTableName('user'))->pluck('id')->all();
$orgs = DB::table(getDBTableName('organization'))->pluck('id')->all();
$words = ['定期', '保守', '追加', '更新', '新規', '部品', '工事', 'システム', 'ライセンス', '研修', '点検', '交換'];
$prefs = ['東京都', '大阪府', '愛知県', '福岡県', '北海道', '宮城県', '広島県', '京都府'];
$now = date('Y-m-d H:i:s');
$insert = function (string $table, array $batch) {
    DB::table($table)->insert($batch);
};
$base = function () use ($now, $users) {
    $u = $users[array_rand($users)];
    return ['suuid' => short_uuid(), 'created_at' => $now, 'updated_at' => $now, 'created_user_id' => $u, 'updated_user_id' => $u];
};

$ctable = getDBTableName($customer);
$batch = [];
for ($i = 1; $i <= 10000; $i++) {
    $batch[] = $base() + ['value' => json_encode(['name' => sprintf('取引先%05d', $i), 'pref' => $prefs[$i % count($prefs)]], JSON_UNESCAPED_UNICODE)];
    if (count($batch) >= 2000) {
        $insert($ctable, $batch);
        $batch = [];
    }
}
$insert($ctable, $batch);
$customerIds = DB::table($ctable)->pluck('id')->all();
$say('bench_customer 10000');

$otable = getDBTableName($order);
$batch = [];
$start = strtotime('2022-01-01');
for ($i = 1; $i <= $rows; $i++) {
    $day = $start + mt_rand(0, 365 * 5) * 86400;
    $pick = array_rand(array_flip($tags), mt_rand(1, 3));
    $v = [
        'order_no' => sprintf('ORD%07d', $i),
        'title' => $words[mt_rand(0, 11)] . $words[mt_rand(0, 11)] . ' ' . mt_rand(1, 999),
        'memo' => str_repeat('メモ', mt_rand(0, 30)),
        'amount' => number_format(mt_rand(100, 50000000) / 100, 2, '.', ''),
        'quantity' => strval(mt_rand(1, 500)),
        'order_date' => date('Y-m-d', $day),
        'due_at' => date('Y-m-d H:i:s', $day + mt_rand(1, 60) * 86400 + mt_rand(0, 86399)),
        'status' => $statuses[mt_rand(0, 7)],
        'tags' => array_values((array) $pick),
        'customer' => strval($customerIds[mt_rand(0, count($customerIds) - 1)]),
        'owner' => strval($users[array_rand($users)]),
        'org' => $orgs ? strval($orgs[array_rand($orgs)]) : null,
        'flag' => strval(mt_rand(0, 1)),
        'active' => strval(mt_rand(0, 1)),
        'rate' => strval(mt_rand(0, 1000) / 10),
        'email' => 'user' . $i . '@example.com',
        'url' => 'https://example.com/o/' . $i,
        'tel' => sprintf('03-%04d-%04d', mt_rand(0, 9999), mt_rand(0, 9999)),
        'zip' => sprintf('%03d-%04d', mt_rand(100, 999), mt_rand(0, 9999)),
        'address' => $prefs[mt_rand(0, 7)] . '中央 ' . mt_rand(1, 30) . '-' . mt_rand(1, 30),
    ];
    $batch[] = $base() + ['value' => json_encode($v, JSON_UNESCAPED_UNICODE)];
    if (count($batch) >= 2000) {
        $insert($otable, $batch);
        $batch = [];
        if ($i % 100000 === 0) {
            $say("bench_order $i");
        }
    }
}
$insert($otable, $batch);
$say("bench_order $rows");

if ($withLines) {
    $ltable = getDBTableName('bench_order_line');
    $ids = DB::table($otable)->orderBy('id')->pluck('id');
    $batch = [];
    foreach ($ids as $oid) {
        for ($k = 1; $k <= 3; $k++) {
            $batch[] = $base() + ['parent_id' => $oid, 'parent_type' => 'bench_order', 'value' => json_encode(['item' => '品目' . mt_rand(1, 300), 'qty' => strval(mt_rand(1, 20)), 'price' => strval(mt_rand(100, 100000))], JSON_UNESCAPED_UNICODE)];
        }
        if (count($batch) >= 3000) {
            $insert($ltable, $batch);
            $batch = [];
        }
    }
    $insert($ltable, $batch);
    $say('bench_order_line ' . (count($ids) * 3));
}

// ---- views
$views = [];
$view = function (string $name, string $kind, array $columns, array $filters = [], array $sorts = [], array $summaries = [], array $options = []) use ($order, &$views) {
    $v = CustomView::create(['custom_table_id' => $order->id, 'view_view_name' => 'bench ' . $name, 'view_type' => ViewType::SYSTEM, 'view_kind_type' => $kind, 'options' => $options + ['condition_join' => 'and']]);
    $n = 1;
    foreach ($columns as $c) {
        [$col, $opt] = is_array($c) ? $c : [$c, []];
        $vc = new CustomViewColumn();
        $vc->custom_view_id = $v->id;
        $vc->view_column_type = ConditionType::COLUMN;
        $vc->view_column_table_id = $order->id;
        $vc->view_column_target_id = $col->id;
        $vc->order = $n++;
        if ($opt) {
            $vc->options = $opt;
        }
        $vc->save();
    }
    foreach ($filters as [$col, $cond, $value]) {
        $f = new CustomViewFilter();
        $f->custom_view_id = $v->id;
        $f->view_column_type = ConditionType::COLUMN;
        $f->view_column_table_id = $order->id;
        $f->view_column_target_id = $col->id;
        $f->view_filter_condition = $cond;
        $f->view_filter_condition_value_text = $value;
        $f->save();
    }
    $p = 1;
    foreach ($sorts as [$col, $dir]) {
        $s = new CustomViewSort();
        $s->custom_view_id = $v->id;
        $s->view_column_type = ConditionType::COLUMN;
        $s->view_column_table_id = $order->id;
        $s->view_column_target_id = $col->id;
        $s->sort = $dir;
        $s->priority = $p++;
        $s->save();
    }
    foreach ($summaries as [$col, $cond]) {
        $s = new CustomViewSummary();
        $s->custom_view_id = $v->id;
        $s->view_column_type = ConditionType::COLUMN;
        $s->view_column_table_id = $order->id;
        $s->view_column_target_id = $col->id;
        $s->view_summary_condition = $cond;
        $s->save();
    }
    $views[$name] = $v->suuid;
};
$list = [$C['order_no'], $C['title'], $C['amount'], $C['order_date'], $C['status'], $C['customer'], $C['owner']];
$view('list', ViewKindType::DEFAULT, $list);
$view('sort_date', ViewKindType::DEFAULT, $list, [], [[$C['order_date'], -1]]);
$view('sort_amount', ViewKindType::DEFAULT, $list, [], [[$C['amount'], 1]]);
$view('sort_customer', ViewKindType::DEFAULT, $list, [], [[$C['customer'], 1]]);
$view('f_status', ViewKindType::DEFAULT, $list, [[$C['status'], FilterOption::EQ, 'paid']]);
$view('f_amount', ViewKindType::DEFAULT, $list, [[$C['amount'], FilterOption::NUMBER_GTE, '100000'], [$C['amount'], FilterOption::NUMBER_LT, '120000']]);
$view('f_date', ViewKindType::DEFAULT, $list, [[$C['order_date'], FilterOption::DAY_ON_OR_AFTER, '2024-04-01'], [$C['order_date'], FilterOption::DAY_ON_OR_BEFORE, '2024-04-30']]);
$view('f_customer', ViewKindType::DEFAULT, $list, [[$C['customer'], FilterOption::EQ, strval($customerIds[123])]]);
$view('f_owner', ViewKindType::DEFAULT, $list, [[$C['owner'], FilterOption::USER_EQ, strval($users[0])]]);
$view('f_tags', ViewKindType::DEFAULT, $list, [[$C['tags'], FilterOption::SELECT_EXISTS, 'tag7']]);
$view('f_title', ViewKindType::DEFAULT, $list, [[$C['title'], FilterOption::LIKE, '保守']]);
$view('f_and3', ViewKindType::DEFAULT, $list, [[$C['status'], FilterOption::EQ, 'paid'], [$C['amount'], FilterOption::NUMBER_GTE, '100000'], [$C['order_date'], FilterOption::DAY_ON_OR_AFTER, '2025-01-01']]);
$view('sum_status', ViewKindType::AGGREGATE, [$C['status']], [], [], [[$C['amount'], SummaryCondition::SUM], [$C['order_no'], SummaryCondition::COUNT]]);
$view('sum_month', ViewKindType::AGGREGATE, [[$C['order_date'], ['view_group_condition' => 'ym']]], [], [], [[$C['amount'], SummaryCondition::SUM]]);
$view('sum_cross', ViewKindType::AGGREGATE, [$C['status'], [$C['order_date'], ['view_group_condition' => 'y']]], [], [], [[$C['amount'], SummaryCondition::SUM]]);
file_put_contents(__DIR__ . '/bench_views.json', json_encode(['table' => $order->id, 'customer_table' => $customer->id, 'views' => $views, 'detail_id' => intval(DB::table($otable)->orderBy('id')->skip(intdiv($rows, 2))->value('id')), 'rows' => $rows, 'index' => $withIndex], JSON_PRETTY_PRINT));
System::clearCache();
$say('views: ' . count($views) . ' (bench_views.json)');
