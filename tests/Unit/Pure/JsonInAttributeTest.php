<?php

namespace Exceedone\Exment\Tests\Unit\Pure;

/**
 * JSON inside an attribute in double quotes: @json gives a text with double quotes of its own, so the attribute ends
 * there. onsubmit="return confirm(@json(...))" became onsubmit="return confirm(", a syntax error, and the form was sent
 * without asking. The text goes into data-confirm="{{ ... }}", and the script reads this.dataset.confirm.
 *
 * Every view, and every line of PHP that writes such an attribute, is read here.
 */
class JsonInAttributeTest extends PureTestBase
{
    /** an attribute opened with " that reaches raw JSON before it ends (the escaped {{ }} are taken out before) */
    private const IN_A_VIEW = '/(?<![\w-])[\w:@.-]+="[^"]*?(?:@json\(|\{!!\s*(?:json_encode|\\\\?(?:Illuminate\\\\Support\\\\)?Js::))/';

    public function testNoViewHasJsonInAnAttributeInDoubleQuotes(): void
    {
        $found = [];
        $views = 0;
        foreach ($this->files('resources/views', '.blade.php') as $path => $text) {
            $views++;
            foreach ($this->inAView($text) as $line) {
                $found[] = "$path:$line";
            }
        }
        $this->assertGreaterThan(100, $views, 'the views are read');
        $this->assertSame([], $found, 'use data-...="{{ ... }}" and read it with this.dataset');
    }

    public function testNoPhpWritesJsonIntoAnAttributeWithoutEscaping(): void
    {
        $found = [];
        $files = 0;
        foreach ($this->files('src', '.php') as $path => $text) {
            $files++;
            foreach ($this->inPhp($text) as $line) {
                $found[] = "$path:$line";
            }
        }
        $this->assertGreaterThan(500, $files, 'the classes are read');
        $this->assertSame([], $found, 'esc_html(json_encode(...)), or a data- attribute with the text');
    }

    /** The search itself: it finds the fault and leaves the right forms alone. */
    public function testTheSearchFindsTheFault(): void
    {
        foreach ([
            '<form onsubmit="return confirm(@json(exmtrans(\'a.b\')))">',
            '<form action="{{ $url }}" onsubmit="return confirm(@json(exmtrans(\'a.b\')));">',
            '<a href="#" onclick="go({{ $id }}, @json($text))">',
            '<div x-data="{ open: @json($open) }">',
            '<div data-list="{!! json_encode($list) !!}">',
            '<div data-list="{!! Js::from($list) !!}">',
        ] as $view) {
            $this->assertCount(1, $this->inAView($view), $view);
        }
        foreach ([
            '<form data-confirm="{{ exmtrans(\'a.b\') }}" onsubmit="return confirm(this.dataset.confirm);">',
            '<div data-list="{{ json_encode($list) }}">',
            '<div data-list=\'@json($list)\'>',
            '<div class="a"></div><script>var list = @json($list);</script>',
            '<script>go("a", @json($text));</script>',
        ] as $view) {
            $this->assertSame([], $this->inAView($view), $view);
        }
        $this->assertSame([1], $this->inPhp('$h = \'<a onclick="go(\' . json_encode($t) . \')">\';'));
        $this->assertSame([], $this->inPhp('$h = \'<a onclick="go(\' . esc_html(strval(json_encode($t))) . \')">\';'));
        $this->assertSame([], $this->inPhp('$h = \' data-list="\' . e(json_encode($t)) . \'"\';'));
    }

    /**
     * @return array<int, int> the lines
     */
    private function inAView(string $text): array
    {
        // what is between <script> and </script> is no attribute: its lines stay, empty
        $text = (string)preg_replace_callback('#(<script\b[^>]*>)(.*?)(</script>)#si', fn ($m) => $m[1] . str_repeat("\n", substr_count($m[2], "\n")) . $m[3], $text);
        // {{ ... }} is escaped, whatever is in it; the lines stay
        $text = (string)preg_replace_callback('/\{\{.*?\}\}/s', fn ($m) => 'x' . str_repeat("\n", substr_count($m[0], "\n")), $text);
        $count = preg_match_all(self::IN_A_VIEW, $text, $matches, PREG_OFFSET_CAPTURE);
        $this->assertNotFalse($count, 'the search ran: ' . preg_last_error_msg());
        return array_map(fn ($m) => substr_count($text, "\n", 0, (int)$m[1]) + 1, $matches[0]);
    }

    /**
     * @return array<int, int> the lines
     */
    private function inPhp(string $text): array
    {
        $lines = [];
        foreach (explode("\n", $text) as $i => $line) {
            if (preg_match('/(?:\bon\w+|\bdata-[\w-]+|\bx-data)=\\\\?"[^"]*[\'"]\s*\.\s*(?:strval\(|\(string\))?\s*json_encode\(/', $line) === 1) {
                $lines[] = $i + 1;
            }
        }
        return $lines;
    }

    /**
     * @return \Generator<string, string> path => text
     */
    private function files(string $folder, string $end): \Generator
    {
        $root = dirname(__DIR__, 3);
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$folder", \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), $end)) {
                yield str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1)) => (string)file_get_contents($file->getPathname());
            }
        }
    }
}
