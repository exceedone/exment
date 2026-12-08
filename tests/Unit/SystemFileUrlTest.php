<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\System;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * A file setting (the logo, the favicon): the cache keeps the stored path, and the URL is made
 * for each request. A URL kept from another request was a broken link until the cache was
 * cleared (#2686: the logo after logging in and out).
 */
class SystemFileUrlTest extends UnitTestBase
{
    public function testTheUrlOfAFileSettingFollowsTheRequest(): void
    {
        $before = DB::table('systems')->where('system_name', 'site_logo')->value('system_value');
        $exists = DB::table('systems')->where('system_name', 'site_logo')->exists();
        $useCache = config('exment.use_cache');
        // a file of the site (the URL is made from its record)
        $file = DB::table('files')->whereNotNull('local_dirname')->whereNotNull('local_filename')->first();
        if (is_null($file)) {
            $this->markTestSkipped('No file in the test data.');
        }
        $path = $file->local_dirname . '/' . $file->local_filename;
        try {
            config(['exment.use_cache' => true]);
            DB::table('systems')->updateOrInsert(['system_name' => 'site_logo'], ['system_value' => $path]);
            System::clearCache();

            URL::forceRootUrl('https://first.example');
            $first = System::site_logo();
            $this->assertSame(Storage::disk(config('admin.upload.disk'))->url($path), $first);

            // the next request, with another root (the cache of the store is still there)
            System::clearRequestSession();
            URL::forceRootUrl('https://second.example');
            $second = System::site_logo();
            $this->assertSame(Storage::disk(config('admin.upload.disk'))->url($path), $second);
            $this->assertNotSame($first, $second, 'not the URL of the first request');
        } finally {
            URL::forceRootUrl(null);
            if ($exists) {
                DB::table('systems')->where('system_name', 'site_logo')->update(['system_value' => $before]);
            } else {
                DB::table('systems')->where('system_name', 'site_logo')->delete();
            }
            config(['exment.use_cache' => $useCache]);
            System::clearCache();
        }
    }
}
