<?php

namespace Exceedone\Exment\Tests;

use Exceedone\Exment\Model\File;
use Illuminate\Filesystem\FilesystemAdapter as Disk;
use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToRetrieveMetadata;

/**
 * A storage as S3, in a folder: it signs urls, and it counts what it is asked (each is a request to
 * the storage on S3). The type of a file is the one it was put with ($types), else of its name.
 */
class SignedUrlStorage implements FilesystemAdapter
{
    /** @var array<int, string> what was asked: "exists", "type", "size", "time", "read" */
    public $asked = [];

    /** @var array<int, array<string, mixed>> the options of the urls signed */
    public $signed = [];

    /** @var array<string, string> path => type */
    public $types = [];

    /** @var LocalFilesystemAdapter */
    protected $inner;

    public function __construct(string $root)
    {
        $this->inner = new LocalFilesystemAdapter($root);
    }

    public function disk(): Disk
    {
        return new Disk(new Filesystem($this), $this);
    }

    /** the address of a file here, as the disks of Exment give it (AdapterTrait::getUrl()) */
    public function getUrl(string $path): ?string
    {
        return File::getUrl($path);
    }

    /**
     * @param \DateTimeInterface $expiration
     * @param array<string, mixed> $options
     */
    public function getTemporaryUrl(string $path, $expiration, array $options = []): string
    {
        $this->signed[] = $options;
        return 'https://storage.example.com/' . $path . '?signed=' . count($this->signed);
    }

    public function fileExists(string $path): bool
    {
        $this->asked[] = 'exists';
        return $this->inner->fileExists($path);
    }

    public function directoryExists(string $path): bool
    {
        return $this->inner->directoryExists($path);
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $this->inner->write($path, $contents, $config);
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        $this->inner->writeStream($path, $contents, $config);
    }

    public function read(string $path): string
    {
        $this->asked[] = 'read';
        return $this->inner->read($path);
    }

    public function readStream(string $path)
    {
        $this->asked[] = 'read';
        return $this->inner->readStream($path);
    }

    public function delete(string $path): void
    {
        $this->inner->delete($path);
    }

    public function deleteDirectory(string $path): void
    {
        $this->inner->deleteDirectory($path);
    }

    public function createDirectory(string $path, Config $config): void
    {
        $this->inner->createDirectory($path, $config);
    }

    public function setVisibility(string $path, string $visibility): void
    {
        $this->inner->setVisibility($path, $visibility);
    }

    public function visibility(string $path): FileAttributes
    {
        return $this->inner->visibility($path);
    }

    public function mimeType(string $path): FileAttributes
    {
        $this->asked[] = 'type';
        if (!$this->inner->fileExists($path)) {
            throw UnableToRetrieveMetadata::mimeType($path, 'not there');
        }
        return isset($this->types[$path]) ? new FileAttributes($path, null, null, null, $this->types[$path]) : $this->inner->mimeType($path);
    }

    public function lastModified(string $path): FileAttributes
    {
        $this->asked[] = 'time';
        return $this->inner->lastModified($path);
    }

    public function fileSize(string $path): FileAttributes
    {
        $this->asked[] = 'size';
        return $this->inner->fileSize($path);
    }

    public function listContents(string $path, bool $deep): iterable
    {
        return $this->inner->listContents($path, $deep);
    }

    public function move(string $source, string $destination, Config $config): void
    {
        $this->inner->move($source, $destination, $config);
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        $this->inner->copy($source, $destination, $config);
    }
}
