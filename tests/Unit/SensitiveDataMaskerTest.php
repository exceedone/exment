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
            'a number like a postal code' => ['123-4567'],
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

    /**
     * More forms of postal codes, phone numbers and addresses, as people type them.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function moreFormsProvider(): array
    {
        return [
            'postal code without its mark' => ['住所 100-0000 東京都千代田区千代田1-1', '住所 ＊＊＊ 東京都千代田区＊＊＊'],
            'postal code after its label' => ['郵便番号：100-0000、住所：東京都千代田区千代田1-1', '郵便番号：＊＊＊、住所：東京都千代田区＊＊＊'],
            'postal code after its label, 7 digits' => ['郵便番号は1000000', '郵便番号は＊＊＊'],
            'postal code after its mark, 7 digits' => ['〒1000000 東京都千代田区千代田1-1', '＊＊＊ 東京都千代田区＊＊＊'],
            'postal code, a line break before the address' => ["〒100-0000\n東京都千代田区千代田1-1", "＊＊＊\n東京都千代田区＊＊＊"],
            'postal code alone, with its mark' => ['お届け先は〒100-0000です', 'お届け先は＊＊＊です'],
            'postal code, full width' => ['１００－００００ 東京都千代田区千代田１－１', '＊＊＊ 東京都千代田区＊＊＊'],
            'postal code, the long vowel mark' => ['100ー0000 東京都千代田区', '＊＊＊ 東京都千代田区'],
            'postal code before a town in hiragana' => ['100-0000 埼玉県さいたま市大宮区', '＊＊＊ 埼玉県さいたま市大宮区'],
            'postal code, keys of json' => ['{"zip_code": "100-0000", "postalCode":"1000000","tel":"03-0000-0000"}', '{"zip_code": "＊＊＊", "postalCode":"＊＊＊","tel":"＊＊＊"}'],
            'postal code, csv' => ['山田太郎,03-0000-0000,taro@example.com,100-0000,東京都千代田区千代田1-1', '山田太郎,＊＊＊,＊＊＊,＊＊＊,東京都千代田区＊＊＊'],
            'postal code, quoted csv' => ['"100-0000","東京都千代田区千代田1-1"', '"＊＊＊","東京都千代田区＊＊＊"'],
            'phone, the long vowel mark' => ['電話 03ー0000ー0000', '電話 ＊＊＊'],
            'phone, other hyphens' => ['03‐0000‐0000 と 03–0000–0000 と 03−0000−0000 と 03—0000—0000', '＊＊＊ と ＊＊＊ と ＊＊＊ と ＊＊＊'],
            'phone, dots' => ['03.0000.0000 と 090.0000.0000 と 0120.000.000 と 011.200.0000 と ０３．００００．００００', '＊＊＊ と ＊＊＊ と ＊＊＊ と ＊＊＊ と ＊＊＊'],
            'phone, +81(0)' => ['+81(0)3-0000-0000 と +81 (0)90 0000 0000 と ＋８１（０）３－００００－００００', '＊＊＊ と ＊＊＊ と ＊＊＊'],
            'email, spaces around the at sign' => ['taro @ example.com です', '＊＊＊ です'],
            'address, the long vowel mark' => ['東京都千代田区千代田1ー1', '東京都千代田区＊＊＊'],
            'address, kanji numbers' => ['東京都千代田区千代田一丁目二番三号', '東京都千代田区＊＊＊'],
            'address, kanji and digits' => ['東京都千代田区千代田一丁目2番3号', '東京都千代田区＊＊＊'],
            'address, kanji, 番 and 号' => ['東京都千代田区千代田十二番三号', '東京都千代田区＊＊＊'],
            'address, kanji, 番地' => ['東京都千代田区千代田三番地の二', '東京都千代田区＊＊＊'],
            'address, 番地' => ['東京都千代田区千代田100番地', '東京都千代田区＊＊＊'],
            'address, 号' => ['東京都千代田区千代田1号', '東京都千代田区＊＊＊'],
            'address, no prefecture' => ['千代田区千代田100番地', '千代田区＊＊＊'],
            'address, a number alone after 住所' => ['住所：東京都千代田区千代田100', '住所：東京都千代田区＊＊＊'],
            'address, a number alone after a postal code' => ['604-0000 京都府京都市中京区寺町通御池上る上本能寺前町488', '＊＊＊ 京都府京都市中京区＊＊＊'],
            'address, a number alone, json' => ['{"address":"京都府京都市中京区寺町通御池上る上本能寺前町488"}', '{"address":"京都府京都市中京区＊＊＊"}'],
            'address, divided by spaces' => ['東京都 千代田区 千代田 1-1', '東京都 千代田区＊＊＊'],
            'address, divided by full-width spaces' => ['東京都　千代田区　千代田　１ー１　サンプルハイツ　１０１', '東京都　千代田区＊＊＊'],
            'building, floor and room' => ['東京都千代田区千代田1-1 サンプルビル 5F 501号室', '東京都千代田区＊＊＊'],
            'building and room, nothing between' => ['東京都千代田区千代田1-1サンプルマンション302', '東京都千代田区＊＊＊'],
            'building on its own line' => ["東京都千代田区千代田1-1\nサンプルビル 5F\n山田太郎", "東京都千代田区＊＊＊\n山田太郎"],
            'building in parentheses' => ['東京都千代田区千代田1-1（サンプルビル3階）です', '東京都千代田区＊＊＊です'],
            'building, a wing and a room, then a name' => ['東京都千代田区千代田1-1 サンプルビル A棟 302号室 山田様', '東京都千代田区＊＊＊ 山田様'],
            'room as the last number, then a phone' => ['東京都千代田区千代田1-1-302 03-0000-0000', '東京都千代田区＊＊＊ ＊＊＊'],
            'the name of a town with a number' => ['東京都千代田区一番町1-1', '東京都千代田区＊＊＊'],
            'the name of a town with 丁目' => ['東京都新宿区四谷三丁目1-2', '東京都新宿区＊＊＊'],
        ];
    }

    #[DataProvider('moreFormsProvider')]
    public function testMoreFormsAreMaskedAndComeBackAsTheyWere(string $text, string $redacted): void
    {
        $masker = new SensitiveDataMasker();
        $this->assertSame($redacted, $masker->redactText($text, '＊＊＊'));

        // with placeholders: the same places, and each value back character for character
        $vault = new ArrayPlaceholderVault();
        $masked = $masker->maskText($text, $vault);
        $this->assertSame($redacted, preg_replace('/\[[A-Z_]+_\d+\]/', '＊＊＊', $masked));
        $this->assertSame($text, $masker->restoreText($masked, $vault));
    }

    /**
     * Sentences of every day at work that have numbers like those of phones, postal codes and addresses.
     *
     * @return array<int, array{0: string}>
     */
    public static function businessTextProvider(): array
    {
        return array_map(static fn (string $text) => [$text], [
            '2026-12-22 に東京都で会議',
            '2026.12.22 発売',
            'バージョン 8.0.0 と 10.5.29',
            '1,234,567 円',
            '1234567 円です',
            'AB-1234-5678 を発注',
            'ISS03195 を確認',
            '10:00-12:00 の会議室',
            '100-200 件の問い合わせ',
            '第1号議案を可決',
            '1号機と2号機を点検',
            '3番目の項目',
            '二番目に大きい店舗',
            '伝票番号 1234567890',
            'シリアル 0012-3456-7890',
            'ID 123456789012',
            '一番町駅の近く',
            '四谷三丁目駅で待ち合わせ',
            '1ー2 の範囲で選ぶ',
            '第三条の二を改正',
            '部品番号 012.345.6789',
            '部品番号 03.1234.5678',
            '型番 1.23.456.7890',
            'A100-0000 の在庫',
            '注文番号 123-4567 東京都千代田区の倉庫',
            '東京都の 100-200 件',
            '東京都港区の店舗は10-20件',
            '大阪府大阪市の会議は2026-12-22です',
            '大阪府大阪市の会議は10:00-12:00です',
            '東京都港区の1号機を点検',
            '東京都港区の第1号議案',
            '東京都港区で一番の店',
            '東京都港区の2番目の支店',
            '東京都新宿区四谷三丁目駅',
            '東京都 売上 100-200',
            '東京都 港区 売上 10-20',
            '東京都千代田区一番町の会社',
            '東京都千代田区の売上100',
            '東京都千代田区の人口は67000人',
            '北海道から沖縄県まで47都道府県',
            '比率は 1.5-2.0 です',
            '東京都港区の気温は1.5-2.0度',
            '大阪市の製品A100-2を出荷',
            '大阪市の SKU-100-20 を出荷',
            '請求書 INV-2026-0012 を送付',
            '2026年12月22日 13時30分',
            '03:00-05:00 はメンテナンス',
            '0.1234.5678 の係数',
            '部屋は 3-2 会議室',
            '座席 12-34 番',
            '国道1号線を北へ',
            '京都府京都市の国道1号線',
            '大阪府大阪市の地下鉄1番線',
            '1-2-3 の順に押す',
            '100-2000 円の商品',
            '郵便番号を入力してください',
            '〒マークのボタン',
            'zip ファイルを添付',
            'code 123-4567 東京都千代田区',
            '担当者 @ 会議室',
            '単価 @ 1.50 で 3 個',
            '4 @ 100.00',
            'IPv4 と v1.2.3.4',
            '2026-12-22T10:00:00+09:00',
            '+0900 の時差',
            '三人で二十三番教室へ',
            '百貨店の一階',
            '1丁目から3丁目まで配達',
            '東京都港区の1ー2 の範囲',
            '売上 0312 と 3456',
            'JIS Z 8401-1999',
            'ISO 9001:2015',
            '0-100 の値',
            '12-34-56 の鍵',
            '2026-12 の売上',
            '東京都港区の 1-2月の予定',
            '郵便番号は入力しない',
            '商品コード：100-0000',
            'No.100-0000 東京都千代田区の案件',
            '東京都千代田区千代田',
            '千代田区役所の三階',
            '三丁目の夕日',
            '10.5.29 と 192-168',
            '1丁目と二丁目の間',
            '工程表 1ー2ー3',
            '在庫 3 個 @ 倉庫',
            'ロット 2026.0012.0034',
            '東京都港区の会議室 1-2 件目',
            '大阪市で第三条を説明',
        ]);
    }

    #[DataProvider('businessTextProvider')]
    public function testNumbersOfEveryDayStay(string $text): void
    {
        $this->assertSame($text, (new SensitiveDataMasker())->redactText($text, '＊＊＊'));
    }

    public function testAPostalCodeIsToldByTheNameOfItsField(): void
    {
        $masker = new SensitiveDataMasker();
        $row = ['zip' => '100-0000', 'postal_code' => ['1000000', '〒100-0000'], '郵便番号' => '１００ー００００', 'code' => '100-0000', 'zip_note' => 'なし', 'n' => 1000000];

        $this->assertSame(
            ['zip' => '＊＊＊', 'postal_code' => ['＊＊＊', '＊＊＊'], '郵便番号' => '＊＊＊', 'code' => '100-0000', 'zip_note' => 'なし', 'n' => 1000000],
            $masker->redact($row, '＊＊＊')
        );
        $vault = new ArrayPlaceholderVault();
        $masked = $masker->mask($row, $vault);
        $this->assertSame('[POSTAL_CODE_1]', $masked['zip']);
        $this->assertSame($row, $masker->restore($masked, $vault));
        // turned off with the addresses
        $this->assertSame($row, (new SensitiveDataMasker(['EMAIL']))->redact($row, '＊＊＊'));
    }

    public function testMoreFormsWithoutTheRegionKept(): void
    {
        $masker = new SensitiveDataMasker(null, ['keep_region' => false]);

        $this->assertSame('住所 ＊＊＊ 山田', $masker->redactText('住所 100-0000 東京都 千代田区 千代田 1-1 サンプルビル 山田', '＊＊＊'));
        $this->assertSame('住所 ＊＊＊', $masker->redactText('住所 東京都千代田区千代田一丁目二番三号', '＊＊＊'));
    }

    /**
     * A long text of what the patterns look for, again and again: four times the text takes about four times the time
     * (the best of three; 16 times would be a time that grows with the square), and it is never masked whole because
     * a pattern gave up.
     */
    public function testTheTimeGrowsWithTheLengthOfTheText(): void
    {
        $masker = new SensitiveDataMasker();
        foreach ([
            '昨日の会議で東京都港区の店舗について話しました。売上は1,234,567円、期間は2026-12-01からです。',
            "山田太郎,03-0000-0000,taro@example.com,100-0000,東京都千代田区千代田1-1 サンプルビル 5F\n",
            '東京都新宿区市町村合併区市町村地域', '東京都港区一二三四五番', '東京都 港区 芝の芝の芝の', '東京都千代田区千代田1-1サンプル', '0120ー', '1-', '市', 'a @ ',
            'password: Abc12345! (token=Zz9Yy8Xx7) ',
        ] as $unit) {
            $seconds = [50 => 0.0, 200 => 0.0];
            $masked = '';
            foreach ([50, 200] as $size) {
                $text = mb_strcut(str_repeat($unit, intdiv($size * 1024, strlen($unit)) + 1), 0, $size * 1024, 'UTF-8');
                $times = [];
                for ($i = 0; $i < 3; $i++) {
                    $start = hrtime(true);
                    $masked = $masker->redactText($text, '＊＊＊');
                    $times[] = (hrtime(true) - $start) / 1e9;
                }
                $seconds[$size] = min($times);
            }
            // a few milliseconds are not compared (the noise of the machine)
            $this->assertLessThan(max($seconds[50], 0.03) * 10, $seconds[200], mb_substr($unit, 0, 20));
            $this->assertNotSame('＊＊＊', $masked);
        }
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
     * What is said in a conversation, and what the AI is given of the last text.
     *
     * @return array<string, array{0: string[], 1: string}>
     */
    public static function longerValueProvider(): array
    {
        return [
            'an address, then with its building' => [
                ['東京都千代田区丸の内1-2-3', '東京都千代田区丸の内1-2-3 サンプルビル 5F 501号室 です'], '東京都千代田区[ADDRESS_2] です',
            ],
            'a longer street number' => [['東京都千代田区丸の内1-2', '東京都千代田区丸の内1-2-3'], '東京都千代田区[ADDRESS_2]'],
            'the shorter one again' => [
                ['東京都千代田区丸の内1-2-3', '東京都千代田区丸の内1-2-3 サンプルビル 5F', '東京都千代田区丸の内1-2-3 です'], '東京都千代田区[ADDRESS_1] です',
            ],
            'the longer one again, without its region' => [
                ['東京都千代田区丸の内1-2-3', '東京都千代田区丸の内1-2-3 サンプルビル 5F', '丸の内1-2-3 サンプルビル 5F へ'], '[ADDRESS_2] へ',
            ],
            'the longer one first' => [['東京都千代田区丸の内1-2-3 サンプルビル 5F', '東京都千代田区丸の内1-2-3'], '東京都千代田区[ADDRESS_2]'],
            'both in one text' => [
                ['東京都千代田区丸の内1-2-3', '東京都千代田区丸の内1-2-3 と 東京都千代田区丸の内1-2-3 サンプルビル 5F'],
                '東京都千代田区[ADDRESS_1] と 東京都千代田区[ADDRESS_2]',
            ],
            'a pin that is a part of a phone' => [['PIN: 1234', '電話 03-1234-5678 と 1234'], '電話 [PHONE_1] と [SECRET_1]'],
            'a phone, then with its country' => [['TEL 90-1234-5678 の password: 90-1234-5678', '+81 90-1234-5678'], '[PHONE_1]'],
            'a postal code, then with its mark' => [['郵便番号 100-0005', '〒100-0005 です'], '[POSTAL_CODE_2] です'],
            'an email that goes on' => [['taro@example.co', 'x.taro@example.co.jp へ'], '[EMAIL_2] へ'],
            'two remembered in one' => [['password: abcd1', 'password: 2efgh', 'password: abcd1-xx-2efgh'], 'password: [SECRET_3]'],
            // one ends in the middle of the other: one placeholder for both, nothing of them stays
            'two that overlap' => [['password: abcd12', 'password: 12efgh', 'これは abcd12efgh です'], 'これは [SECRET_3] です'],
            'found now, going on where the remembered one ends' => [
                ['password: xx03-1234', '番号 xx03-1234-5678 まで'], '番号 [PHONE_1] まで',
            ],
            // the street number goes on, with nothing else that says it is an address
            'a longer street number without its region' => [['東京都千代田区丸の内1-2', '丸の内1-2-3 です'], '[ADDRESS_2] です'],
            'two more numbers' => [['東京都千代田区丸の内1-2', '丸の内1-2-3-405 です'], '[ADDRESS_2] です'],
            'another hyphen' => [['東京都千代田区丸の内1-2', '丸の内1-2−3 です'], '[ADDRESS_2] です'],
            'a long vowel mark' => [['東京都千代田区丸の内1-2', '丸の内1-2ー3 です'], '[ADDRESS_2] です'],
            'in full width' => [['東京都千代田区丸の内1-2', '丸の内1-2－３です'], '[ADDRESS_2]です'],
            'not over a space' => [['東京都千代田区丸の内1-2', '丸の内1-2 -3'], '[ADDRESS_1] -3'],
            'not into a word' => [['東京都千代田区丸の内1-2', '丸の内1-2-A棟、丸の内1-2-'], '[ADDRESS_1]-A棟、[ADDRESS_1]-'],
            'not after another type' => [['password: abcd12', 'abcd12-3 です'], '[SECRET_1]-3 です'],
            'side by side' => [['password: abcd12', 'password: efgh34', 'abcd12efgh34'], '[SECRET_1][SECRET_2]'],
            'a floor in full width' => [['東京都千代田区丸の内１-２-３ サンプルビル ５Ｆ です'], '東京都千代田区[ADDRESS_1] です'],
            'a floor in full width without a building' => [['東京都千代田区丸の内1-2-3 ５Ｆ です'], '東京都千代田区[ADDRESS_1] です'],
        ];
    }

    /**
     * @param string[] $texts
     */
    #[DataProvider('longerValueProvider')]
    public function testNothingIsLeftOfAValueLongerThanTheOneRemembered(array $texts, string $masked): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();
        $sent = [];
        foreach ($texts as $text) {
            $sent[] = $masker->maskText($text, $vault);
        }

        $this->assertSame($masked, end($sent));
        // every turn comes back as it was, also the ones before, whole or in parts
        foreach ($texts as $i => $text) {
            $this->assertSame($text, $masker->restoreText($sent[$i], $vault));
            $stream = $masker->restoringStream($vault);
            $shown = '';
            foreach (mb_str_split($sent[$i], 3) as $part) {
                $shown .= $stream->push($part);
            }
            $this->assertSame($text, $shown . $stream->finish());
        }
        // the same text again gets the same placeholders
        $this->assertSame($masked, $masker->maskText(strval(end($texts)), $vault));
    }

    /**
     * A conversation begun when only the remembered part was masked: its placeholders come back as before.
     */
    public function testAConversationBegunBeforeKeepsItsPlaceholders(): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();
        $this->assertSame('[ADDRESS_1]', $vault->placeholderFor('ADDRESS', '丸の内1-2-3'));
        $earlier = '東京都千代田区[ADDRESS_1] サンプルビル 5F';
        $full = '東京都千代田区丸の内1-2-3 サンプルビル 5F';

        $this->assertSame($full, $masker->restoreText($earlier, $vault));
        $this->assertSame('東京都千代田区[ADDRESS_2]', $masker->maskText($full, $vault));
        $this->assertSame($full . ' / ' . $full, $masker->restoreText($earlier . ' / 東京都千代田区[ADDRESS_2]', $vault));
        // a placeholder in the text (history written by the AI or by an earlier version) is not taken into a value
        $this->assertSame('東京都千代田区[ADDRESS_1] と[ADDRESS_1]', $masker->maskText('東京都千代田区[ADDRESS_1] と丸の内1-2-3', $vault));
        $this->assertSame($earlier, $masker->maskText($earlier, $vault));
    }

    /**
     * Any texts, one after the other: each comes back as it was, and no value found alone is left in what is sent.
     */
    public function testAnyConversationComesBackAsItWas(): void
    {
        mt_srand(20261222);
        $parts = ['東京都千代田区丸の内1-2', '-3', ' サンプルビル', ' 5F', ' 501号室', '03-1234', '-5678', 'password: ', 'abcd12', '12efgh', 'taro@example', '.co', '.jp',
            '〒100-0005 ', '100-0005', '丸の内1-2', ' ', '、', '[ADDRESS_1]', '[EMAIL_9]', '４１１１', '4111 1111 1111 1111', 'です'];
        for ($conversation = 0; $conversation < 300; $conversation++) {
            $masker = new SensitiveDataMasker();
            $vault = new ArrayPlaceholderVault();
            for ($turn = 0; $turn < 5; $turn++) {
                $text = '';
                for ($i = mt_rand(1, 7); $i > 0; $i--) {
                    $text .= $parts[mt_rand(0, count($parts) - 1)];
                }
                $alone = $masker->maskText($text, new ArrayPlaceholderVault());
                $sent = $masker->maskText($text, $vault);
                // a placeholder that was in the text itself may mean a value of the conversation: it comes back too
                $expected = $masker->restoreText($text, $vault);
                $this->assertSame($expected, $masker->restoreText($sent, $vault), $text);
                // what is left readable is a part of what is left readable without a conversation
                $left = preg_split('/\[[A-Z_]+_\d+\]/', $sent) ?: [];
                foreach (array_filter($left, static fn ($piece) => $piece !== '') as $piece) {
                    $this->assertStringContainsString($piece, $alone, $text);
                }
            }
        }
    }

    /**
     * Many values remembered and many in the text: four times as many take about four times the time for each value
     * remembered (the text is searched once for each), not a square of the values in the text.
     */
    public function testManyRememberedValuesInALongText(): void
    {
        $masker = new SensitiveDataMasker();
        $vault = new ArrayPlaceholderVault();
        for ($i = 0; $i < 50; $i++) {
            $vault->placeholderFor('EMAIL', "user$i@example.com");
        }
        $seconds = [];
        foreach ([2000, 8000] as $count) {
            $text = '';
            for ($i = 0; $i < $count; $i++) {
                $text .= 'x.user' . ($i % 50) . '@example.com, ';
            }
            $start = hrtime(true);
            $masked = $masker->maskText($text, $vault);
            $seconds[$count] = (hrtime(true) - $start) / 1e9;
            $this->assertStringNotContainsString('user', $masked);
        }
        $this->assertLessThan(max($seconds[2000], 0.05) * 12, $seconds[8000]);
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
            'reference definition, the label, a relative url' => ['[EMAIL_1]: /send?to=[EMAIL_1]'],
            'reference definition, the label, angle brackets' => ['[EMAIL_1]: <send?to=[EMAIL_1]>'],
            // a placeholder nobody knows stays as it is, so the line stays a definition
            'reference definition, an unknown placeholder' => ['[EMAIL_99]: send?to=[EMAIL_1]'],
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
            'a placeholder at the start of a line, right before a colon' => ['[EMAIL_1]: 担当者です', 'taro@example.com: 担当者です'],
            'one after the other' => ["一覧\n[EMAIL_1]: [PHONE_1]\n  [PHONE_1]: [EMAIL_1]", "一覧\ntaro@example.com: 090-1234-5678\n  090-1234-5678: taro@example.com"],
            // the line is no definition any more, so an image that refers to it loads nothing
            'before a colon, with an image that refers to it' => ["![x][EMAIL_1]\n[EMAIL_1]: a?q=[PHONE_1]", "![x]taro@example.com\ntaro@example.com: a?q=090-1234-5678"],
            'before a colon, a url later on the line' => [
                '[EMAIL_1]: 詳細は https://example.com/?q=[EMAIL_1] です', 'taro@example.com: 詳細は https://example.com/?q=[EMAIL_1] です',
            ],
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
            'url' => ['https://example.com/?mail=taro@example.com', 'https://example.com/?mail=[EMAIL_1]'],
            'markdown link, angle brackets' => ['[x](<https://example.com/?tel=090-1234-5678>)', '[x](<https://example.com/?tel=[PHONE_1]>)'],
            'markdown link, the text' => ['[taro@example.com](mailto:taro@example.com)', '[[EMAIL_1]](mailto:[EMAIL_1])'],
            'reference definition' => ['[r]: https://example.com/?to=taro@example.com', '[r]: https://example.com/?to=[EMAIL_1]'],
            'reference definition, angle brackets' => ['[r]: <https://example.com/?to=taro@example.com>', '[r]: <https://example.com/?to=[EMAIL_1]>'],
            'url with parentheses' => ['https://ja.wikipedia.org/wiki/X_(taro@example.com)', 'https://ja.wikipedia.org/wiki/X_([EMAIL_1])'],
            'japanese right after a url' => ['https://example.com/a詳しくはtaro@example.com', 'https://example.com/a詳しくは[EMAIL_1]'],
        ];
    }

    #[DataProvider('maskedInALinkProvider')]
    public function testMaskedInALink(string $text, string $masked): void
    {
        $this->assertSame($masked, (new SensitiveDataMasker())->maskText($text, new ArrayPlaceholderVault()));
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

    /**
     * Where a value after a label such as "password:" ends: never less than the value, the HTML or link it is in kept.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function secretEndProvider(): array
    {
        return [
            // cut short: in a URL, at its end and at & or #
            'in a url in html' => ['<a href="https://us02web.zoom.us/j/81234567890?pwd=AbCdEf123456GhIj">参加</a>', '<a href="https://us02web.zoom.us/j/81234567890?pwd=＊＊＊">参加</a>'],
            'in a url in a markdown link' => ['[参加](https://us02web.zoom.us/j/81234567890?pwd=AbCdEf123456GhIj) です', '[参加](https://us02web.zoom.us/j/81234567890?pwd=＊＊＊) です'],
            'in a url in parentheses' => ['(https://example.com/?token=Zx9Qw8Er7Ty6Ui5Op4As)', '(https://example.com/?token=＊＊＊)'],
            'in an autolink' => ['<https://example.com/?pwd=AbCdEf123456>', '<https://example.com/?pwd=＊＊＊>'],
            'in a url, the next parameter' => ['https://example.com/?token=Zx9Qw8Er7Ty6Ui5Op4As&ctx=1#top です', 'https://example.com/?token=＊＊＊&ctx=1#top です'],
            'in a url, json' => ['{"url":"https:\/\/example.com\/?pwd=AbCdEf123456"}', '{"url":"https:\/\/example.com\/?pwd=＊＊＊"}'],
            // cut short: a quote or bracket opened before the value, an HTML tag
            'an attribute' => ['<input value="password: Abc12345!">', '<input value="password: ＊＊＊">'],
            'a quoted value' => ['password="Abc12345!" />', 'password="＊＊＊" />'],
            'in parentheses' => ['(password: Abc12345!) です', '(password: ＊＊＊) です'],
            'in full-width parentheses' => ['（password: Abc12345!）', '（password: ＊＊＊）'],
            'before a tag' => ['パスワード: Abc12345!<br>次の行', 'パスワード: ＊＊＊<br>次の行'],
            // masked whole: what could be a part of the value
            'free text, ) " < &' => ['パスワード: ab)c"d<e&f9 です', 'パスワード: ＊＊＊ です'],
            'free text, ) at the end' => ['パスワード: Abc12345)', 'パスワード: ＊＊＊'],
            'free text, a quote at the end' => ['password: Abc12345"', 'password: ＊＊＊'],
            'free text, < > not a tag' => ['password: Abc<def>12 ok', 'password: ＊＊＊ ok'],
            'free text, &' => ['password: Ab&c12345 ok', 'password: ＊＊＊ ok'],
            'a quote in the quoted value' => ['password: "Ab"c12345"', 'password: "＊＊＊"'],
            'a parenthesis in the value in parentheses' => ['(password: Ab)c12345)', '(password: ＊＊＊)'],
            'in a url, a parenthesis with no opening one' => ['https://example.com/?pwd=Ab)c12 です', 'https://example.com/?pwd=＊＊＊ です'],
            'in a url, balanced parentheses' => ['https://example.com/x_(a)?pwd=Ab(cd)12 です', 'https://example.com/x_(a)?pwd=＊＊＊ です'],
            // a closer with a letter or digit after it in the value is a part of the value
            'a closer, then symbols and letters' => ['(password: abc)!xyz9) です', '(password: ＊＊＊) です'],
            'a quote, then symbols and letters' => ['"password: ab"#cd12" です', '"password: ＊＊＊" です'],
            'an attribute, > in the value' => ['<input value="password: ab>#cd12">', '<input value="password: ＊＊＊">'],
            'a tag with letters after it' => ['password: Ab1<br>xyz9 ok', 'password: ＊＊＊ ok'],
            // an ASCII comma ends the value only before a space, the end or the next key of JSON
            'a comma in the value' => ['password: ab,cd12 です', 'password: ＊＊＊ です'],
            'a comma, then a space' => ['password: Abc12345, user: taro', 'password: ＊＊＊, user: taro'],
            'a comma at the end' => ['password: Abc12345,', 'password: ＊＊＊,'],
            'a comma in json' => ['{"password":"ab,cd12","user":"taro"}', '{"password":"＊＊＊","user":"taro"}'],
            'a comma in json, the next key' => ['{"password":Abc12345,"user":"taro"}', '{"password":＊＊＊,"user":"taro"}'],
            'a list, masked further' => ['password:abc1,user:taro', 'password:＊＊＊'],
            'a full-width comma' => ['パスワード: Abc12345、次', 'パスワード: ＊＊＊、次'],
        ];
    }

    /**
     * Each kind of bracket and quote around a value: cut at the closer, or masked up to the last one when a letter or
     * digit comes after a closer in the value.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function secretInBracketsProvider(): array
    {
        $cases = [];
        foreach (['(' => ')', '[' => ']', '{' => '}', '（' => '）', '［' => '］', '【' => '】', '「' => '」', '『' => '』', '"' => '"', "'" => "'"] as $open => $close) {
            // passwords are ASCII: inside full-width brackets, the ASCII one stands for what the password has in it
            $inner = strlen($close) > 1 ? ')' : $close;
            $cases["{$open}{$close} cut"] = ["{$open}password: Abc12345{$close} です", "{$open}password: ＊＊＊{$close} です"];
            $cases["{$open}{$close} masked whole"] = ["{$open}password: abc{$inner}!xyz9{$close} です", "{$open}password: ＊＊＊{$close} です"];
            $cases["{$open}{$close} masked whole, two"] = ["{$open}password: a{$inner}#b{$inner}9{$close} です", "{$open}password: ＊＊＊{$close} です"];
        }

        return $cases;
    }

    #[DataProvider('secretInBracketsProvider')]
    public function testASecretInBrackets(string $text, string $redacted): void
    {
        $this->assertSame($redacted, (new SensitiveDataMasker())->redactText($text, '＊＊＊'));
    }

    /**
     * Random passwords of letters, digits and symbols, also commas (no space: a space ends a value after a label), in and
     * out of brackets and quotes: no letter or digit of a password is left. Only a closer at the end of a password in
     * the same brackets can be.
     */
    public function testNoLetterOrDigitOfARandomPasswordIsLeft(): void
    {
        $masker = new SensitiveDataMasker();
        $templates = [
            'パスワード: %s です', 'password: %s', 'pwd=%s 以上', '(password: %s) です', '（password: %s）', '[password: %s] ok',
            '{password: %s}', '「パスワード: %s」', '『password: %s』', 'password="%s" />', "password='%s'", '<input value="password: %s">',
            '"password: %s" です', "'token: %s' です", 'パスワードは %s です', '【password: %s】',
        ];
        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~,,';
        mt_srand(3357);
        for ($i = 0; $i < 3000; $i++) {
            $password = (string) mt_rand(0, 9);
            for ($length = mt_rand(7, 20); strlen($password) < $length;) {
                $password .= $alphabet[mt_rand(0, strlen($alphabet) - 1)];
            }
            $password = str_shuffle($password);
            $template = $templates[$i % count($templates)];
            $text = sprintf($template, $password);
            $redacted = $masker->redactText($text, '＊＊＊');
            // the letters and digits of the text are those of the template: none of the password
            $this->assertSame(
                preg_replace('/[^A-Za-z0-9]/', '', str_replace('%s', '', $template)),
                preg_replace('/[^A-Za-z0-9]/', '', $redacted),
                "{$text} => {$redacted}"
            );
        }
    }

    #[DataProvider('secretEndProvider')]
    public function testWhereASecretEnds(string $text, string $redacted): void
    {
        $masker = new SensitiveDataMasker();
        $this->assertSame($redacted, $masker->redactText($text, '＊＊＊'));
        // the same with placeholders, which come back as they were
        $vault = new ArrayPlaceholderVault();
        $masked = $masker->maskText($text, $vault);
        $this->assertSame(str_replace('＊＊＊', '[SECRET_1]', $redacted), $masked);
        $this->assertSame(1, substr_count($masked, '[SECRET_1]'));
    }

    public function testThePatternsLeftOutAreTold(): void
    {
        $masker = new SensitiveDataMasker([], ['patterns' => ['ok' => '/EMP-[0-9]{6}/', 'bad' => 'EMP-[', 'plain' => 'no delimiters']]);
        $this->assertSame(['bad', 'plain'], $masker->invalidPatterns());
        $this->assertSame('[OK_1]', $masker->maskText('EMP-123456', new ArrayPlaceholderVault()));
    }
}
