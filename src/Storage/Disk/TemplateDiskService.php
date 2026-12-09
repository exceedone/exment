<?php

namespace Exceedone\Exment\Storage\Disk;

use Exceedone\Exment\Model\Define;
use Illuminate\Support\Facades\Storage;

class TemplateDiskService extends DiskServiceBase
{
    // @phpstan-ignore-next-line
    protected $now;

    // @phpstan-ignore-next-line
    public function __construct(...$args)
    {
        // the folder of this operation in admin_tmp: the time and a unique part. The time alone was
        // shared by two operations of the same second (a plugin installed while a template is
        // imported, two uploads), and the first to finish deleted the folder of the other.
        $this->now = date('YmdHis') . '_' . short_uuid();
        $this->initDiskService(isset($args[0]) ? $args[0] : null);
    }

    // @phpstan-ignore-next-line
    public function initDiskService($template_name)
    {
        $this->diskItem = new DiskServiceItem(Storage::disk(Define::DISKNAME_TEMPLATE_SYNC), $template_name, $template_name);
        $this->tmpDiskItem = new DiskServiceItem(Storage::disk(Define::DISKNAME_ADMIN_TMP), $template_name, $this->now);
        $this->localSyncDiskItem = $this->tmpDiskItem;
    }

    /**
     * Whether needs download from clowd
     *
     * @return boolean
     */
    protected function isNeedDownload()
    {
        if (!is_null($this->isNeedDownload)) {
            return $this->isNeedDownload;
        }

        if ($this->diskItem()->isDriverLocal()) {
            return false;
        }

        return true;
    }

    /**
     * is delete tmp file and directory after execute
     *
     * @return boolean
     */
    protected function isDeleteTmpAfterExecute()
    {
        return true;
    }

    /**
     * Delete the files of this operation, then its own folder in admin_tmp
     *
     * @return void
     */
    public function deleteTmpDirectory()
    {
        parent::deleteTmpDirectory();
        $this->deleteOwnTmpFolder($this->now);
    }

    /**
     * copy file from disk to localSyncDisk disk
     *
     * @return true
     */
    protected function sync()
    {
        ///// copy to sync disk
        $diskItem = $this->diskItem();
        $localSyncDiskItem = $this->localSyncDiskItem();

        $disk = $diskItem->disk();
        $localSyncDisk = $localSyncDiskItem->Disk();

        // download zip
        \Exment::makeDirectoryDisk($localSyncDisk, $localSyncDiskItem->dirName());

        // get file list
        $files = $disk->allFiles($diskItem->dirName());
        foreach ($files as $file) {
            // copy from crowd to local
            $stream = $disk->readStream($file);
            if ($localSyncDisk->exists($file)) {
                $localSyncDisk->delete($file);
            }

            $localPath = path_join($localSyncDiskItem->dirName(), $file);
            $localSyncDisk->writeStream($localPath, $stream);

            try {
                fclose($stream);
            } catch (\Exception $ex) {
            }
        }

        return true;
    }
}
