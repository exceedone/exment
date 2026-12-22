<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\Support\ArrayPlaceholderVault;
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
            // the types added with SensitiveDataMasker (one detector for every AI feature)
            'api key' => ['key sk-proj-abcdefghijklmnopqrstuvwxyz123456', "key $m", 'api_key'],
            'aws key' => ['AKIAIOSFODNN7EXAMPLE', $m, 'api_key'],
            'private key' => ["-----BEGIN RSA PRIVATE KEY-----\nMIIabc\n-----END RSA PRIVATE KEY-----", $m, 'private_key'],
            'password after its label' => ['password: Abc12345!', "password: $m", 'secret'],
            'bearer' => ['Authorization: Bearer abcdefghijklmnop1234', "Authorization: Bearer $m", 'secret'],
            'ip address' => ['サーバー 192.168.1.10 に接続', "サーバー $m に接続", 'ip_address'],
            'birth date' => ['生年月日は1990年1月2日', "生年月日は$m", 'birth_date'],
            'passport' => ['パスポート番号 TK1234567', "パスポート番号 $m", 'id_number'],
            'address keeps the region' => ['東京都千代田区丸の内1丁目2-3', "東京都千代田区$m", 'address'],
            'postal code' => ['〒123-4567', $m, 'address'],
            'postal code beginning with 0' => ['〒060-0001', $m, 'address'],
            'postal code after its label' => ['郵便番号: 060-0001', "郵便番号: $m", 'address'],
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
            'a number like a postal code' => ['123-4567'],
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
            'region only' => ['東京都千代田区'],
            'version string' => ['laravel/framework v12.1.0'],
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

    public function testTheNewTypesTurnedOff(): void
    {
        $off = [AiMasking::API_KEY, AiMasking::PRIVATE_KEY, AiMasking::SECRET, AiMasking::IP_ADDRESS, AiMasking::BIRTH_DATE, AiMasking::ID_NUMBER, AiMasking::ADDRESS];
        AiMasking::save(true, $off, []);
        $text = 'AKIAIOSFODNN7EXAMPLE password: Abc12345! 192.168.1.10 生年月日は1990年1月2日 東京都千代田区丸の内1丁目2-3';
        $this->assertSame($text, AiMasking::mask($text));
        $this->assertSame([], AiMasking::takeCounts());
        $this->assertSame($off, AiMasking::settings()['off']);

        // a type that is not one of the defaults is not kept
        AiMasking::save(true, ['nothing', AiMasking::EMAIL], []);
        $this->assertSame([AiMasking::EMAIL], AiMasking::settings()['off']);
    }

    public function testTheTermsAndTheLabels(): void
    {
        [$terms, $errors] = AiMasking::parseLines("Project Falcon\n\n  株式会社サンプル  \nProject Falcon", 'terms');
        $this->assertSame([], $errors);
        $this->assertSame(['Project Falcon', '株式会社サンプル'], $terms);
        [$labels, $errors] = AiMasking::parseLines("顧客番号\n担当者", 'labels');
        $this->assertSame([], $errors);

        AiMasking::save(true, [], [], $terms, $labels);
        $this->assertSame($terms, AiMasking::settings()['terms']);
        $this->assertSame($labels, AiMasking::settings()['labels']);
        AiMasking::takeCounts();

        $m = AiMasking::MASK;
        $this->assertSame("{$m}の件、{$m}様より。顧客番号: {$m}", AiMasking::mask('Project Falconの件、株式会社サンプル様より。顧客番号: C-0012'));
        $this->assertSame(['term' => 2, '顧客番号' => 1], AiMasking::takeCounts());

        // the words and the labels are the administrator's own: kept when every default type is off
        AiMasking::save(true, AiMasking::DEFAULTS, [], $terms, $labels);
        $this->assertSame("{$m} a@example.com", AiMasking::mask('Project Falcon a@example.com'));
    }

    public function testTheLinesOfTheTermsAndTheLabels(): void
    {
        // a term of one character would mask too much; a line too long is refused
        [$terms, $errors] = AiMasking::parseLines("x\nok\n" . str_repeat('a', AiMasking::MAX_TERM_LENGTH + 1), 'terms');
        $this->assertSame(['ok'], $terms);
        $this->assertCount(2, $errors);

        [$labels, $errors] = AiMasking::parseLines("x\n" . str_repeat('a', AiMasking::MAX_NAME_LENGTH + 1), 'labels');
        $this->assertSame(['x'], $labels);
        $this->assertCount(1, $errors);

        [, $errors] = AiMasking::parseLines(implode("\n", array_map(fn ($i) => "term$i", range(1, AiMasking::MAX_TERMS + 1))), 'terms');
        $this->assertCount(1, $errors);
        [, $errors] = AiMasking::parseLines(implode("\n", array_map(fn ($i) => "label$i", range(1, AiMasking::MAX_LABELS + 1))), 'labels');
        $this->assertCount(1, $errors);
    }

    public function testTheMaskerWithPlaceholdersFollowsTheSettings(): void
    {
        $vault = new ArrayPlaceholderVault();
        $this->assertSame('[PHONE_1] [EMAIL_1]', AiMasking::masker()->maskText('03-1234-5678 a@example.com', $vault));

        AiMasking::save(true, [AiMasking::PHONE], []);
        $vault = new ArrayPlaceholderVault();
        $this->assertSame('03-1234-5678 [EMAIL_1]', AiMasking::masker()->maskText('03-1234-5678 a@example.com', $vault));

        // an administrator's pattern: its name is the type of the placeholder
        AiMasking::save(true, [], [['name' => 'emp', 'regex' => 'EMP-[0-9]{6}']]);
        $vault = new ArrayPlaceholderVault();
        $this->assertSame('担当 [EMP_1]', AiMasking::masker()->maskText('担当 EMP-123456', $vault));
    }

    public function testTheExtraSettingsOfTheOperator(): void
    {
        config(['exment.ai_masking_extra' => ['terms' => 'Falcon,Hawk', 'labels' => '{"社員コード":"EMPLOYEE"}', 'patterns' => ['ticket' => '/TK-[0-9]{4}/'], 'keep_region' => false]]);
        AiMasking::reset();
        $vault = new ArrayPlaceholderVault();
        $this->assertSame('[TERM_1] [TERM_2] 社員コード: [EMPLOYEE_1] [TICKET_1] [ADDRESS_1]', AiMasking::masker()->maskText('Falcon Hawk 社員コード: A123 TK-1234 東京都千代田区丸の内1丁目2-3', $vault));
    }

    public function testTheOperatorIsToldOfSettingsThatCannotBeUsed(): void
    {
        $log = \Illuminate\Support\Facades\Log::spy();
        config(['exment.ai_masking_extra' => ['labels' => '{"broken"', 'patterns' => ['ok' => '/X-[0-9]{3}/', 'bad' => 'X-[']]]);
        AiMasking::reset();
        $this->assertSame('[OK_1]', AiMasking::masker()->maskText('X-123', new ArrayPlaceholderVault()));
        $log->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => str_contains($message, 'EXMENT_AI_MASKING')
            && $context === ['not_json' => ['labels'], 'invalid_patterns' => ['bad']])->once();
    }

    public function testTheWordsAreNotKeptInTheOperationLog(): void
    {
        $columns = \Exceedone\Exment\Middleware\LogOperation::getHideColumnsByPath(trim(admin_base_path('ai_masking'), '/'));
        foreach (['terms', 'labels', 'patterns'] as $name) {
            $this->assertContains($name, $columns);
        }
        $this->assertNotContains('terms', \Exceedone\Exment\Middleware\LogOperation::getHideColumnsByPath(trim(admin_base_path('data/x'), '/')));
    }

    public function testAPostalCodeIsToldByTheNameOfItsField(): void
    {
        $m = AiMasking::MASK;
        $this->assertSame(['zip' => $m, 'code' => '100-0000', 'rows' => [['postal_code' => $m]]], AiMasking::maskValue(['zip' => '100-0000', 'code' => '100-0000', 'rows' => [['postal_code' => '1000000']]]));
        $this->assertSame(['address' => 2], AiMasking::takeCounts());
        // the name and the label of a column
        $this->assertSame($m, AiMasking::maskValue('100-0000', 'zip01 郵便番号'));
        $this->assertSame('100-0000', AiMasking::maskValue('100-0000', 'code 商品コード'));
        AiMasking::save(true, [AiMasking::ADDRESS], []);
        $this->assertSame(['zip' => '100-0000'], AiMasking::maskValue(['zip' => '100-0000']));
    }

    public function testALongTextIsMaskedFirstAndCutAfter(): void
    {
        $m = AiMasking::MASK;
        // the phone number is at the place of the cut: never a part of it
        foreach ([0, 1, 5, 11, 12, 13] as $before) {
            $text = str_repeat('あ', 100 - $before) . '03-0000-0000' . str_repeat('い', 1000);
            foreach ([AiMasking::maskStart($text, 100), AiMasking::maskStart($text, 300, true)] as $start) {
                $this->assertDoesNotMatchRegularExpression('/[0-9]/', $start, "$before");
                $this->assertStringStartsWith(str_repeat('あ', 87), $start);
            }
            $this->assertSame(100, mb_strlen(AiMasking::maskStart($text, 100)));
        }
        // the end of what is read (more than asked) is not given either, however much is masked before it
        $text = str_repeat('taro.yamada.0123456789@example.com ', 40) . '03-0000-0000';
        for ($length = 20; $length < 60; $length += 7) {
            $this->assertDoesNotMatchRegularExpression('/[0-9a-z]/', AiMasking::maskStart($text, $length));
        }
        $this->assertSame("a $m", AiMasking::maskStart('a 03-0000-0000', 100));
        $this->assertSame('abc', AiMasking::maskStart('abcdef', 3));
        AiMasking::save(false, [], []);
        $this->assertSame(str_repeat('あ', 50), AiMasking::maskStart(str_repeat('あ', 1000), 50));
    }

    public function testAFailedCheckMasksTheWholeText(): void
    {
        $this->assertSame(AiMasking::MASK, AiMasking::mask("bad \xff utf-8"));
        $this->assertSame(['text' => 1], AiMasking::takeCounts());
    }

    public function testTheChecks(): void
    {
        $this->assertTrue(AiMasking::myNumberCheck('123456789018'));
        $this->assertFalse(AiMasking::myNumberCheck('123456789012'));
        $this->assertTrue(AiMasking::luhn('4111111111111111'));
        $this->assertFalse(AiMasking::luhn('4111111111111112'));
    }
}
