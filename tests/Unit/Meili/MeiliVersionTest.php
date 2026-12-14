<?php

namespace Exceedone\Exment\Tests\Unit\Meili;

use Exceedone\Exment\Services\Meili\MeiliVersion;
use PHPUnit\Framework\TestCase;

/**
 * The versions of Meilisearch Exment works with (ISS03137 stage 0).
 */
class MeiliVersionTest extends TestCase
{
    public function testStates(): void
    {
        $this->assertSame(MeiliVersion::UNKNOWN, MeiliVersion::state(''));
        $this->assertSame(MeiliVersion::UNKNOWN, MeiliVersion::state(null));
        $this->assertSame(MeiliVersion::UNKNOWN, MeiliVersion::state('fake'));
        $this->assertSame(MeiliVersion::TOO_OLD, MeiliVersion::state('1.9.0'));
        $this->assertSame(MeiliVersion::OLD, MeiliVersion::state('1.10.0'));
        $this->assertSame(MeiliVersion::OLD, MeiliVersion::state('v1.10.3'));
        $this->assertSame(MeiliVersion::OLD, MeiliVersion::state('1.12.8'));
        $this->assertSame(MeiliVersion::OK, MeiliVersion::state('1.13.0'));
        $this->assertSame(MeiliVersion::OK, MeiliVersion::state(MeiliVersion::INSTALLED));
        $this->assertSame(MeiliVersion::OK, MeiliVersion::state('2.0.0-beta.8'));
    }

    public function testMessages(): void
    {
        $this->assertSame('', MeiliVersion::message(''));
        $this->assertSame('', MeiliVersion::message(MeiliVersion::INSTALLED));
        $this->assertStringContainsString('Meilisearch 1.9.0 is too old: use 1.10.0 or later', MeiliVersion::message('1.9.0'));

        $old = MeiliVersion::message('1.10.3');
        $this->assertStringContainsString('Meilisearch 1.10.3 works for the full-text search', $old);
        $this->assertStringContainsString('needs ' . MeiliVersion::RECOMMENDED . ' or later', $old);
        $this->assertStringContainsString('upgrade it to ' . MeiliVersion::INSTALLED, $old);
        $this->assertStringContainsString('exment:meili-index --fresh', $old);
    }

    /** The install scripts install the version said here. */
    public function testTheInstallScriptsInstallTheVersion(): void
    {
        $dir = dirname(__DIR__, 3) . '/resources/meilisearch';
        $this->assertStringContainsString('MEILI_VERSION="v' . MeiliVersion::INSTALLED . '"', (string) file_get_contents($dir . '/install-meilisearch.sh'));
        $this->assertStringContainsString("\$Version = 'v" . MeiliVersion::INSTALLED . "'", (string) file_get_contents($dir . '/install-meilisearch.ps1'));
    }
}
