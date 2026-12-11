<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Tests\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * BYO AI (ISS03067): the masking of the texts given to an AI. The forms of Japan are masked, the
 * numbers that only look like them (dates, ids, postal codes, amounts) are not; the settings turn
 * the forms off one by one and add patterns; what was masked is counted by pattern.
 */
class AiMaskingTest extends UnitTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        AiMasking::save(true, [], []);
        AiMasking::takeCounts();
    }

    protected function tearDown(): void
    {
        AiMasking::reset();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function maskedProvider(): array
    {
        $m = AiMasking::MASK;
        return [
            'landline' => ['電話 03-1234-5678 まで', "電話 $m まで", 'phone'],
            'mobile' => ['携帯は090-1234-5678です', "携帯は{$m}です", 'phone'],
            'mobile, no hyphen' => ['09012345678', $m, 'phone'],
            'landline, no hyphen' => ['TEL:0312345678', "TEL:$m", 'phone'],
            'parentheses' => ['(03)1234-5678', $m, 'phone'],
            'parentheses in the middle' => ['03(1234)5678', $m, 'phone'],
            'toll free' => ['0120-123-456', $m, 'phone'],
            'full width' => ['０３－１２３４－５６７８', $m, 'phone'],
            'international' => ['+81 90-1234-5678', $m, 'phone'],
            'email' => ['連絡先 taro.yamada@example.co.jp へ', "連絡先 $m へ", 'email'],
            'card with spaces' => ['4111 1111 1111 1111', $m, 'credit_card'],
            'card with hyphens' => ['カード 5555-5555-5555-4444 で', "カード $m で", 'credit_card'],
            'card, no separator' => ['4111111111111111', $m, 'credit_card'],
            'card of 15 digits' => ['378282246310005', $m, 'credit_card'],
            'my number' => ['番号 123456789018', "番号 $m", 'my_number'],
            'my number with spaces' => ['1234 5678 9018', $m, 'my_number'],
            'bank account' => ['普通 1234567', "普通 $m", 'bank_account'],
            'bank account with words' => ['口座番号：7654321', "口座番号：$m", 'bank_account'],
        ];
    }

    #[DataProvider('maskedProvider')]
    public function testMasked(string $text, string $masked, string $pattern): void
    {
        $this->assertSame($masked, AiMasking::mask($text));
        $this->assertSame([$pattern => 1], AiMasking::takeCounts());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notMaskedProvider(): array
    {
        return [
            'date' => ['2024-12-09'],
            'date and time' => ['2024-12-09 09:30:00'],
            'date with slashes' => ['2024/12/09'],
            'date, no separator' => ['20241209'],
            'date and time, 12 digits' => ['202412090930'],
            'date in Japanese' => ['2024年12月9日'],
            'zero-padded id' => ['ID 0000012345'],
            'id with a date' => ['ORDER-20241209-0001'],
            'postal code' => ['〒123-4567'],
            'postal code beginning with 0' => ['〒060-0001'],
            'number of 10 digits' => ['No.1234567890'],
            'amount' => ['1,234,567,890円'],
            'card failing Luhn' => ['4111 1111 1111 1112'],
            'card-like beginning with 1' => ['1234567812345678'],
            'date-like groups' => ['4024-12-09 1234 5678'],
            '12 digits failing the check digit' => ['123456789012'],
            'corporate number (13 digits)' => ['1234567890123'],
            'version' => ['7.5.0'],
            'bank word without a number' => ['普通預金の口座'],
            'phone words' => ['電話番号は不明'],
        ];
    }

    #[DataProvider('notMaskedProvider')]
    public function testNotMasked(string $text): void
    {
        $this->assertSame($text, AiMasking::mask($text));
        $this->assertSame([], AiMasking::takeCounts());
    }

    public function testCountsAndValues(): void
    {
        $value = AiMasking::maskValue([
            'a' => '03-1234-5678 / 090-1234-5678',
            'b' => ['x' => 'mail: a@example.com'],
            'c' => 12,
            'd' => null,
        ]);
        $this->assertSame(['a' => AiMasking::MASK . ' / ' . AiMasking::MASK, 'b' => ['x' => 'mail: ' . AiMasking::MASK], 'c' => 12, 'd' => null], $value);
        $counts = AiMasking::takeCounts();
        $this->assertSame(['email' => 1, 'phone' => 2], $counts);
        $this->assertSame('email:1,phone:2', AiMasking::countsText($counts));
        $this->assertNull(AiMasking::countsText([]));
        // counted again from 0
        $this->assertSame([], AiMasking::takeCounts());
    }

    public function testTheSettings(): void
    {
        $this->assertTrue(AiMasking::enabled(), 'on by default');

        // a default form turned off
        AiMasking::save(true, [AiMasking::PHONE], []);
        $this->assertSame('03-1234-5678 ' . AiMasking::MASK, AiMasking::mask('03-1234-5678 a@example.com'));

        // a form of the administrators: the whole match, counted by its name
        [$patterns, $errors] = AiMasking::parsePatterns("社員番号: EMP-[0-9]{6}\n\nslash: a/b");
        $this->assertSame([], $errors);
        $this->assertSame([['name' => '社員番号', 'regex' => 'EMP-[0-9]{6}'], ['name' => 'slash', 'regex' => 'a/b']], $patterns);
        AiMasking::save(true, [], $patterns);
        AiMasking::takeCounts();
        $this->assertSame('担当 ' . AiMasking::MASK . ' と ' . AiMasking::MASK, AiMasking::mask('担当 EMP-123456 と a/b'));
        $this->assertSame(['slash' => 1, '社員番号' => 1], AiMasking::takeCounts());
        $this->assertSame("社員番号: EMP-[0-9]{6}\nslash: a/b", AiMasking::patternsText(AiMasking::settings()['patterns']));

        // off: nothing masked
        AiMasking::save(false, [], $patterns);
        $this->assertSame('03-1234-5678 EMP-123456', AiMasking::mask('03-1234-5678 EMP-123456'));
    }

    public function testTheLinesOfThePatterns(): void
    {
        [$patterns, $errors] = AiMasking::parsePatterns("no name\nbad: [\n: x\nok: x+");
        $this->assertSame([['name' => 'ok', 'regex' => 'x+']], $patterns);
        $this->assertCount(3, $errors);
        $this->assertFalse(AiMasking::validRegex('('));
        $this->assertTrue(AiMasking::validRegex('(a|b)'));

        $many = implode("\n", array_map(fn ($i) => "p$i: x$i", range(1, AiMasking::MAX_PATTERNS + 1)));
        [, $errors] = AiMasking::parsePatterns($many);
        $this->assertCount(1, $errors);
    }

    public function testTheChecks(): void
    {
        $this->assertTrue(AiMasking::myNumberCheck('123456789018'));
        $this->assertFalse(AiMasking::myNumberCheck('123456789012'));
        $this->assertTrue(AiMasking::luhn('4111111111111111'));
        $this->assertFalse(AiMasking::luhn('4111111111111112'));
    }
}
