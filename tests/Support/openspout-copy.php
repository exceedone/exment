<?php

/*
 * Compares src/Compat/OpenSpout with openspout as it was released (see NOTICE.txt there).
 *
 *   git clone --branch v4.33.0 --depth 1 https://github.com/openspout/openspout.git /tmp/openspout
 *   php tests/Support/openspout-copy.php /tmp/openspout
 *
 * Every class is read from the release, given the namespace of Exment and the line that says so, and compared with the
 * copy. What differs beyond that is printed: only the limit of the columns in Reader/XLSX/RowIterator.php, and the cells
 * without a value in Reader/XLSX/Helper/CellValueFormatter.php. The exit code is 0 when that is all, 1 when there is
 * another difference. A class of the release that is not in the copy must be named below ($left). Nothing is written.
 */

$release = rtrim(strval($argv[1] ?? ''), '/\\') . '/';
$copy = dirname(__DIR__, 2) . '/src/Compat/OpenSpout/';
if (!is_dir($release . 'src/Reader/XLSX')) {
    fwrite(STDERR, "usage: php tests/Support/openspout-copy.php <folder of openspout 4.33.0>\n");
    exit(2);
}
// [as released, in the copy]
$changes = ['Reader/XLSX/RowIterator.php' => [
    ["final class RowIterator implements RowIteratorInterface\n{\n", "final class RowIterator implements RowIteratorInterface\n{\n    public const MAX_COLUMNS_EXCEL = 16384;\n\n"],
    ["            \$numberOfColumnsForRow = (int) \$numberOfColumnsForRow;\n", "            // The spans come from the file: never more columns than a sheet has\n            \$numberOfColumnsForRow = max(0, min((int) \$numberOfColumnsForRow, self::MAX_COLUMNS_EXCEL));\n"],
], 'Reader/XLSX/Helper/CellValueFormatter.php' => [
    [<<<'RELEASED'
        $fNodeValue = $node->getElementsByTagName(self::XML_NODE_FORMULA)->item(0)?->nodeValue;
        if (null !== $fNodeValue) {
            $computedValue = $this->formatRawValueForCellType($cellType, $node, $vNodeValue);

            return new Cell\FormulaCell(
                '='.$fNodeValue,
                null,
                $computedValue instanceof Cell\ErrorCell ? null : $computedValue
            );
        }

        if ('' === $vNodeValue && self::CELL_TYPE_INLINE_STRING !== $cellType) {
            return Cell::fromValue($vNodeValue);
        }

        $rawValue = $this->formatRawValueForCellType($cellType, $node, $vNodeValue);

        if ($rawValue instanceof Cell) {
            return $rawValue;
        }

RELEASED, <<<'COPY'
        // no value: also a formula whose result is not in the file or is an empty text, and an error (#N/A)
        if (('' === $vNodeValue && self::CELL_TYPE_INLINE_STRING !== $cellType) || self::CELL_TYPE_ERROR === $cellType) {
            return Cell::fromValue('');
        }

        try {
            $rawValue = $this->formatRawValueForCellType($cellType, $node, $vNodeValue);
        } catch (InvalidValueException) {
            // a number that is no date in a cell with the format of a date (Excel shows "####")
            return new Cell\ErrorCell($vNodeValue, null);
        }

        if ($rawValue instanceof Cell) {
            return $rawValue;
        }

        $fNodeValue = $node->getElementsByTagName(self::XML_NODE_FORMULA)->item(0)?->nodeValue;
        if (null !== $fNodeValue) {
            return new Cell\FormulaCell('='.$fNodeValue, null, $rawValue);
        }

COPY],
]];

// the classes of the release that are not taken: a folder, or a file
$left = [
    'Reader/ODS/', 'Writer/ODS/', 'Writer/CSV/', 'Common/Helper/Escaper/ODS.php', 'Common/Exception/UnsupportedTypeException.php',
    'Reader/Common/Creator/ReaderFactory.php', 'Writer/Common/Creator/WriterFactory.php',
    'Reader/Exception/IteratorNotRewindableException.php', 'Writer/Exception/WriterAlreadyOpenedException.php',
];

$same = $changed = $notTaken = 0;
$other = [];
$found = [];
/** @var SplFileInfo $file */
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($release . 'src', FilesystemIterator::SKIP_DOTS)) as $file) {
    $name = str_replace('\\', '/', substr($file->getPathname(), strlen($release . 'src/')));
    if (is_file($copy . $name)) {
        continue;
    }
    $of = array_values(array_filter($left, fn (string $one) => $one === $name || (str_ends_with($one, '/') && str_starts_with($name, $one))));
    $notTaken++;
    if (count($of) === 0) {
        $other[] = "$name (not in the copy, not named as left out)";
    }
    $found[$of[0] ?? ''] = true;
}
foreach ($left as $one) {
    if (!isset($found[$one])) {
        $other[] = "$one (named as left out, but in the copy or not in the release)";
    }
}
/** @var SplFileInfo $file */
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($copy, FilesystemIterator::SKIP_DOTS)) as $file) {
    $name = str_replace('\\', '/', substr($file->getPathname(), strlen($copy)));
    if ($name === 'NOTICE.txt') {
        continue;
    }
    $read = fn (string $path) => str_replace("\r\n", "\n", strval(@file_get_contents($path)));
    $code = $read($release . ($file->getExtension() === 'php' ? 'src/' : '') . $name);
    if ($file->getExtension() === 'php') {
        $code = strval(preg_replace('/(?<!\w)OpenSpout(?=\\\\)/u', 'Exceedone\\Exment\\Compat\\OpenSpout', $code));
        $code = strval(preg_replace('/^<\?php\n/', "<?php\n\n// From openspout 4.33.0, changed for Exment (NOTICE.txt)\n", $code));
    }
    if ($code === $read($file->getPathname())) {
        $same++;
        continue;
    }
    foreach ($changes[$name] ?? [] as [$from, $to]) {
        if (substr_count($code, $from) === 1) {
            $code = str_replace($from, $to, $code);
            echo "$name\n", preg_replace('/^/m', '  - ', rtrim($from)), "\n", preg_replace('/^/m', '  + ', rtrim($to)), "\n";
        }
    }
    if ($code === $read($file->getPathname())) {
        $changed++;
    } else {
        $other[] = $name;
    }
}
echo "$same files are the ones of the release but for the namespace and the line that says so, $changed with the changes above; $notTaken classes are left out as named\n";
echo count($other) === 0 ? "no other difference\n" : 'OTHER DIFFERENCES: ' . implode(', ', $other) . "\n";
exit(count($other) === 0 && $changed === count($changes) ? 0 : 1);
