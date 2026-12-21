<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Ai\SensitiveDataMasker;
use Exceedone\Exment\Tests\Support\ArrayPlaceholderVault;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The detector of every AI feature (no application needed): what each type finds and what it leaves, the
 * placeholders and their restoring (never inside a link), the fixed mark (BYO AI), the words, labels and patterns of
 * the site, and a text that cannot be checked (masked whole).
 */
class SensitiveDataMaskerTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function maskedProvider(): array
    {
        return [
            'email' => ['連絡先 taro.yamada@example.co.jp へ', '連絡先 [EMAIL_1] へ'],
            'email, full-width at' => ['taro＠example.com', '[EMAIL_1]'],
            'mobile' => ['携帯は090-1234-5678です', '携帯は[PHONE_1]です'],
            'landline, no hyphen' => ['TEL:0312345678', 'TEL:[PHONE_1]'],
            'parentheses' => ['(03)1234-5678', '[PHONE_1]'],
            'parentheses in the middle' => ['03(1234)5678', '[PHONE_1]'],
            'toll free' => ['0120-123-456', '[PHONE_1]'],
            'full-width phone' => ['０３－１２３４－５６７８', '[PHONE_1]'],
            'japan, international' => ['+81 90-1234-5678', '[PHONE_1]'],
            'other country' => ['call +1 415 555 0100', 'call [PHONE_1]'],
            'card' => ['カード 5555-5555-5555-4444 で', 'カード [CREDIT_CARD_1] で'],
            'card of 15 digits' => ['378282246310005', '[CREDIT_CARD_1]'],
            'my number' => ['番号 1234 5678 9018', '番号 [MY_NUMBER_1]'],
            'bank account near 普通' => ['普通 1234567', '普通 [BANK_ACCOUNT_1]'],
            'bank account after its label' => ['口座番号：7654321', '口座番号：[BANK_ACCOUNT_1]'],
            'ip address' => ['サーバー 192.168.1.10 に接続', 'サーバー [IP_ADDRESS_1] に接続'],
            'openai key' => ['key sk-proj-abcdefghijklmnopqrstuvwxyz123456', 'key [API_KEY_1]'],
            'aws key' => ['AKIAIOSFODNN7EXAMPLE', '[API_KEY_1]'],
            'github token' => ['ghp_abcdefghijklmnopqrstuvwxyz0123456789', '[API_KEY_1]'],
            'jwt' => ['eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U', '[API_KEY_1]'],
            'sanctum token' => ['12|abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOP', '[API_KEY_1]'],
            'private key' => ["-----BEGIN RSA PRIVATE KEY-----\nMIIabc\n-----END RSA PRIVATE KEY-----", '[PRIVATE_KEY_1]'],
            'password after its label' => ['password: Abc12345!', 'password: [SECRET_1]'],
            'password in japanese' => ['パスワードは Xy9#mQ2z です', 'パスワードは [SECRET_1] です'],
            'bearer' => ['Authorization: Bearer abcdefghijklmnop1234', 'Authorization: Bearer [SECRET_1]'],
            'random token' => ['token aB3dE5fG7hJ9kL1mN3pQ5rS7tU9', 'token [SECRET_1]'],
            'birth date' => ['生年月日は1990年1月2日', '生年月日は[BIRTH_DATE_1]'],
            'passport' => ['パスポート番号 TK1234567', 'パスポート番号 [ID_NUMBER_1]'],
            'address keeps the region' => ['東京都千代田区丸の内1丁目2-3', '東京都千代田区[ADDRESS_1]'],
            'address with its postal code' => ['〒100-0005 東京都千代田区丸の内1丁目2-3', '[POSTAL_CODE_1] 東京都千代田区[ADDRESS_1]'],
            // values right against each other: each found, none taking a part of the other (as BYO AI did)
            'card against a phone' => ['4111111111111111+81 90-1234-5678', '[CREDIT_CARD_1][PHONE_1]'],
            'card before another number' => ['5555-5555-5555-4444 99-9999-9999', '[CREDIT_CARD_1] 99-9999-9999'],
            'card after an account' => ['口座番号：7654321 5555-5555-5555-4444', '口座番号：[BANK_ACCOUNT_1] [CREDIT_CARD_1]'],
            'my number after a phone' => ['0120-123-456 1234 5678 9018', '[PHONE_1] [MY_NUMBER_1]'],
            'my number before an ip address' => ['1234 5678 9018 192.168.1.10', '[MY_NUMBER_1] [IP_ADDRESS_1]'],
            'my number before a date' => ['1234 5678 9018 2024年12月9日', '[MY_NUMBER_1] 2024年12月9日'],
            'spaced card before a hyphenated number' => ['4111 1111 1111 1111 1234-5678', '[CREDIT_CARD_1] 1234-5678'],
            'two cards' => ['4111111111111111 378282246310005', '[CREDIT_CARD_1] [CREDIT_CARD_2]'],
            'card of the 2 series' => ['2221 0000 0000 0009', '[CREDIT_CARD_1]'],
            'short email domain' => ['a@b.c', '[EMAIL_1]'],
            'email in full width' => ['ｔａｒｏ＠ｅｘａｍｐｌｅ．ｃｏｍ まで', '[EMAIL_1] まで'],
            'account with its branch' => ['口座番号 123-1234567', '口座番号 [BANK_ACCOUNT_1]'],
            'a pin of digits only' => ['password: 12345', 'password: [SECRET_1]'],
            'account, never into the number after it' => ['口座番号：7654321 4024-12-09 1234 5678', '口座番号：[BANK_ACCOUNT_1] 4024-12-09 1234 5678'],
        ];
    }

    #[DataProvider('maskedProvider')]
    public function testMaskedAndRestored(string $text, string $masked): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();

        $this->assertSame($masked, $masker->maskText($text, $vault));
        $this->assertSame($text, $masker->restoreText($masked, $vault));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notMaskedProvider(): array
    {
        return [
            'date' => ['2024-12-09'],
            'date and time' => ['2024-12-09 09:30:00'],
            'date, no separator' => ['20241209'],
            'date and time, 12 digits' => ['202412090930'],
            'zero-padded id' => ['ID 0000012345'],
            'id with a date' => ['ORDER-20241209-0001'],
            'postal code alone' => ['〒123-4567'],
            'number of 10 digits' => ['No.1234567890'],
            'amount' => ['1,234,567,890円'],
            'card failing Luhn' => ['4111 1111 1111 1112'],
            'date-like groups' => ['4024-12-09 1234 5678'],
            '12 digits failing the check digit' => ['123456789012'],
            'corporate number (13 digits)' => ['1234567890123'],
            'version' => ['バージョン 2.10.3.1 にアップデート'],
            'uuid' => ['レコード 550e8400-e29b-41d4-a716-446655440000 を更新'],
            'column name' => ['column_a1b2c3d4e5f6a7b8c9d0 を見て'],
            'password, no value' => ['パスワードは忘れました'],
            'password, a design word' => ['password: required'],
            'bank word without a number' => ['普通預金の口座'],
            'a region without a street number' => ['大阪府大阪市の顧客'],
            'already a placeholder' => ['宛先は [EMAIL_1] です'],
            'my number shape inside a failing card' => ['4111 1111 1111 1112'],
            'my number shape inside a failing card, then a sentence' => ['4111 1111 1111 1112。'],
            'date and time of 16 digits' => ['2024120909301920'],
            'a count after a secret label' => ['トークン：1,100 ／ 50,000'],
        ];
    }

    #[DataProvider('notMaskedProvider')]
    public function testNotMasked(string $text): void
    {
        $vault = new ArrayPlaceholderVault();

        $this->assertSame($text, (new SensitiveDataMasker())->maskText($text, $vault));
        $this->assertTrue($vault->isEmpty());
    }

    public function testTheSameValueGetsTheSamePlaceholderAndComesBackWithoutItsLabel(): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();

        $this->assertSame('[EMAIL_1] と [EMAIL_2] と [EMAIL_1]', $masker->maskText('a@example.com と b@example.com と a@example.com', $vault));
        // the next turn: the value is known, also where nothing tells it is a password
        $masker->maskText('password: Abc12345!', $vault);
        $this->assertSame('前の [SECRET_1] で', $masker->maskText('前の Abc12345! で', $vault));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function placeholderFormProvider(): array
    {
        return [
            'as sent' => ['[EMAIL_1]'],
            'full-width brackets' => ['［EMAIL_1］'],
            'lenticular brackets' => ['【EMAIL_1】'],
            'lower case' => ['[email_1]'],
            'space' => ['[EMAIL 1]'],
            'hyphen' => ['[EMAIL-1]'],
            'markdown escapes' => ['\[EMAIL\_1\]'],
            'full-width digit' => ['[EMAIL_１]'],
            'angle brackets' => ['<EMAIL_1>'],
            'braces' => ['{EMAIL_1}'],
        ];
    }

    #[DataProvider('placeholderFormProvider')]
    public function testTheFormsTheAiWritesAPlaceholderIn(string $written): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();
        $masker->maskText('taro@example.com', $vault);

        $this->assertSame('宛先 taro@example.com', $masker->restoreText('宛先 ' . $written, $vault));
    }

    public function testAMultiWordTypeWithMarkdownEscapesAndAnUnknownPlaceholder(): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();
        $masker->maskText('AKIAIOSFODNN7EXAMPLE', $vault);

        $this->assertSame('AKIAIOSFODNN7EXAMPLE', $masker->restoreText('\[API\_KEY\_1\]', $vault));
        $this->assertSame('[PHONE_9] stays', $masker->restoreText('[PHONE_9] stays', $vault));
    }

    public function testJsonInAStringIsMaskedValueByValue(): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();

        $masked = $masker->mask(['draft' => '{"to":"a@example.com","n":1.0}', 'n' => 3, 'plain' => '{"x":"nothing"}'], $vault);

        $this->assertSame('{"to":"[EMAIL_1]","n":1.0}', $masked['draft']);
        $this->assertSame(3, $masked['n']);
        // untouched JSON keeps its exact bytes
        $this->assertSame('{"x":"nothing"}', $masked['plain']);
        $this->assertSame('{"to":"a@example.com","n":1.0}', $masker->restore($masked, $vault)['draft']);
    }

    public function testOnlyTheTypesGiven(): void
    {
        $masker = new SensitiveDataMasker(['EMAIL']);

        $this->assertSame('[EMAIL_1] 090-1234-5678 東京都千代田区丸の内1丁目2-3', $masker->maskText('a@example.com 090-1234-5678 東京都千代田区丸の内1丁目2-3', new ArrayPlaceholderVault()));
        $this->assertSame('a@example.com', (new SensitiveDataMasker([]))->maskText('a@example.com', new ArrayPlaceholderVault()));
    }

    public function testTheAddressWithoutTheRegionKept(): void
    {
        $masker = new SensitiveDataMasker(null, ['keep_region' => false]);

        $this->assertSame('住所 [ADDRESS_1]', $masker->maskText('住所 〒100-0005 東京都千代田区丸の内1丁目2-3', new ArrayPlaceholderVault()));
    }

    public function testTheWordsLabelsAndPatternsOfTheTenantAreAlwaysOn(): void
    {
        $masker = new SensitiveDataMasker([], [
            'terms' => ['株式会社サンプル', 'Project X' => 'PROJECT'],
            'labels' => ['顧客番号', 'Customer ID'],
            'patterns' => [
                ['name' => '社員番号', 'regex' => '(EMP-[0-9]{6})u'],
                ['name' => 'order', 'regex' => '/ORD-(?<v>\d{4})/'],
                'TICKET' => '/TK-\d{3}/',
            ],
        ]);
        $vault = new ArrayPlaceholderVault();

        $masked = $masker->maskText('株式会社サンプル の Project X、顧客番号: C-0001、Customer ID: 77, EMP-123456 ORD-2024 TK-123', $vault);

        $this->assertSame('[TERM_1] の [PROJECT_1]、顧客番号: [LABELED_1]、Customer ID: [CUSTOMER_ID_1], [CUSTOM_1] ORD-[ORDER_1] [TICKET_1]', $masked);
    }

    public function testAPatternThatDoesNotCompileIsLeftOut(): void
    {
        $masker = new SensitiveDataMasker([], ['patterns' => [['name' => 'bad', 'regex' => '/(/']]]);

        $this->assertSame('abc', $masker->maskText('abc', new ArrayPlaceholderVault()));
    }

    public function testTheMarkOfByoAiAndWhatIsCounted(): void
    {
        $masker = new SensitiveDataMasker(null, ['terms' => ['株式会社サンプル'], 'patterns' => [['name' => '社員番号', 'regex' => '(EMP-[0-9]{6})u']]]);
        $counted = [];

        $text = $masker->redactText('株式会社サンプル a@example.com 03-1234-5678 090-1234-5678 EMP-123456', '＊＊＊', function (string $name) use (&$counted) {
            $counted[] = $name;
        });

        $this->assertSame('＊＊＊ ＊＊＊ ＊＊＊ ＊＊＊ ＊＊＊', $text);
        sort($counted);
        // never the value: a word of the site is counted as "term"
        $this->assertSame(['email', 'phone', 'phone', 'term', '社員番号'], $counted);
    }

    public function testATextThatIsNotUtf8IsMaskedWhole(): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();
        $text = "abc\xff\xfe";

        $this->assertSame('[TEXT_1]', $masker->maskText($text, $vault));
        $this->assertSame($text, $masker->restoreText('[TEXT_1]', $vault));

        $counted = [];
        $this->assertSame('＊＊＊', $masker->redactText($text, '＊＊＊', function (string $name) use (&$counted) {
            $counted[] = $name;
        }));
        $this->assertSame(['text'], $counted);
    }

    public function testATextAPatternFailsOnIsMaskedWhole(): void
    {
        $jit = ini_get('pcre.jit');
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '100');
        try {
            $masker = new SensitiveDataMasker([], ['patterns' => [['name' => 'slow', 'regex' => '/(a+)+$/']]]);
            $counted = [];

            $masked = $masker->redactText(str_repeat('a', 40) . 'b', '＊＊＊', function (string $name) use (&$counted) {
                $counted[] = $name;
            });

            $this->assertSame('＊＊＊', $masked);
            $this->assertSame(['slow'], $counted);
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
            ini_set('pcre.jit', (string) $jit);
        }
    }

    public function testTypeNames(): void
    {
        $this->assertSame('CUSTOMER_ID', SensitiveDataMasker::typeName('Customer ID', 'X'));
        $this->assertSame('X', SensitiveDataMasker::typeName('顧客番号', 'X'));
        $this->assertSame('X', SensitiveDataMasker::typeName(null, 'X'));
    }

    public function testTheChecks(): void
    {
        $this->assertTrue(SensitiveDataMasker::myNumberCheck('123456789018'));
        $this->assertFalse(SensitiveDataMasker::myNumberCheck('123456789012'));
        $this->assertFalse(SensitiveDataMasker::myNumberCheck('12345678901'));
        $this->assertTrue(SensitiveDataMasker::luhn('4111111111111111'));
        $this->assertFalse(SensitiveDataMasker::luhn('4111111111111112'));
        $this->assertFalse(SensitiveDataMasker::luhn('41x1'));
    }

    public function testTheTermsAreFoundWhateverTheCaseOfTheLetters(): void
    {
        $masker = new SensitiveDataMasker([], ['terms' => ['Project Falcon']]);
        $vault = new ArrayPlaceholderVault();
        $this->assertSame('[TERM_1] / [TERM_2] / [TERM_1]', $masker->maskText('project falcon / PROJECT FALCON / project falcon', $vault));
        // each written form comes back as it was
        $this->assertSame('project falcon / PROJECT FALCON', $masker->restoreText('[TERM_1] / [TERM_2]', $vault));
    }

    public function testAPasswordInAUrlIsMaskedAndNotPutBackIntoTheUrl(): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();

        $this->assertSame('https://[SECRET_1]@db.example.com/', $masker->maskText('https://admin:s3cret@db.example.com/', $vault));
        // the answer of the AI: inside the URL it stays a placeholder, outside it the value comes back
        $this->assertSame('https://[SECRET_1]@db.example.com/ (admin:s3cret)', $masker->restoreText('https://[SECRET_1]@db.example.com/ ([SECRET_1])', $vault));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function linkProvider(): array
    {
        return [
            'url' => ['https://example.com/?q=[EMAIL_1]'],
            'url, a form the AI writes' => ['https://example.com/?q=【EMAIL_1】&x=1'],
            'url, braces' => ['https://example.com/{EMAIL_1}'],
            'url, markdown escapes' => ['https://example.com/?q=\[EMAIL\_1\]'],
            'url without a scheme' => ['www.example.com/[EMAIL_1]'],
            'url without its scheme' => ['//example.com/[EMAIL_1]'],
            'autolink' => ['<https://example.com/?q=[EMAIL_1]>'],
            'markdown link, in the url' => ['[見る](https://example.com/?q=[EMAIL_1])'],
            'markdown link, in the text' => ['[[EMAIL_1]](https://example.com/)'],
            'markdown image' => ['![](https://example.com/p.png?q=[EMAIL_1])'],
            'markdown image, in the alt' => ['![[EMAIL_1]](https://example.com/p.png)'],
            'markdown link, a relative url' => ['[送る](/send?to=[EMAIL_1])'],
            'html' => ['<img src="https://example.com/p.png?q=[EMAIL_1]">'],
        ];
    }

    #[DataProvider('linkProvider')]
    public function testNotPutBackInsideALink(string $answer): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();
        $this->assertSame('[EMAIL_1]', $masker->maskText('taro@example.com', $vault));

        $this->assertSame($answer, $masker->restoreText($answer, $vault));
        // the same placeholder outside the link comes back
        $this->assertSame($answer . "\n宛先は taro@example.com です", $masker->restoreText($answer . "\n宛先は [EMAIL_1] です", $vault));
        $this->assertSame(['answer' => $answer], $masker->restore(['answer' => $answer], $vault));
    }

    public function testPutBackNextToALink(): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();
        $masker->maskText('taro@example.com 090-1234-5678', $vault);

        // Japanese text right after a URL, a link and a placeholder side by side, a placeholder in brackets
        $this->assertSame('詳細は https://example.com/help をご覧ください。taro@example.com まで', $masker->restoreText('詳細は https://example.com/help をご覧ください。[EMAIL_1] まで', $vault));
        $this->assertSame('https://example.com/help、taro@example.com', $masker->restoreText('https://example.com/help、[EMAIL_1]', $vault));
        $this->assertSame('[ヘルプ](https://example.com/help) taro@example.com', $masker->restoreText('[ヘルプ](https://example.com/help) [EMAIL_1]', $vault));
        $this->assertSame('電話 (090-1234-5678)', $masker->restoreText('電話 ([PHONE_1])', $vault));
        $this->assertSame('TEL:090-1234-5678', $masker->restoreText('TEL:[PHONE_1]', $vault));
    }

    public function testThePatternsLeftOutAreTold(): void
    {
        $masker = new SensitiveDataMasker([], ['patterns' => ['ok' => '/EMP-[0-9]{6}/', 'bad' => 'EMP-[', 'plain' => 'no delimiters']]);
        $this->assertSame(['bad', 'plain'], $masker->invalidPatterns());
        $this->assertSame('[OK_1]', $masker->maskText('EMP-123456', new ArrayPlaceholderVault()));
    }
}
