<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Document\DocumentLayoutException;
use Exceedone\Exment\Services\Document\DocumentLayouts;
use Exceedone\Exment\Services\Document\DocumentNumbers;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * The numbers of the documents (forms without templates, phase F4): the format, the periods the
 * numbers start again in, one number for each save, nothing while the feature is off.
 * The database is rolled back.
 */
class DocumentNumbersTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var mixed the features of the site before the test */
    protected $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        config(['exment.features_locked' => '']);
        $this->features = System::features();
        $this->turnOn();
    }

    protected function tearDown(): void
    {
        System::features($this->features);
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    protected function turnOn(bool $on = true): void
    {
        Features::save([DocumentLayouts::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
    }

    public function testTheFormatWritesTheDateAndTheNumber(): void
    {
        $date = Carbon::create(2026, 12, 5);
        $this->assertSame('Q-202612-0007', DocumentNumbers::format('Q-{YYYY}{MM}-{SEQ:4}', 7, $date));
        $this->assertSame('26-12-05#12345', DocumentNumbers::format('{YY}-{MM}-{DD}#{SEQ}', 12345, $date));
        // more digits than the zeros: the number as it is
        $this->assertSame('A123456', DocumentNumbers::format('A{SEQ:3}', 123456, $date));
        $this->assertSame('見積-2026-01', DocumentNumbers::format('見積-{YYYY}-{SEQ:2}', 1, $date));
    }

    public function testTheMistakesOfAFormat(): void
    {
        $this->assertSame([], DocumentNumbers::check('INV-{YYYY}{MM}-{SEQ:4}'));
        $this->assertSame(['empty'], DocumentNumbers::check(''));
        $this->assertSame(['no_seq'], DocumentNumbers::check('Q-{YYYY}'));
        $this->assertSame(['many_seq'], DocumentNumbers::check('{SEQ}-{SEQ:2}'));
        $this->assertSame(['unknown_part'], DocumentNumbers::check('{HH}-{SEQ}'));
        $this->assertSame(['unknown_part'], DocumentNumbers::check('{MM:2}-{SEQ}'));
        $this->assertSame(['digits'], DocumentNumbers::check('{SEQ:11}'));
        $this->assertSame(['letters'], DocumentNumbers::check('a/{SEQ}'));
        $this->assertSame(['letters'], DocumentNumbers::check('{SEQ}}'));
        $this->assertContains('too_long', DocumentNumbers::check(str_repeat('x', 51) . '{SEQ}'));
        foreach (DocumentNumbers::DEFAULT_FORMATS as $format) {
            $this->assertSame([], DocumentNumbers::check($format), $format);
        }
    }

    public function testThePeriodsTheNumbersStartAgainIn(): void
    {
        $this->assertSame(DocumentNumbers::RESET_MONTH, DocumentNumbers::resetOf('Q-{YYYY}{MM}-{SEQ:4}'));
        $this->assertSame(DocumentNumbers::RESET_YEAR, DocumentNumbers::resetOf('Q-{YY}-{SEQ:4}'));
        $this->assertSame(DocumentNumbers::RESET_NEVER, DocumentNumbers::resetOf('Q-{SEQ:6}'));

        $dec = Carbon::create(2026, 12, 31);
        $jan = Carbon::create(2027, 1, 1);
        $this->assertSame('Q-202612-0001', DocumentNumbers::next('quote', null, $dec));
        $this->assertSame('Q-202612-0002', DocumentNumbers::next('quote', null, $dec));
        // a new month: from 1 again; the month before goes on where it was
        $this->assertSame('Q-202701-0001', DocumentNumbers::next('quote', null, $jan));
        $this->assertSame('Q-202612-0003', DocumentNumbers::next('quote', null, $dec));
        $this->assertSame(3, DocumentNumbers::last('quote', '202612'));
        $this->assertSame(1, DocumentNumbers::last('quote', '202701'));

        // never again: one row for all the dates
        $this->assertSame('C-000001', DocumentNumbers::next('contract', 'C-{SEQ:6}', $dec));
        $this->assertSame('C-000002', DocumentNumbers::next('contract', 'C-{SEQ:6}', $jan));
        // a year, though the format has the month
        $this->assertSame('R-2026-12-1', DocumentNumbers::next('receipt', 'R-{YYYY}-{MM}-{SEQ}', $dec, DocumentNumbers::RESET_YEAR));
        $this->assertSame('R-2026-11-2', DocumentNumbers::next('receipt', 'R-{YYYY}-{MM}-{SEQ}', Carbon::create(2026, 11, 1), DocumentNumbers::RESET_YEAR));
    }

    public function testEachKindHasItsOwnNumbersAndTheConfigChangesTheFormat(): void
    {
        $date = Carbon::create(2026, 12, 1);
        $this->assertSame('INV-202612-0001', DocumentNumbers::next('invoice', null, $date));
        $this->assertSame('D-202612-0001', DocumentNumbers::next('delivery', null, $date));
        config(['exment.document_layout.number_formats' => ['invoice' => '請求{YY}{MM}-{SEQ:3}']]);
        $this->assertSame('請求2612-002', DocumentNumbers::next('invoice', null, $date));
        $this->assertSame('D-202612-0002', DocumentNumbers::next('delivery', null, $date));
        // only one row for each kind and period, however many numbers
        $this->assertSame(1, DB::table('document_number_sequences')->where('sequence_key', 'invoice')->count());
    }

    public function testWrongValuesAreRefused(): void
    {
        foreach ([['Quote', null, null], ['quote', '{YYYY}', null], ['quote', null, 'week'], ['unknown_kind', null, null]] as [$key, $format, $reset]) {
            try {
                DocumentNumbers::next($key, $format, null, $reset);
                $this->fail("given a number for {$key}");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame(0, DB::table('document_number_sequences')->count());
    }

    public function testNothingIsGivenWhileTheFeatureIsOff(): void
    {
        $this->turnOn(false);
        try {
            DocumentNumbers::next('quote');
            $this->fail('given a number while the feature is off');
        } catch (DocumentLayoutException $e) {
            $this->assertSame(exmtrans('document_layout.feature_off'), $e->getMessage());
        }
        $this->assertSame(0, DB::table('document_number_sequences')->count());
    }
}
