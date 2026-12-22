<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Ai\SensitiveDataMasker;
use Exceedone\Exment\Tests\Support\ArrayPlaceholderVault;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The detector of every AI feature (no application needed): what each type finds and what it leaves, the
 * placeholders and their restoring (never inside a link; also an answer in parts), the fixed mark (BYO AI), the
 * words, labels and patterns of the site, and a text that cannot be checked (masked whole).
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

    public function testAPasswordInAUrlIsMaskedWithTheUrlAndNotPutBackIntoAnotherUrl(): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();

        $this->assertSame('[URL_1]', $masker->maskText('https://admin:s3cret@db.example.com/', $vault));
        // the answer of the AI: the whole URL comes back; in another URL it stays a placeholder
        $this->assertSame('https://admin:s3cret@db.example.com/ https://db.example.com/?u=[URL_1]', $masker->restoreText('[URL_1] https://db.example.com/?u=[URL_1]', $vault));
        // the fixed mark (no placeholders): only the password, as before
        $this->assertSame('https://＊＊＊@db.example.com/', $masker->redactText('https://admin:s3cret@db.example.com/', '＊＊＊'));
    }

    /**
     * Where a placeholder stays as it is: it would become a part of an address.
     *
     * @return array<string, array{0: string}>
     */
    public static function linkProvider(): array
    {
        return [
            'url' => ['https://example.com/?q=[EMAIL_1]'],
            'url, a form the AI writes' => ['https://example.com/?q=【EMAIL_1】&x=1'],
            'url, braces' => ['https://example.com/{EMAIL_1}'],
            'url, markdown escapes' => ['https://example.com/?q=\[EMAIL\_1\]'],
            'url, escaped slashes (json)' => ['https:\/\/example.com\/?q=[EMAIL_1]'],
            'url without a scheme' => ['www.example.com/[EMAIL_1]'],
            'url without its scheme' => ['//example.com/[EMAIL_1]'],
            'autolink' => ['<https://example.com/?q=[EMAIL_1]>'],
            'markdown link, in the url' => ['[見る](https://example.com/?q=[EMAIL_1])'],
            'markdown image' => ['![](https://example.com/p.png?q=[EMAIL_1])'],
            'markdown link, a relative url' => ['[送る](/send?to=[EMAIL_1])'],
            'markdown link, a title' => ['[見る](https://example.com/ "[EMAIL_1]")'],
            // 1. the target in angle brackets
            'markdown link, angle brackets' => ['[x](<https://example.com/?q=[EMAIL_1]>)'],
            'markdown link, angle brackets with a parenthesis' => ['[x](<https://example.com/a)b?q=[EMAIL_1]>)'],
            'markdown link, angle brackets with a space' => ['[x](<https://example.com/a b?q=[EMAIL_1]>)'],
            'markdown image, angle brackets' => ['![x](</p.png?q=[EMAIL_1]> "t")'],
            // 2. reference definitions (the whole line)
            'reference definition, angle brackets' => ['[r]: <https://example.com/?q=[EMAIL_1]>'],
            'reference definition' => ['[r]: https://example.com/?q=[EMAIL_1]'],
            'reference definition, a relative url and a title' => ['[r]: /send?to=[EMAIL_1] "送る"'],
            'reference definition, indented' => ['   [r]: /send?to=[EMAIL_1]'],
            'reference definition, the label' => ['[EMAIL_1]: https://example.com/'],
            // 3. parentheses in the URL
            'url with parentheses' => ['https://ja.wikipedia.org/wiki/X_(Y)?q=[EMAIL_1]'],
            'url with parentheses, in them' => ['https://ja.wikipedia.org/wiki/X_([EMAIL_1])'],
            'url with parentheses, in a link' => ['[t](https://ja.wikipedia.org/wiki/X_(Y)/[EMAIL_1])'],
            // 5. Japanese text right after the URL: the URL ends there, what is in it stays
            'url, japanese right after it' => ['https://example.com/a[EMAIL_1]詳しくは'],
            'html' => ['<img src="https://example.com/p.png?q=[EMAIL_1]">'],
            'html, a relative url' => ['<a href="/send?to=[EMAIL_1]">送る</a>'],
            'html, single quotes' => ["<img src='/p.png?q=[EMAIL_1]'>"],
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

    /**
     * Where a placeholder comes back: the answer as it is read, also the text of a link and right next to a link.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function nextToALinkProvider(): array
    {
        return [
            'markdown link, in the text' => ['[[EMAIL_1]](https://example.com/)', '[taro@example.com](https://example.com/)'],
            'markdown image, in the alt' => ['![[EMAIL_1]](https://example.com/p.png)', '![taro@example.com](https://example.com/p.png)'],
            'markdown link, the text and the target' => ['[[EMAIL_1]](mailto:[EMAIL_1])', '[taro@example.com](mailto:[EMAIL_1])'],
            'japanese after a url' => ['詳細は https://example.com/help をご覧ください。[EMAIL_1] まで', '詳細は https://example.com/help をご覧ください。taro@example.com まで'],
            'a comma after a url' => ['https://example.com/help、[EMAIL_1]', 'https://example.com/help、taro@example.com'],
            'after a link' => ['[ヘルプ](https://example.com/help) [EMAIL_1]', '[ヘルプ](https://example.com/help) taro@example.com'],
            'in parentheses' => ['電話 ([PHONE_1])', '電話 (090-1234-5678)'],
            'after a colon' => ['TEL:[PHONE_1]', 'TEL:090-1234-5678'],
            // 1.
            'after a link with angle brackets' => ['[x](<https://example.com/a)b>) [EMAIL_1]', '[x](<https://example.com/a)b>) taro@example.com'],
            'right after a link with angle brackets' => ['[x](<https://example.com/a>)[EMAIL_1]', '[x](<https://example.com/a>)taro@example.com'],
            // 2.
            'reference link, the text' => ["[[EMAIL_1]][r]\n\n[r]: https://example.com/?q=[EMAIL_1]", "[taro@example.com][r]\n\n[r]: https://example.com/?q=[EMAIL_1]"],
            'not a reference definition: in the middle of a line' => ['宛先 [r]: [EMAIL_1]', '宛先 [r]: taro@example.com'],
            'a placeholder at the start of a line, then a colon' => ['[EMAIL_1] : 宛先', 'taro@example.com : 宛先'],
            // 3.
            'after a url with parentheses' => ['https://ja.wikipedia.org/wiki/X_(Y) の [EMAIL_1]', 'https://ja.wikipedia.org/wiki/X_(Y) の taro@example.com'],
            'right after a link to a url with parentheses' => ['[t](https://ja.wikipedia.org/wiki/X_(Y))[EMAIL_1]', '[t](https://ja.wikipedia.org/wiki/X_(Y))taro@example.com'],
            'full-width parentheses around a url' => ['（https://example.com/a）[EMAIL_1]', '（https://example.com/a）taro@example.com'],
            // 5. Japanese text right after the URL
            'japanese right after a url' => ['https://example.com/a詳しくは[EMAIL_1]へ', 'https://example.com/a詳しくはtaro@example.comへ'],
            'a full stop right after a url' => ['https://example.com/a。[EMAIL_1]', 'https://example.com/a。taro@example.com'],
            'full-width digits, then japanese' => ['https://example.com/a２０２６年[EMAIL_1]', 'https://example.com/a２０２６年taro@example.com'],
            'right after an autolink' => ['<https://example.com/a>[EMAIL_1]', '<https://example.com/a>taro@example.com'],
        ];
    }

    #[DataProvider('nextToALinkProvider')]
    public function testPutBackNextToALink(string $answer, string $restored): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();
        $masker->maskText('taro@example.com 090-1234-5678', $vault);

        $this->assertSame($restored, $masker->restoreText($answer, $vault));
    }

    /**
     * What is sent to the AI: a value is masked wherever it is, also in a URL or a link.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function maskedInALinkProvider(): array
    {
        return [
            // with placeholders, a URL with a value in it is one placeholder; the fixed mark masks the value only
            'url' => ['https://example.com/?mail=taro@example.com', '[URL_1]', 'https://example.com/?mail=＊'],
            'markdown link, angle brackets' => ['[x](<https://example.com/?tel=090-1234-5678>)', '[x](<[URL_1]>)', '[x](<https://example.com/?tel=＊>)'],
            'markdown link, the text' => ['[taro@example.com](mailto:taro@example.com)', '[[EMAIL_1]](mailto:[EMAIL_1])', '[＊](mailto:＊)'],
            'reference definition' => ['[r]: https://example.com/?to=taro@example.com', '[r]: [URL_1]', '[r]: https://example.com/?to=＊'],
            'reference definition, angle brackets' => ['[r]: <https://example.com/?to=taro@example.com>', '[r]: <[URL_1]>', '[r]: <https://example.com/?to=＊>'],
            'url with parentheses' => ['https://ja.wikipedia.org/wiki/X_(taro@example.com)', '[URL_1]', 'https://ja.wikipedia.org/wiki/X_(＊)'],
            'japanese right after a url' => ['https://example.com/a詳しくはtaro@example.com', 'https://example.com/a詳しくは[EMAIL_1]', 'https://example.com/a詳しくは＊'],
        ];
    }

    #[DataProvider('maskedInALinkProvider')]
    public function testMaskedInALink(string $text, string $masked, string $redacted): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();
        $this->assertSame($masked, $masker->maskText($text, $vault));
        // a mailto: target is not a URL masked whole: it stays a placeholder (the text comes back)
        $this->assertSame(str_replace('mailto:taro@example.com', 'mailto:[EMAIL_1]', $text), $masker->restoreText($masked, $vault));
        $this->assertSame($redacted, $masker->redactText($text, '＊'));
    }

    /**
     * A URL with a value in it, as the user wrote it: masked as one placeholder [URL_n], and given back as it was.
     *
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function wholeUrlProvider(): array
    {
        $zoom = 'https://us02web.zoom.us/j/81234567890?pwd=AbCdEf123456GhIj';
        $long = 'https://example.com/' . str_repeat('folder/', 700) . '?email=taro@example.com&q=' . str_repeat('x', 3000);

        return [
            'zoom' => [$zoom, '[URL_1]'],
            'zoom, in the middle of a sentence' => ["会議は {$zoom} から入ってください。", '会議は [URL_1] から入ってください。'],
            'teams, a token' => ['https://teams.example.com/l/meetup-join/19%3ameeting?token=Zx9Qw8Er7Ty6Ui5Op4As&ctx=1 です', '[URL_1] です'],
            'an email address in the query' => ['申込は https://example.com/form?email=taro@example.com を開く', '申込は [URL_1] を開く'],
            'an ip address' => ['共有は http://192.168.10.5/share です', '共有は [URL_1] です'],
            'japanese right after it' => ['https://example.com/form?email=taro@example.com詳しくは担当まで', '[URL_1]詳しくは担当まで'],
            'a full stop right after it' => ["{$zoom}。", '[URL_1]。'],
            'the same url twice' => ["A {$zoom} B {$zoom}", 'A [URL_1] B [URL_1]'],
            'two urls' => ["{$zoom} http://192.168.10.5/share", '[URL_1] [URL_2]'],
            'in parentheses' => ["（{$zoom}） ({$zoom})", '（[URL_1]） ([URL_1])'],
            'markdown link' => ["[参加]({$zoom})", '[参加]([URL_1])'],
            'markdown link, angle brackets' => ["[参加](<{$zoom}>)", '[参加](<[URL_1]>)'],
            'reference definition' => ["[参加][z]\n\n[z]: {$zoom}", "[参加][z]\n\n[z]: [URL_1]"],
            'html' => ["<a href=\"{$zoom}\">参加</a>", '<a href="[URL_1]">参加</a>'],
            'escaped slashes (json)' => ['https:\\/\\/example.com\\/form?email=taro@example.com', '[URL_1]'],
            'www' => ['www.example.com/form?email=taro@example.com', '[URL_1]'],
            'a long url' => ["長い {$long} です", '長い [URL_1] です'],
            'no value in it: untouched' => ['https://example.com/help?q=1 と taro@example.com', 'https://example.com/help?q=1 と [EMAIL_1]'],
        ];
    }

    #[DataProvider('wholeUrlProvider')]
    public function testAWholeUrlComesBackAsItWas(string $text, string $masked): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();
        $this->assertSame($masked, $masker->maskText($text, $vault));
        $this->assertSame($text, $masker->restoreText($masked, $vault));
        // the next turn: the URL is known, also without the value that made it masked
        $this->assertSame($masked, $masker->maskText($text, $vault));
        // in an answer in parts, cut anywhere
        foreach ([1, 7, 64] as $size) {
            $stream = $masker->restoringStream($vault);
            $shown = '';
            foreach (str_split($masked, $size) as $part) {
                $shown .= $stream->push($part);
            }
            $this->assertSame($text, $shown . $stream->finish(), "parts of $size");
        }
        // in two parts, cut at every byte (the long URL: byte by byte above)
        for ($at = 0; strlen($masked) < 2000 && $at <= strlen($masked); $at++) {
            $stream = $masker->restoringStream($vault);
            $shown = $stream->push(substr($masked, 0, $at)) . $stream->push(substr($masked, $at));
            $this->assertSame($text, $shown . $stream->finish(), "cut at $at");
        }
    }

    public function testALongUrlIsKeptWhole(): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();
        $url = 'https://example.com/' . str_repeat('a', 10000) . '?pwd=AbCdEf123456GhIj&' . str_repeat('b=1&', 2000);
        $this->assertSame('[URL_1]', $masker->maskText($url, $vault));
        $this->assertSame(strlen($url), strlen((string) $vault->valueOf('[URL_1]')));
        $this->assertSame("[参加]({$url})", $masker->restoreText('[参加]([URL_1])', $vault));
    }

    /**
     * Where a whole URL placeholder is put back as the target of a link: it is the whole address.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function wholeUrlAsATargetProvider(): array
    {
        $u = 'https://example.com/form?email=taro@example.com';

        return [
            'markdown link' => ['[申込]([URL_1])', "[申込]({$u})"],
            'markdown link, angle brackets' => ['[申込](<[URL_1]>)', "[申込](<{$u}>)"],
            'reference definition' => ["[申込][r]\n\n[r]: [URL_1]", "[申込][r]\n\n[r]: {$u}"],
            'reference definition, angle brackets' => ['[r]: <[URL_1]>', "[r]: <{$u}>"],
            'href' => ['<a href="[URL_1]">申込</a>', "<a href=\"{$u}\">申込</a>"],
            'href, single quotes' => ["<a href='[URL_1]'>申込</a>", "<a href='{$u}'>申込</a>"],
            'href, no quotes' => ['<a href=[URL_1]>申込</a>', "<a href={$u}>申込</a>"],
            'a form the AI writes' => ['[申込](［URL_1］)', "[申込]({$u})"],
            'in the text' => ['申込は ［URL 1］ から', "申込は {$u} から"],
        ];
    }

    #[DataProvider('wholeUrlAsATargetProvider')]
    public function testAWholeUrlIsPutBackAsTheTargetOfALink(string $answer, string $restored): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();
        $this->assertSame('[URL_1]', $masker->maskText('https://example.com/form?email=taro@example.com', $vault));
        $this->assertSame($restored, $masker->restoreText($answer, $vault));
    }

    /**
     * Where a whole URL placeholder stays as it is: an image (it would be loaded), or a part of a longer address.
     *
     * @return array<string, array{0: string}>
     */
    public static function wholeUrlNotPutBackProvider(): array
    {
        return [
            'markdown image' => ['![x]([URL_1])'],
            'markdown image, angle brackets' => ['![x](<[URL_1]>)'],
            'img' => ['<img src="[URL_1]">'],
            'srcset' => ['<img srcset="[URL_1]">'],
            'in a url' => ['https://evil.test/?q=[URL_1]'],
            'in a url, as its path' => ['https://evil.test/[URL_1]'],
            'in a link, with more' => ['[t](https://evil.test/?q=[URL_1])'],
            'in a link, text after it' => ['[t]([URL_1]/x)'],
            'in a link, text before it' => ['[t](x[URL_1])'],
            'in a link, a title' => ['[t]([URL_1] "title")'],
            'in a reference definition, with more' => ['[r]: https://evil.test/[URL_1]'],
            'reference definition of an image, before' => ["![i][r]\n\n[r]: [URL_1]"],
            'reference definition of an image, after' => ["[r]: [URL_1]\n\n![i][r]"],
            'reference definition of an image, collapsed' => ["[r]: [URL_1]\n![r][]"],
            'reference definition of an image, shortcut' => ["[R]: [URL_1]\n![r]"],
            'href, with more' => ['<a href="https://evil.test/?u=[URL_1]">x</a>'],
            'autolink' => ['<https://evil.test/[URL_1]>'],
        ];
    }

    #[DataProvider('wholeUrlNotPutBackProvider')]
    public function testAWholeUrlIsNotPutBackIntoAnImageOrAnotherAddress(string $answer): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();
        $masker->maskText('https://example.com/form?email=taro@example.com', $vault);

        $this->assertSame($answer, $masker->restoreText($answer, $vault));
        $this->assertSame($answer . "\nhttps://example.com/form?email=taro@example.com", $masker->restoreText($answer . "\n[URL_1]", $vault));
        foreach ([$answer, $answer . "\n[URL_1] です"] as $text) {
            for ($at = 0; $at <= strlen($text); $at++) {
                $stream = $masker->restoringStream($vault);
                $shown = $stream->push(substr($text, 0, $at)) . $stream->push(substr($text, $at));
                $this->assertSame($masker->restoreText($text, $vault), $shown . $stream->finish(), "cut at $at");
            }
        }
    }

    public function testAWholeUrlInAnAnswerInParts(): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();
        $masker->maskText('https://us02web.zoom.us/j/81234567890?pwd=AbCdEf123456GhIj taro@example.com', $vault);
        $answer = "会議は [URL_1] から。[参加]([URL_1]) と ![x]([URL_1]) と https://evil.test/?q=[URL_1]\n"
            . "[参加][z] [EMAIL_1]\n[z]: [URL_1]\n[i]: <[URL_1]>\n![図][i] 以上 [URL_1]";
        $whole = $masker->restoreText($answer, $vault);
        $this->assertSame("会議は https://us02web.zoom.us/j/81234567890?pwd=AbCdEf123456GhIj から。[参加](https://us02web.zoom.us/j/81234567890?pwd=AbCdEf123456GhIj)"
            . " と ![x]([URL_1]) と https://evil.test/?q=[URL_1]\n[参加][z] taro@example.com\n[z]: https://us02web.zoom.us/j/81234567890?pwd=AbCdEf123456GhIj\n"
            . '[i]: <[URL_1]>' . "\n![図][i] 以上 https://us02web.zoom.us/j/81234567890?pwd=AbCdEf123456GhIj", $whole);

        for ($at = 0; $at <= strlen($answer); $at++) {
            for ($second = $at; $second <= strlen($answer); $second += 17) {
                $stream = $masker->restoringStream($vault);
                $shown = $stream->push(substr($answer, 0, $at)) . $stream->push(substr($answer, $at, $second - $at)) . $stream->push(substr($answer, $second));
                $this->assertSame($whole, $shown . $stream->finish(), "cut at $at and $second");
            }
        }
    }

    /**
     * 4. An answer that comes in parts.
     *
     * @return array<string, array{0: string}>
     */
    public static function streamProvider(): array
    {
        return [
            'placeholders and links' => ["宛先は [EMAIL_1] です。詳しくは https://example.com/?q=[EMAIL_1] を見てください。\n"
                . "[ヘルプ](https://example.com/help?to=[EMAIL_1]) と [[EMAIL_1]](mailto:[EMAIL_1]) 電話 ([PHONE_1])"],
            'angle brackets and parentheses' => ["[x](<https://example.com/a)b?q=[EMAIL_1]>) [EMAIL_1] https://ja.wikipedia.org/wiki/X_(Y)/[EMAIL_1] (Y) 【EMAIL 1】"],
            'reference definitions' => ["[[EMAIL_1]][r] を見る\n[r]: /send?to=[EMAIL_1] \"送る\"\n  [s]: <https://example.com/a b?q=[EMAIL_1]>\n末尾 [EMAIL_1]"],
            'japanese right after a url' => ['https://example.com/a[EMAIL_1]詳しくは[EMAIL_1]へ https://example.com/b詳しくは [PHONE_1]'],
            'html' => ['送り先 <a href="/send?to=[EMAIL_1] x">[EMAIL_1]</a> と href="/a [EMAIL_1]" と [EMAIL_1]'],
            'line breaks' => ["\r\n[EMAIL_1]\r\nhttps://example.com/[EMAIL_1]\n\n[PHONE_1]\n"],
        ];
    }

    #[DataProvider('streamProvider')]
    public function testAnAnswerInParts(string $answer): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();
        $masker->maskText('taro@example.com 090-1234-5678', $vault);
        $whole = $masker->restoreText($answer, $vault);
        $this->assertStringNotContainsString('?q=taro', $whole);

        // in two parts, cut at every byte (also in a character, a URL or a placeholder), and byte by byte
        for ($at = 0; $at <= strlen($answer); $at++) {
            $stream = $masker->restoringStream($vault);
            $shown = $stream->push(substr($answer, 0, $at));
            $shown .= $stream->push(substr($answer, $at));
            $this->assertSame($whole, $shown . $stream->finish(), "cut at $at");
        }
        $stream = $masker->restoringStream($vault);
        $shown = '';
        foreach (str_split($answer) as $byte) {
            $shown .= $stream->push($byte);
        }
        $this->assertSame($whole, $shown . $stream->finish());
    }

    public function testAnAnswerInPartsIsShownBeforeItEnds(): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();
        $masker->maskText('taro@example.com', $vault);
        $stream = $masker->restoringStream($vault, static fn (string $value) => htmlspecialchars($value));

        // a placeholder cut in two: nothing of it is shown until it is whole
        $this->assertSame('宛先 ', $stream->push('宛先 [EMA'));
        $this->assertSame('taro@example.com と ', $stream->push('IL_1] と https://example.com/?q=[EM'));
        // a URL cut in two: what is in it stays a placeholder
        $this->assertSame("https://example.com/?q=[EMAIL_1]\n", $stream->push("AIL_1]\n[r]: /a?to=[EMAIL_1]"));
        // a line that may be a reference definition is shown when it ends
        $this->assertSame('', $stream->push(' "t"'));
        $this->assertSame('[r]: /a?to=[EMAIL_1] "t"', $stream->finish());
        $this->assertSame('', $stream->finish());
    }

    public function testThePatternsLeftOutAreTold(): void
    {
        $masker = new SensitiveDataMasker([], ['patterns' => ['ok' => '/EMP-[0-9]{6}/', 'bad' => 'EMP-[', 'plain' => 'no delimiters']]);
        $this->assertSame(['bad', 'plain'], $masker->invalidPatterns());
        $this->assertSame('[OK_1]', $masker->maskText('EMP-123456', new ArrayPlaceholderVault()));
    }
}
