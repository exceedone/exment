<?php

namespace Exceedone\Exment\Tests\Support;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Actions\Export\CustomTableAction;
use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Grid;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * The golden table of the decimal and currency columns: column settings x values x exits, against what 7.3.16 (JSON)
 * stores and shows.
 *
 * The baseline (LEGACY_STORED) is what 7.3.16 stores for a value given to the model, worked out from its code and
 * checked here by a copy of that code (legacyStored(): Decimal::prepare / _format, floorDigit, Decimal::saving).
 * The value now stored is EXPECTED_STORED. They may differ only for one of the reasons of ALLOWED:
 *
 *  - e_form        7.3.16 stored the exponent form PHP writes a float in ("5.0E-5", "1.2345678901235E+14"). Now the
 *                  digits as they were given, cut after the decimal places of the column (as a value without the
 *                  exponent always was).
 *  - other_number  7.3.16 stored another number: floorDigit() cut the exponent form as text ("5.0E-5" to "5.0E" for
 *                  2 places, so 0.00005 became 5; "1.2345678901235E+14" to "1.23"). Now the digits cut after the
 *                  decimal places of the column (0.00005 in a 2-place column: 0).
 *  - minus_zero    7.3.16 stored "-0" for a negative value cut to 0 ("-0.00012" in a 2-place column). Now "0".
 *  - no_places     the decimal places of the column are set to nothing (null or ""): 7.3.16 cut the value to 0
 *                  places (1.5 became 1). Now nothing is cut, as for a column without the setting.
 *
 * The exits (exitsOf()): the stored JSON after a model save and after an API save (when the API accepts the value: its
 * validation is not changed), the public value, the text (getValue as label), the API value (pure and valuetype=text),
 * the value in the edit form, the cell of the CSV export and of the XLSX export (type, shown text). Each one must give
 * the expected stored value (the text: expectedText(), the display through a float as in 7.3.16 without the exponent).
 */
trait DecimalGoldenTable
{
    /** @var array<string, array{0: string, 1: array<string, mixed>}> column => [type, options] */
    protected static $goldenColumns = [
        'dn' => [ColumnType::DECIMAL, []],
        'dnull' => [ColumnType::DECIMAL, ['decimal_digit' => null]],
        'dempty' => [ColumnType::DECIMAL, ['decimal_digit' => '']],
        'd0' => [ColumnType::DECIMAL, ['decimal_digit' => '0']],
        'd2' => [ColumnType::DECIMAL, ['decimal_digit' => '2']],
        'd5' => [ColumnType::DECIMAL, ['decimal_digit' => '5']],
        'd8' => [ColumnType::DECIMAL, ['decimal_digit' => '8']],
        'cur' => [ColumnType::CURRENCY, ['decimal_digit' => '5']],
        'curn' => [ColumnType::CURRENCY, []],
    ];

    /**
     * the values given, by a key for the messages
     *
     * @var array<string, string|null>
     */
    protected static $goldenValues = [
        'zero' => '0',
        'small' => '0.00005',
        'tiny' => '0.00000001',
        'huge' => '123456789012345.5',
        'negative' => '-0.00012',
        'plain' => '1.5',
        'max' => '999999999999.99',
        'empty' => '',
        'null' => null,
    ];

    /**
     * What 7.3.16 stores (null: no value), by value and column (dnull and dempty as d0: floorDigit with intval of the
     * setting; curn as dn).
     *
     * @var array<string, array<string, string|null>>
     */
    protected static $legacyStored = [
        'zero' => ['dn' => '0', 'dnull' => '0', 'dempty' => '0', 'd0' => '0', 'd2' => '0', 'd5' => '0', 'd8' => '0', 'cur' => '0', 'curn' => '0'],
        'small' => ['dn' => '5.0E-5', 'dnull' => '5', 'dempty' => '5', 'd0' => '5', 'd2' => '5', 'd5' => '5.0E-5', 'd8' => '5.0E-5', 'cur' => '5.0E-5', 'curn' => '5.0E-5'],
        'tiny' => ['dn' => '1.0E-8', 'dnull' => '1', 'dempty' => '1', 'd0' => '1', 'd2' => '1', 'd5' => '1.0E-8', 'd8' => '1.0E-8', 'cur' => '1.0E-8', 'curn' => '1.0E-8'],
        'huge' => ['dn' => '1.2345678901235E+14', 'dnull' => '1', 'dempty' => '1', 'd0' => '1', 'd2' => '1.23', 'd5' => '1.23456', 'd8' => '1.23456789', 'cur' => '1.23456', 'curn' => '1.2345678901235E+14'],
        'negative' => ['dn' => '-0.00012', 'dnull' => '-0', 'dempty' => '-0', 'd0' => '-0', 'd2' => '-0', 'd5' => '-0.00012', 'd8' => '-0.00012', 'cur' => '-0.00012', 'curn' => '-0.00012'],
        'plain' => ['dn' => '1.5', 'dnull' => '1', 'dempty' => '1', 'd0' => '1', 'd2' => '1.5', 'd5' => '1.5', 'd8' => '1.5', 'cur' => '1.5', 'curn' => '1.5'],
        'max' => ['dn' => '999999999999.99', 'dnull' => '999999999999', 'dempty' => '999999999999', 'd0' => '999999999999', 'd2' => '999999999999.99', 'd5' => '999999999999.99', 'd8' => '999999999999.99', 'cur' => '999999999999.99', 'curn' => '999999999999.99'],
        'empty' => ['dn' => '0', 'dnull' => '0', 'dempty' => '0', 'd0' => '0', 'd2' => '0', 'd5' => '0', 'd8' => '0', 'cur' => '0', 'curn' => '0'],
        'null' => ['dn' => null, 'dnull' => null, 'dempty' => null, 'd0' => null, 'd2' => null, 'd5' => null, 'd8' => null, 'cur' => null, 'curn' => null],
    ];

    /**
     * What is stored now (null: no value), by value and column.
     *
     * @var array<string, array<string, string|null>>
     */
    protected static $expectedStored = [
        'zero' => ['dn' => '0', 'dnull' => '0', 'dempty' => '0', 'd0' => '0', 'd2' => '0', 'd5' => '0', 'd8' => '0', 'cur' => '0', 'curn' => '0'],
        'small' => ['dn' => '0.00005', 'dnull' => '0.00005', 'dempty' => '0.00005', 'd0' => '0', 'd2' => '0', 'd5' => '0.00005', 'd8' => '0.00005', 'cur' => '0.00005', 'curn' => '0.00005'],
        'tiny' => ['dn' => '0.00000001', 'dnull' => '0.00000001', 'dempty' => '0.00000001', 'd0' => '0', 'd2' => '0', 'd5' => '0', 'd8' => '0.00000001', 'cur' => '0', 'curn' => '0.00000001'],
        'huge' => ['dn' => '123456789012345.5', 'dnull' => '123456789012345.5', 'dempty' => '123456789012345.5', 'd0' => '123456789012345', 'd2' => '123456789012345.5', 'd5' => '123456789012345.5', 'd8' => '123456789012345.5', 'cur' => '123456789012345.5', 'curn' => '123456789012345.5'],
        'negative' => ['dn' => '-0.00012', 'dnull' => '-0.00012', 'dempty' => '-0.00012', 'd0' => '0', 'd2' => '0', 'd5' => '-0.00012', 'd8' => '-0.00012', 'cur' => '-0.00012', 'curn' => '-0.00012'],
        'plain' => ['dn' => '1.5', 'dnull' => '1.5', 'dempty' => '1.5', 'd0' => '1', 'd2' => '1.5', 'd5' => '1.5', 'd8' => '1.5', 'cur' => '1.5', 'curn' => '1.5'],
        'max' => ['dn' => '999999999999.99', 'dnull' => '999999999999.99', 'dempty' => '999999999999.99', 'd0' => '999999999999', 'd2' => '999999999999.99', 'd5' => '999999999999.99', 'd8' => '999999999999.99', 'cur' => '999999999999.99', 'curn' => '999999999999.99'],
        'empty' => ['dn' => '0', 'dnull' => '0', 'dempty' => '0', 'd0' => '0', 'd2' => '0', 'd5' => '0', 'd8' => '0', 'cur' => '0', 'curn' => '0'],
        'null' => ['dn' => null, 'dnull' => null, 'dempty' => null, 'd0' => null, 'd2' => null, 'd5' => null, 'd8' => null, 'cur' => null, 'curn' => null],
    ];

    // ------------------------------------------------------------------ the baseline (a copy of 7.3.16)

    /** floorDigit() of 7.3.16: the text of the number cut after the point, the exponent form included */
    protected static function legacyFloorDigit(float $num, int $digit): float
    {
        $text = (string)$num;
        $point = intval(strpos($text, '.'));
        if ($point === 0) {
            return $num;
        }
        return floatval(substr($text, 0, $point + max(0, $digit) + 1));
    }

    /**
     * what Decimal::prepare() and saving() of 7.3.16 store for a value given to the model (null: no value)
     *
     * @param array<string, mixed> $options
     */
    protected static function legacyStored(?string $given, array $options): ?string
    {
        if ($given === null) {
            return null;
        }
        $value = floatval(str_replace(',', '', $given));
        if (array_has($options, 'decimal_digit')) {
            $value = static::legacyFloorDigit($value, intval(array_get($options, 'decimal_digit')));
        }
        return strval(str_replace(',', '', (string)$value));
    }

    // ------------------------------------------------------------------ the rules of now

    /**
     * the decimal places of a column now: null when not set (no option, null or "")
     *
     * @param array<string, mixed> $options
     */
    protected static function places(array $options): ?int
    {
        $digit = $options['decimal_digit'] ?? null;
        return ($digit === null || $digit === '') ? null : intval($digit);
    }

    /** a number as plain text: no exponent, no trailing zeros after the point, "0" for "-0" (14 digits for a float) */
    protected static function plainText(string $text, ?int $places = null): string
    {
        if (preg_match('/^([-+]?)(\d*)(?:\.(\d*))?[eE]([-+]?\d+)$/', $text, $m)) {
            $digits = $m[2] . $m[3];
            $point = strlen($m[2]) + intval($m[4]);
            if ($point <= 0) {
                $digits = str_repeat('0', 1 - $point) . $digits;
                $point = 1;
            } elseif ($point > strlen($digits)) {
                $digits .= str_repeat('0', $point - strlen($digits));
            }
            $text = $m[1] . substr($digits, 0, $point) . '.' . substr($digits, $point);
        }
        if (!preg_match('/^([-+]?)(\d*)(?:\.(\d*))?$/', $text, $m)) {
            return $text;
        }
        $int = ltrim($m[2], '0');
        $frac = $m[3] ?? '';
        if ($places !== null) {
            $frac = substr($frac, 0, max(0, $places));
        }
        $frac = rtrim($frac, '0');
        $out = ($int === '' ? '0' : $int) . ($frac === '' ? '' : '.' . $frac);
        return ($m[1] === '-' && $out !== '0') ? '-' . $out : $out;
    }

    /**
     * The text shown for a stored value now: read as a float and cut after the decimal places as in 7.3.16 (14
     * significant digits), without the exponent; a currency with decimal places: sprintf as in 7.3.16.
     *
     * @param array<string, mixed> $options
     */
    protected static function expectedText(?string $stored, string $type, array $options): ?string
    {
        if ($stored === null) {
            return null;
        }
        $places = static::places($options);
        $float = floatval($stored);
        $text = static::plainText((string)$float, $places);
        if ($type === ColumnType::CURRENCY && $places !== null && $places > 0) {
            return sprintf('%.' . $places . 'f', floatval($text));
        }
        return $text;
    }

    /**
     * why a value stored now differs from 7.3.16 (null: it does not)
     *
     * @param array<string, mixed> $options
     */
    protected static function differenceOf(?string $legacy, ?string $now, array $options): ?string
    {
        if ($legacy === $now) {
            return null;
        }
        if ($legacy === null || $now === null) {
            return 'unexpected';
        }
        if (stripos($legacy, 'e') !== false) {
            return 'e_form';
        }
        if (array_has($options, 'decimal_digit') && static::places($options) === null) {
            return 'no_places';
        }
        if ($legacy === '-0' && $now === '0') {
            return 'minus_zero';
        }
        if (floatval($legacy) !== floatval($now)) {
            return 'other_number';
        }
        return 'unexpected';
    }

    // ------------------------------------------------------------------ the table itself

    /**
     * The baseline is what the copy of 7.3.16 gives, and every difference from it has an allowed reason.
     *
     * @return array<int, string> the golden table as text lines (value, column, 7.3.16, now, reason)
     */
    protected function assertGoldenTableIsConsistent(): array
    {
        $lines = [];
        foreach (static::$goldenValues as $key => $given) {
            foreach (static::$goldenColumns as $column => [$type, $options]) {
                $legacy = static::$legacyStored[$key][$column];
                $now = static::$expectedStored[$key][$column];
                $this->assertSame($legacy, static::legacyStored($given, $options), "the copy of 7.3.16: $key / $column");
                $reason = static::differenceOf($legacy, $now, $options);
                $this->assertNotSame('unexpected', $reason, "a difference from 7.3.16 without an allowed reason: $key / $column");
                $this->assertTrue($now === null || stripos($now, 'e') === false, "no exponent: $key / $column");
                $lines[] = implode(' | ', [$key, $column, $legacy ?? '(none)', $now ?? '(none)', $reason ?? '=']);
            }
        }
        return $lines;
    }

    /**
     * the columns of the table, for a newTable() or to add to a table
     *
     * @return array<int, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    protected function goldenColumnDefinitions(): array
    {
        $out = [];
        foreach (static::$goldenColumns as $column => [$type, $options]) {
            $out[] = [$column, $type, $options];
        }
        return $out;
    }

    /**
     * One row per value (every column given it) saved by the model, and by the API when it accepts the value.
     *
     * @return array{model: array<string, int>, api: array<string, int>} value key => row id
     */
    protected function saveGoldenRows(CustomTable $table): array
    {
        $ids = ['model' => [], 'api' => []];
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        foreach (static::$goldenValues as $key => $given) {
            $values = array_fill_keys(array_keys(static::$goldenColumns), $given);
            $model = $table->getValueModel();
            $model->setValue($values)->save();
            $ids['model'][$key] = (int)$model->id;
            // the API: what it does with an empty text before the column is its own (not of the decimal column)
            if ($given === '') {
                continue;
            }

            $response = $this->withHeaders(['Authorization' => "Bearer $token"])
                ->postJson(admin_urls('api', 'data', $table->table_name), ['value' => $values]);
            if ($response->getStatusCode() < 300) {
                $id = intval(array_get(json_decode((string)$response->getContent(), true), 'id'));
                if ($id > 0) {
                    $ids['api'][$key] = $id;
                }
            }
        }
        return $ids;
    }

    /**
     * Every exit of every row gives the expected value; the mismatches are listed in one failure.
     *
     * @param array{model: array<string, int>, api: array<string, int>} $ids
     */
    protected function assertGoldenExits(CustomTable $table, array $ids, string $mode): void
    {
        $failures = [];
        $check = function (string $where, ?string $expected, $actual) use (&$failures) {
            $actual = ($actual === null || $actual === '') ? null : (is_bool($actual) ? ($actual ? '1' : '0') : (string)$actual);
            if ($expected !== $actual) {
                $failures[] = "$where: expected " . var_export($expected, true) . ', got ' . var_export($actual, true);
            }
        };
        $db = getDBTableName($table);
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);
        System::clearCache();
        $table = CustomTable::getEloquent($table->table_name);

        // the exports of the whole table, once
        $csv = $this->goldenCsv($table);
        $xlsx = $this->goldenXlsxRows($table);

        foreach (['model', 'api'] as $how) {
            foreach ($ids[$how] as $key => $id) {
                $raw = json_decode((string)DB::table($db)->where('id', $id)->value('value'), true);
                $raw = is_array($raw) ? $raw : [];
                $model = $table->getValueModel()->find($id);
                $public = $model ? $model->value : [];
                $public = is_array($public) ? $public : [];
                $apiPure = json_decode((string)$this->withHeaders(['Authorization' => "Bearer $token"])->get(admin_urls('api', 'data', $table->table_name, $id))->getContent(), true);
                $apiText = json_decode((string)$this->withHeaders(['Authorization' => "Bearer $token"])->get(admin_urls('api', 'data', $table->table_name, $id) . '?valuetype=text')->getContent(), true);
                $this->flushHeaders();
                $this->goldenAsAdmin();
                $form = (string)$this->get(admin_urls('data', $table->table_name, $id, 'edit'))->getContent();

                foreach (static::$goldenColumns as $column => [$type, $options]) {
                    $expected = static::$expectedStored[$key][$column];
                    $text = static::expectedText($expected, $type, $options);
                    $at = "$mode / $how / $key / $column";
                    $check("$at / stored", $expected, $raw[$column] ?? null);
                    $check("$at / value", $expected, $public[$column] ?? null);
                    $check("$at / text", $text, $model ? $model->getValue($column, true) : null);
                    $check("$at / api", $expected, array_get($apiPure, "value.$column"));
                    $check("$at / api text", $text, array_get($apiText, "value.$column"));
                    $check("$at / form", $expected, static::formValue($form, $column));
                    $check("$at / csv", $expected, $csv[$id][$column] ?? null);
                    $cell = $xlsx[$id][$column] ?? null;
                    if ($expected === null) {
                        $check("$at / xlsx", null, $cell['value'] ?? null);
                    } elseif ($cell === null) {
                        $failures[] = "$at / xlsx: no cell";
                    } else {
                        if (abs(floatval($cell['value']) - floatval($expected)) > abs(floatval($expected)) * 1e-12) {
                            $failures[] = "$at / xlsx: expected $expected, got " . var_export($cell, true);
                        }
                        // a number PHP writes in the exponent form: the number format of its digits (Excel's General
                        // would show 5E-05); the format code is read, not the text PhpSpreadsheet makes of it
                        $point = strpos($expected, '.');
                        $format = $point === false ? '0' : '0.' . str_repeat('0', strlen($expected) - $point - 1);
                        if (is_float($cell['value']) && stripos((string)$cell['value'], 'e') !== false && $cell['format'] !== $format) {
                            $failures[] = "$at / xlsx: the format $format expected, got " . var_export($cell, true);
                        }
                        // a number cell, except a number of more digits than a float holds (the text of its digits)
                        if (abs(floatval($expected)) < 1e14 && $cell['type'] !== DataType::TYPE_NUMERIC) {
                            $failures[] = "$at / xlsx: a number cell expected, got " . var_export($cell, true);
                        }
                    }
                }
            }
        }
        $this->assertSame([], $failures, implode("\n", $failures));
    }

    /**
     * The settings form of a decimal column: a new column gets 2 decimal places; an existing column saved with none
     * shows none (re-saving it does not write 2, which would cut its values).
     */
    protected function assertDecimalPlacesFormDefault(CustomTable $table): void
    {
        $this->flushHeaders();
        $this->goldenAsAdmin();
        $placesOf = function (string $html): ?string {
            if (!preg_match('/<input[^>]*name="options\[decimal_digit\]"[^>]*>/', $html, $m)) {
                return null;
            }
            return preg_match('/\svalue="([^"]*)"/', $m[0], $v) ? $v[1] : '';
        };
        $new = (string)$this->get(admin_urls('column', $table->table_name, 'create') . '?column_type=' . ColumnType::DECIMAL)->getContent();
        $this->assertSame('2', $placesOf($new), 'a new decimal column: 2 places');
        foreach (['dn', 'dnull', 'dempty', 'curn'] as $name) {
            $column = \Exceedone\Exment\Model\CustomColumn::getEloquent($name, $table);
            $this->assertInstanceOf(\Exceedone\Exment\Model\CustomColumn::class, $column);
            $edit = (string)$this->get(admin_urls('column', $table->table_name, $column->id, 'edit'))->getContent();
            $this->assertSame('', $placesOf($edit), "$name: no places shown, so none are saved");
        }
        $column = \Exceedone\Exment\Model\CustomColumn::getEloquent('d5', $table);
        $this->assertInstanceOf(\Exceedone\Exment\Model\CustomColumn::class, $column);
        $edit = (string)$this->get(admin_urls('column', $table->table_name, $column->id, 'edit'))->getContent();
        $this->assertSame('5', $placesOf($edit), 'd5: its places');
    }

    protected function goldenAsAdmin(): void
    {
        app('auth')->forgetGuards();
        System::clearRequestSession();
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    /** the value attribute of the input of a column in the edit form (null: no input or no value) */
    protected static function formValue(string $html, string $column): ?string
    {
        if (!preg_match('/<input[^>]*name="value\[' . preg_quote($column, '/') . '\]"[^>]*>/', $html, $m)) {
            return null;
        }
        if (!preg_match('/\svalue="([^"]*)"/', $m[0], $v)) {
            return null;
        }
        return html_entity_decode($v[1]);
    }

    /** the export action of all the rows of the table (as the command exment:export makes its grid) */
    protected function goldenExport(CustomTable $table): CustomTableAction
    {
        $classname = getModelName($table);
        $grid = new Grid(new $classname());
        /** @var \ExmentAdminCore\Admin\Grid\Model $model */
        $model = $grid->model();
        $model->usePaginate(false);
        return new CustomTableAction(['custom_table' => $table, 'grid' => $grid, 'add_setting' => false, 'add_relation' => false]);
    }

    /** @return array<int, array<string, string>> row id => column => the text of the CSV */
    protected function goldenCsv(CustomTable $table): array
    {
        $format = new PhpSpreadSheet\Csv();
        $format->filebasename('decimal_golden')->background();
        $format->datalist($this->goldenExport($table)->datalist());
        $files = $format->createFile();
        $handle = fopen($files[0]['path'], 'rb');
        if ($handle === false) {
            $this->fail('the CSV is not readable');
        }
        $rows = [];
        $header = null;
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            if ($header === null) {
                $header = $row;
                continue;
            }
            $named = [];
            foreach ($header as $index => $name) {
                $named[(string)$name] = (string)($row[$index] ?? '');
            }
            $id = intval($named['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            foreach (array_keys(static::$goldenColumns) as $column) {
                $named[$column] = $named['value.' . $column] ?? '';
            }
            $rows[$id] = $named;
        }
        fclose($handle);
        return $rows;
    }

    // ------------------------------------------------------------------ export, then import the file again

    /**
     * The values of the round trip (export, then import of the same file by id): the decimals of the golden table
     * the import accepts (its validation is not changed: an exponent "1.0E-8" is refused), and texts that look
     * like numbers in a text column.
     *
     * @var array<int, string>
     */
    protected static $roundTripValues = ['zero', 'small', 'tiny', 'negative', 'plain', 'max'];

    /** @var array<int, string> */
    protected static $roundTripTexts = ['-0', '+5', '0012', '12E3', '1e5', '1.0E-8', '00.50', '0.00005', '-0.00012', '7', 'abc'];

    /** @var array<string, string> the text columns of the round trip: name => type */
    protected static $roundTripTextColumns = ['tx' => ColumnType::TEXT, 'ta' => ColumnType::TEXTAREA];

    /**
     * The golden columns and the text columns of the round trip.
     *
     * @return array<int, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    protected function roundTripColumnDefinitions(): array
    {
        $out = $this->goldenColumnDefinitions();
        foreach (static::$roundTripTextColumns as $name => $type) {
            $out[] = [$name, $type, []];
        }
        return $out;
    }

    /**
     * One row per decimal value (every golden column given it), one row per text (every text column given it).
     *
     * @return array<int, int> the ids
     */
    protected function saveRoundTripRows(CustomTable $table): array
    {
        $ids = [];
        foreach (static::$roundTripValues as $key) {
            $values = [];
            foreach (static::$goldenColumns as $column => [$type, $options]) {
                // 999999999999.99 only where the import takes it: its validation allows 14 digits in all
                // (999999999.99999 for 5 places), as before; the model saves it anyway
                if ($key === 'max' && (static::places($options) ?? 0) > 2) {
                    continue;
                }
                $values[$column] = static::$goldenValues[$key];
            }
            $model = $table->getValueModel();
            $model->setValue($values)->save();
            $ids[] = (int)$model->id;
        }
        foreach (static::$roundTripTexts as $text) {
            $model = $table->getValueModel();
            $model->setValue(array_fill_keys(array_keys(static::$roundTripTextColumns), $text))->save();
            $ids[] = (int)$model->id;
        }
        return $ids;
    }

    /**
     * The values of the rows as Exment reads them (the stored JSON and the public value), every column as text.
     *
     * @param array<int, int> $ids
     * @return array<int, array<string, array{stored: string|null, value: string|null}>>
     */
    protected function roundTripValuesOf(CustomTable $table, array $ids): array
    {
        System::clearCache();
        $table = CustomTable::getEloquent($table->table_name);
        $db = getDBTableName($table);
        $text = function ($value): ?string {
            return ($value === null || $value === '') ? null : (is_scalar($value) ? (string)$value : (string)json_encode($value));
        };
        $out = [];
        foreach ($ids as $id) {
            $raw = json_decode((string)DB::table($db)->where('id', $id)->value('value'), true);
            $raw = is_array($raw) ? $raw : [];
            $model = $table->getValueModel()->find($id);
            $public = $model ? $model->value : [];
            $public = is_array($public) ? $public : [];
            foreach (array_merge(array_keys(static::$goldenColumns), array_keys(static::$roundTripTextColumns)) as $column) {
                $out[$id][$column] = ['stored' => $text($raw[$column] ?? null), 'value' => $text($public[$column] ?? null)];
            }
        }
        return $out;
    }

    /**
     * Export the table (CSV, then XLSX), import the file again by id: every value as it was. The text columns are
     * text cells ("-0" and "+5" stay texts), the decimal columns number cells (a small decimal too, shown with its
     * digits), and the XLSX of the export is imported again (a number cell 0.00005 is "0.00005", not "5.0E-5").
     *
     * @param array<int, int> $ids
     */
    protected function assertExportImportRoundTrip(CustomTable $table, array $ids, string $mode): void
    {
        $before = $this->roundTripValuesOf($table, $ids);
        foreach ($ids as $index => $id) {
            if ($index >= count(static::$roundTripValues)) {
                $text = static::$roundTripTexts[$index - count(static::$roundTripValues)];
                $this->assertSame($text, $before[$id]['tx']['value'], "$mode: the text $text before the export");
            }
        }

        foreach (['csv', 'xlsx'] as $kind) {
            $this->flushHeaders();
            $this->goldenAsAdmin();
            $table = CustomTable::getEloquent($table->table_name);
            $format = $kind === 'csv' ? new PhpSpreadSheet\Csv() : new PhpSpreadSheet\Xlsx();
            $format->filebasename('decimal_round_trip')->background();
            $format->datalist($this->goldenExport($table)->datalist());
            $files = $format->createFile();
            $content = (string)file_get_contents($files[0]['path']);
            if ($kind === 'csv') {
                $this->assertStringContainsString('"-0"', $content, "$mode / csv: the text -0");
                $this->assertStringContainsString('"+5"', $content, "$mode / csv: the text +5");
            } else {
                $this->assertRoundTripXlsxCells($files[0]['path'], "$mode / xlsx");
            }

            $this->goldenAsAdmin();
            $response = $this->post(admin_urls('data', $table->table_name, 'import'), [
                'custom_table_file' => \Illuminate\Http\UploadedFile::fake()->createWithContent($table->table_name . '.' . $kind, $content),
                'select_primary_key' => 'id',
            ]);
            $this->assertSame(200, $response->getStatusCode(), "$mode / $kind: " . (string)$response->getContent());
            $this->assertTrue((bool)array_get(json_decode((string)$response->getContent(), true), 'result'), "$mode / $kind: " . (string)$response->getContent());

            $after = $this->roundTripValuesOf($table, $ids);
            $this->assertSame($before, $after, "$mode / $kind: every value as it was after the export and the import");
        }
    }

    /** The cells of the text columns are texts, the cells of the decimal columns numbers. */
    protected function assertRoundTripXlsxCells(string $path, string $at): void
    {
        $sheet = IOFactory::load($path)->getSheet(0);
        $lastColumn = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestColumn());
        $failures = [];
        $seen = 0;
        for ($col = 1; $col <= $lastColumn; $col++) {
            $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col);
            $name = substr((string)$sheet->getCell($letter . '1')->getValue(), strlen('value.'));
            $type = array_key_exists($name, static::$roundTripTextColumns) ? DataType::TYPE_STRING
                : (array_key_exists($name, static::$goldenColumns) ? DataType::TYPE_NUMERIC : null);
            if ($type === null) {
                continue;
            }
            for ($row = 3; $row <= $sheet->getHighestRow(); $row++) {
                $cell = $sheet->getCell($letter . $row);
                $value = $cell->getValue();
                if ($value === null || $value === '') {
                    continue;
                }
                $seen++;
                if ($cell->getDataType() !== $type) {
                    $failures[] = "$at / $name / row $row: a cell of type $type expected, got " . $cell->getDataType() . ' ' . var_export($value, true);
                }
            }
        }
        $this->assertGreaterThan(0, $seen, "$at: cells read");
        $this->assertSame([], $failures, implode("\n", $failures));
    }

    /** @return array<int, array<string, array{type: string, value: mixed, format: string}>> row id => column => cell */
    protected function goldenXlsxRows(CustomTable $table): array
    {
        $format = new PhpSpreadSheet\Xlsx();
        $format->filebasename('decimal_golden')->background();
        $format->datalist($this->goldenExport($table)->datalist());
        $files = $format->createFile();
        $sheet = IOFactory::load($files[0]['path'])->getSheet(0);
        // a cell read by its address and used at once: PhpSpreadsheet 1 detaches a cell object when another one is
        // read, and its style is then not its own
        $lastColumn = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestColumn());
        $header = [];
        for ($col = 1; $col <= $lastColumn; $col++) {
            $header[(string)$sheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col) . '1')->getValue()] = $col;
        }
        $rows = [];
        $idColumn = $header['id'] ?? null;
        if ($idColumn === null) {
            return $rows;
        }
        for ($row = 2; $row <= $sheet->getHighestRow(); $row++) {
            $id = intval($sheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($idColumn) . $row)->getValue());
            if ($id <= 0) {
                continue;
            }
            foreach (array_keys(static::$goldenColumns) as $column) {
                $col = $header['value.' . $column] ?? null;
                if ($col === null) {
                    continue;
                }
                $cell = $sheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col) . $row);
                $value = $cell->getValue();
                if ($value === null || $value === '') {
                    continue;
                }
                $rows[$id][$column] = ['type' => $cell->getDataType(), 'value' => $value,
                    'format' => (string)$sheet->getStyle($cell->getCoordinate())->getNumberFormat()->getFormatCode()];
            }
        }
        return $rows;
    }
}
