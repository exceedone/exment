<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Middleware\LimitInputKeyBytes;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;

/**
 * The keys of the input counted before TrimStrings (CVE-2026-142612, GHSA-8h64-cpq2-9h2g): the
 * same request as Laravel 12.74.0's testRejectsAmplifiedJsonKeys is refused with 413.
 */
class LimitInputKeyBytesTest extends UnitTestBase
{
    /**
     * @return array<int, array<int, mixed>>
     */
    public static function amplifiedValues(): array
    {
        return [[0], [' value '], [''], [[]]];
    }

    /**
     * @dataProvider amplifiedValues
     */
    public function testRejectsAmplifiedJsonKeys(mixed $value): void
    {
        $key = str_repeat('è', 197499);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            $key => array_fill(0, 100, $value),
        ], JSON_UNESCAPED_UNICODE) ?: '');

        try {
            (new LimitInputKeyBytes())->handle($request, function () {
                $this->fail('An amplified request should not reach the next middleware.');
            });
            $this->fail('An amplified request should be rejected.');
        } catch (PostTooLargeException $e) {
            $this->assertSame(413, $e->getStatusCode());
        }
    }

    public function testTheKeysAreCountedWithTheirPrefixes(): void
    {
        // "foo" (3) and "foo.bar" (7): 10 bytes
        $limit = fn (int $max) => new class ($max) extends LimitInputKeyBytes {
            public function __construct(private int $max)
            {
            }

            protected function countArray(array $data, int $prefixLength): void
            {
                parent::countArray($data, $prefixLength);
                if ($this->keyBytes > $this->max) {
                    throw new PostTooLargeException('over');
                }
            }
        };
        $passed = false;
        $limit(10)->handle(new Request(['foo' => ['bar' => 'value']]), function () use (&$passed) {
            $passed = true;
        });
        $this->assertTrue($passed, '10 bytes pass a limit of 10');

        $this->expectException(PostTooLargeException::class);
        $limit(9)->handle(new Request(['foo' => ['bar' => 'value']]), function () {
        });
    }

    public function testAnOrdinaryRequestGoesOn(): void
    {
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'value' => ['text' => str_repeat('a', 1000), 'list' => range(1, 1000)],
        ]) ?: '');
        $reached = false;
        (new LimitInputKeyBytes())->handle($request, function () use (&$reached) {
            $reached = true;
        });
        $this->assertTrue($reached);
    }

    public function testItRunsBeforeTrimStrings(): void
    {
        // the global middleware of the kernel (Laravel 10 has no getGlobalMiddleware())
        $kernel = app(\Illuminate\Contracts\Http\Kernel::class);
        $property = new \ReflectionProperty($kernel, 'middleware');
        $property->setAccessible(true);
        $middleware = array_values((array) $property->getValue($kernel));
        $mine = array_search(LimitInputKeyBytes::class, $middleware, true);
        $this->assertNotFalse($mine, 'registered as a global middleware');
        foreach ($middleware as $index => $class) {
            if (is_string($class) && (is_a($class, \Illuminate\Foundation\Http\Middleware\TrimStrings::class, true)
                || is_a($class, \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class, true))) {
                $this->assertLessThan($index, $mine, $class . ' comes after it');
            }
        }
        $this->assertSame(0, $mine, 'the first of all');
    }
}
