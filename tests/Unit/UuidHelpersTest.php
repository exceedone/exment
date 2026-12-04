<?php

namespace Exceedone\Exment\Tests\Unit;

/**
 * ISS00170: make_uuid() and is_uuid() without webpatser/laravel-uuid. A made uuid is in the
 * usual form and ordered by time; is_uuid() accepts the same forms as before.
 */
class UuidHelpersTest extends UnitTestBase
{
    public function testAMadeUuid(): void
    {
        $uuids = [];
        for ($i = 0; $i < 50; $i++) {
            $uuids[] = make_uuid();
        }
        foreach ($uuids as $uuid) {
            $this->assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $uuid);
            $this->assertTrue(is_uuid($uuid));
        }
        $this->assertCount(50, array_unique($uuids), 'each one new');
        // ordered by the time it is made, as the version 1 of before (a millisecond apart)
        $uuids = [];
        for ($i = 0; $i < 10; $i++) {
            $uuids[] = make_uuid();
            usleep(2000);
        }
        $sorted = $uuids;
        sort($sorted, SORT_STRING);
        $this->assertSame($uuids, $sorted);
    }

    public function testTheFormsIsUuidAccepts(): void
    {
        foreach ([
            '2f3c8d0e-6a51-4b7e-9c2d-5e8f1a0b3c47',
            '2F3C8D0E-6A51-4B7E-9C2D-5E8F1A0B3C47',
            '2f3c8d0e6a514b7e9c2d5e8f1a0b3c47',
            '{2f3c8d0e-6a51-4b7e-9c2d-5e8f1a0b3c47}',
            'urn:uuid:2f3c8d0e-6a51-4b7e-9c2d-5e8f1a0b3c47',
        ] as $ok) {
            $this->assertTrue(is_uuid($ok), $ok);
        }
        foreach ([
            '',
            'abc',
            '2f3c8d0e-6a51-4b7e-9c2d-5e8f1a0b3c4',
            '2f3c8d0e-6a51-4b7e-9c2d-5e8f1a0b3c47x',
            '{2f3c8d0e-6a51-4b7e-9c2d-5e8f1a0b3c47',
            '2f3c8d0e-6a51-4b7e-9c2d-5e8f1a0b3g47',
            null,
            123,
        ] as $bad) {
            $this->assertFalse(is_uuid($bad), var_export($bad, true));
        }
    }
}
