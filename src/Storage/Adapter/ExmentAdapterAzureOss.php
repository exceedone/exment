<?php

namespace Exceedone\Exment\Storage\Adapter;

use AzureOss\Storage\Blob\BlobServiceClient;
use AzureOss\Storage\BlobFlysystem\AzureBlobStorageAdapter;
use League\Flysystem\ChecksumProvider;
use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UrlGeneration\PublicUrlGenerator;
use League\Flysystem\UrlGeneration\TemporaryUrlGenerator;

/**
 * Azure Blob Storage through azure-oss/storage-blob-flysystem (ISS00170), the package that follows
 * league/flysystem-azure-blob-storage (abandoned, as microsoft/azure-storage-blob under it).
 *
 * Chosen by Driver when the package is installed (`composer require azure-oss/storage-blob-flysystem`);
 * a site that still has the old package keeps ExmentAdapterAzure. The settings are the same:
 * AZURE_STORAGE_ACCOUNT, AZURE_STORAGE_KEY and the containers (AZURE_STORAGE_CONTAINER_*).
 *
 * The adapter of the package is final: it is held, and the calls are passed to it.
 */
class ExmentAdapterAzureOss implements ExmentAdapterInterface, FilesystemAdapter, PublicUrlGenerator, TemporaryUrlGenerator, ChecksumProvider
{
    use AdapterTrait;

    public function __construct(protected AzureBlobStorageAdapter $inner)
    {
    }

    /**
     * Whether the package is installed.
     */
    public static function available(): bool
    {
        return class_exists(AzureBlobStorageAdapter::class) && class_exists(BlobServiceClient::class);
    }

    /**
     * get adapter class
     */
    // @phpstan-ignore-next-line
    public static function getAdapter($app, $config, $driverKey)
    {
        $mergeConfig = static::getConfig($config);
        $service = BlobServiceClient::fromConnectionString(static::connectionString($mergeConfig));
        $container = $service->getContainerClient(strval(array_get($mergeConfig, 'container')));
        return new self(new AzureBlobStorageAdapter($container));
    }

    /**
     * The connection string of the account, as ExmentAdapterAzure makes it. `endpoint` (optional, not
     * in the settings of a site) points to another endpoint, such as the emulator Azurite.
     *
     * @param array<string, mixed> $config
     */
    public static function connectionString(array $config): string
    {
        $endpoint = strval(array_get($config, 'endpoint'));
        return 'DefaultEndpointsProtocol=' . ($endpoint !== '' && str_starts_with($endpoint, 'http://') ? 'http' : 'https')
            . ';AccountName=' . strval(array_get($config, 'account'))
            . ';AccountKey=' . strval(array_get($config, 'key')) . ';'
            . ($endpoint !== '' ? 'BlobEndpoint=' . $endpoint . ';' : '');
    }

    // @phpstan-ignore-next-line
    public static function getMergeConfigKeys(string $mergeFrom, array $options = []): array
    {
        return [
            'container' => config('exment.rootpath.azure.' . $mergeFrom),
        ];
    }

    /**
     * Get config. Execute merge.
     *
     * @param array $config
     * @return array
     */
    // @phpstan-ignore-next-line
    public static function getConfig($config): array
    {
        $mergeFrom = array_get($config, 'mergeFrom');
        return static::mergeFileConfig('filesystems.disks.azure', "filesystems.disks.$mergeFrom", $mergeFrom);
    }

    public function fileExists(string $path): bool
    {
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
        return $this->inner->read($path);
    }

    public function readStream(string $path)
    {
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
        return $this->inner->mimeType($path);
    }

    public function lastModified(string $path): FileAttributes
    {
        return $this->inner->lastModified($path);
    }

    public function fileSize(string $path): FileAttributes
    {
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

    public function publicUrl(string $path, Config $config): string
    {
        return $this->inner->publicUrl($path, $config);
    }

    public function temporaryUrl(string $path, \DateTimeInterface $expiresAt, Config $config): string
    {
        return $this->inner->temporaryUrl($path, $expiresAt, $config);
    }

    public function checksum(string $path, Config $config): string
    {
        return $this->inner->checksum($path, $config);
    }
}
