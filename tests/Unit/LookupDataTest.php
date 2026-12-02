<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Lookup\InvoiceCheck;
use Exceedone\Exment\Services\Lookup\Lookup;
use Exceedone\Exment\Services\Lookup\LookupException;
use Exceedone\Exment\Services\Lookup\PostalData;

/**
 * The postal code, the corporate number and the invoice number as typed, and the postal code data
 * of Japan Post as it is downloaded (Shift_JIS, a town on several rows, the notes of the towns).
 * The CSV of tests/fixtures/lookup are rows of the real data (KEN_ALL, JIGYOSYO); the zips are
 * made here. Nothing is downloaded.
 */
class LookupDataTest extends UnitTestBase
{
    /** @var string[] */
    protected array $temporary = [];

    protected function tearDown(): void
    {
        foreach ($this->temporary as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    protected static function fixture(string $name): string
    {
        return exment_package_path('tests/fixtures/lookup/' . $name);
    }

    /**
     * @param array<string, string> $entries name => content
     */
    protected function zip(array $entries): string
    {
        $path = strval(tempnam(sys_get_temp_dir(), 'exment_lookup_test_'));
        $this->temporary[] = $path;
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        return $path;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function rows(string $path, int $kind): array
    {
        return iterator_to_array(PostalData::read($path, $kind), false);
    }

    public function testThePostalCodeIsReadAsTyped(): void
    {
        foreach (['1000001', '100-0001', '〒100-0001', '１００－０００１', '１００ー０００１', ' 100 0001 '] as $typed) {
            $this->assertSame('1000001', Lookup::normalizePostalCode($typed), $typed);
        }
        foreach (['', '100001', '10000011', '100-000A', 'abc'] as $typed) {
            $this->assertNull(Lookup::normalizePostalCode($typed), $typed);
        }
        $this->assertSame('100-0001', Lookup::formatPostalCode('1000001'));
        $this->assertSame('A7E2FK2', Lookup::normalizeDigitalAddress('a7e2fk2'));
        $this->assertSame('A7E2FK2', Lookup::normalizeDigitalAddress('Ａ７Ｅ２ＦＫ２'));
        $this->assertNull(Lookup::normalizeDigitalAddress('1000001'), 'digits only: a postal code');
    }

    public function testTheCheckDigitOfACorporateNumber(): void
    {
        // the corporate number of the National Tax Agency, and the samples of the Web-API documents
        foreach (['7000012050002', '8040001999013', '2040001999902', '3040001999901'] as $number) {
            $this->assertSame($number, Lookup::normalizeCorporateNumber($number), $number);
        }
        $this->assertSame('7000012050002', Lookup::normalizeCorporateNumber('７０００-０１２０-５０００２'));
        $this->assertNull(Lookup::normalizeCorporateNumber('1000012050002'), 'a wrong check digit');
        $this->assertNull(Lookup::normalizeCorporateNumber('700001205000'), '12 digits');
        $this->assertTrue(Lookup::looksLikeNumber('1000012050002'));
        $this->assertFalse(Lookup::looksLikeNumber('国税商事'));
    }

    public function testTheFormOfAnInvoiceNumber(): void
    {
        $this->assertSame('T2040001999902', Lookup::normalizeInvoiceNumber('t2040001999902'));
        $this->assertSame('T2040001999902', Lookup::normalizeInvoiceNumber('Ｔ２０４０００１９９９９０２'));
        $this->assertSame('T2040001999902', Lookup::normalizeInvoiceNumber('T 2040-0019-99902'));
        $this->assertNull(Lookup::normalizeInvoiceNumber('2040001999902'), 'no T');
        $this->assertNull(Lookup::normalizeInvoiceNumber('T204000199990'), '12 digits');
        $this->assertTrue(Lookup::invoiceCheckDigitOk('T2040001999902'));
        $this->assertFalse(Lookup::invoiceCheckDigitOk('T1040001999902'));
    }

    public function testNamesOfACompanyAreCompared(): void
    {
        $this->assertTrue(InvoiceCheck::sameName('（株）国税商事', '株式会社国税商事'));
        $this->assertTrue(InvoiceCheck::sameName('株式会社 国税商事', '株式会社国税商事'));
        $this->assertTrue(InvoiceCheck::sameName('国税商事', '株式会社国税商事'));
        $this->assertTrue(InvoiceCheck::sameName('ＡＢＣ商事', 'abc商事'));
        $this->assertFalse(InvoiceCheck::sameName('株式会社財務商事', '株式会社国税商事'));
    }

    public function testTheRowsOfKenAllAreJoinedAndCleaned(): void
    {
        $rows = $this->rows(static::fixture('KEN_ALL_SAMPLE.CSV'), PostalData::KIND_AREA);
        $byCode = [];
        foreach ($rows as $row) {
            $byCode[$row['postal_code']][] = $row;
        }
        // 14 lines; the town of 0660005 is on 3 of them
        $this->assertCount(12, $rows);
        $this->assertCount(1, $byCode['0660005']);

        $kyowa = $byCode['0660005'][0];
        $this->assertSame('北海道', $kyowa['prefecture']);
        $this->assertSame('千歳市', $kyowa['city']);
        $this->assertSame('協和', $kyowa['town']);
        $this->assertStringStartsWith('８８－２、', $kyowa['town_note']);
        $this->assertStringEndsWith('１７５２番地', $kyowa['town_note']);
        $this->assertSame('キョウワ', $kyowa['town_kana']);

        // none listed, the number after the city, the whole village: no town
        foreach (['0600000', '3060433', '1000301'] as $code) {
            $this->assertSame('', $byCode[$code][0]['town'], $code);
            $this->assertSame('', $byCode[$code][0]['town_kana'], $code);
        }
        // "次のビルを除く" is not a note; the floor of a building is
        $this->assertSame(['中央', ''], [$byCode['9800021'][0]['town'], $byCode['9800021'][0]['town_note']]);
        $this->assertSame(['中央アエル', '１階'], [$byCode['9806101'][0]['town'], $byCode['9806101'][0]['town_note']]);
        $this->assertSame(['大通西', '１～１９丁目'], [$byCode['0600042'][0]['town'], $byCode['0600042'][0]['town_note']]);
        $this->assertSame('東京都千代田区千代田', $byCode['1000001'][0]['search_text']);
        $this->assertSame('トウキョウト', $byCode['1000001'][0]['prefecture_kana']);
        $this->assertSame('13101', $byCode['1000001'][0]['jis_code']);
    }

    public function testTheRowsOfTheOffices(): void
    {
        $rows = $this->rows(static::fixture('JIGYOSYO_SAMPLE.CSV'), PostalData::KIND_OFFICE);
        $this->assertCount(2, $rows);
        $this->assertSame('1008111', $rows[0]['postal_code']);
        $this->assertSame('宮内庁', $rows[0]['office_name']);
        $this->assertSame('千代田', $rows[0]['town']);
        $this->assertSame('１－１', $rows[0]['street']);
        $this->assertSame(PostalData::KIND_OFFICE, $rows[0]['kind']);
    }

    public function testAZipOfJapanPostIsRead(): void
    {
        $csv = strval(file_get_contents(static::fixture('KEN_ALL_SAMPLE.CSV')));
        $this->assertCount(12, $this->rows($this->zip(['KEN_ALL.CSV' => $csv]), PostalData::KIND_AREA));
        // the UTF-8 file of Japan Post (one row a town) is read too
        $utf8 = strval(mb_convert_encoding($csv, 'UTF-8', 'SJIS-win'));
        $this->assertCount(12, $this->rows($this->zip(['utf_ken_all.csv' => $utf8]), PostalData::KIND_AREA));
    }

    /**
     * @return array<string, array{0: \Closure(self): string, 1: string}>
     */
    public static function refusedFiles(): array
    {
        return [
            'another file in the zip' => [function (self $test) {
                return $test->zip(['readme.txt' => 'x']);
            }, 'not KEN_ALL.CSV'],
            'a path in the zip' => [function (self $test) {
                return $test->zip(['../KEN_ALL.CSV' => 'x']);
            }, 'not KEN_ALL.CSV'],
            'two files in the zip' => [function (self $test) {
                return $test->zip(['KEN_ALL.CSV' => 'x', 'KEN_ALL2.CSV' => 'y']);
            }, '2 files'],
            'the offices for the areas' => [function (self $test) {
                return $test->zip(['JIGYOSYO.CSV' => strval(file_get_contents(static::fixture('JIGYOSYO_SAMPLE.CSV')))]);
            }, 'not KEN_ALL.CSV'],
            'not a CSV of Japan Post' => [function (self $test) {
                return $test->zip(['KEN_ALL.CSV' => "<html><body>maintenance</body></html>\r\n"]);
            }, 'columns'],
            'a postal code that is not one' => [function (self $test) {
                return $test->zip(['KEN_ALL.CSV' => '13101,"100  ","10000X1","ﾄｳｷｮｳﾄ","ﾁﾖﾀﾞｸ","ﾁﾖﾀﾞ","東京都","千代田区","千代田",0,0,0,0,0,0' . "\r\n"]);
            }, 'postal code'],
        ];
    }

    /**
     * @param \Closure(self): string $make
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedFiles')]
    public function testAFileThatIsNotTheDataIsRefused(\Closure $make, string $message): void
    {
        $path = $make($this);
        try {
            $this->rows($path, PostalData::KIND_AREA);
            $this->fail('read: ' . $message);
        } catch (LookupException $ex) {
            $this->assertSame('invalid_data', $ex->reason);
            $this->assertStringContainsString($message, $ex->getMessage());
        }
    }

    public function testAZipLargerThanTheLimitIsRefused(): void
    {
        $csv = strval(file_get_contents(static::fixture('KEN_ALL_SAMPLE.CSV')));
        $this->expectException(LookupException::class);
        $this->expectExceptionMessage('too large');
        iterator_to_array(PostalData::read($this->zip(['KEN_ALL.CSV' => $csv]), PostalData::KIND_AREA, 100));
    }
}
