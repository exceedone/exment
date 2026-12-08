<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Services\Update\UpdateService;

/**
 * The "Update" button of the dashboard takes a backup before it updates (UpdateService with the
 * backup on): the backup has the name it was given, and the result says whether it was taken, or
 * why this server could not make one. A failed backup stops the update (BackupFailedException).
 */
class UpdateBackupFirstTest extends FeatureTestBase
{
    protected string $name = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->name = 'before-update-test-' . bin2hex(random_bytes(3));
    }

    protected function tearDown(): void
    {
        $disk = \Storage::disk(\Exceedone\Exment\Model\Define::DISKNAME_BACKUP);
        foreach ($disk->allFiles() as $file) {
            if (str_contains($file, $this->name)) {
                $disk->delete($file);
            }
        }
        parent::tearDown();
    }

    public function testTheBackupIsTakenWithItsNameOrTheReasonIsGiven(): void
    {
        // the backup only (no maintenance, no exment:update): what the button does first
        $result = UpdateService::update(['maintenance' => false, 'backup' => true, 'backup_name' => $this->name, 'publish' => false]);

        $this->assertContains($result['backup'], ['taken', 'skipped']);
        if ($result['backup'] === 'skipped') {
            // a server without the dump command: the reason is given, and nothing is pretended
            $this->assertNotEmpty($result['backup_note']);
            $this->assertNull($result['backup_name']);
            return;
        }
        $this->assertSame($this->name, $result['backup_name']);
        $files = array_filter(\Storage::disk(\Exceedone\Exment\Model\Define::DISKNAME_BACKUP)->allFiles(), fn ($f) => str_contains($f, $this->name) && str_ends_with($f, '.zip'));
        $this->assertCount(1, $files, 'the backup file has the name the button gave');
    }

    public function testNoBackupWhenItIsOff(): void
    {
        $result = UpdateService::update(['maintenance' => false, 'backup' => false, 'publish' => false]);
        $this->assertSame(['backup' => 'off', 'backup_name' => null, 'backup_note' => null], $result);
    }
}
