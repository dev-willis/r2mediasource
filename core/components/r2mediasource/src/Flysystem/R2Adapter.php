<?php

namespace R2MediaSource\Flysystem;

use Aws\S3\S3ClientInterface;
use Closure;
use InvalidArgumentException;
use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\PathPrefixer;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\Visibility;
use League\MimeTypeDetection\ExtensionMimeTypeDetector;
use League\MimeTypeDetection\MimeTypeDetector;
use R2MediaSource\Support\ErrorDescriber;
use R2MediaSource\Support\PathGuard;
use Throwable;

/**
 * Flysystem adapter for Cloudflare R2.
 *
 * Written against the S3 client directly instead of reusing Flysystem's S3
 * adapter, because that adapter sends ACLs on every write, reads ACLs to copy
 * and makes one HEAD request per metadata call. Here:
 *
 *  - no ACL is ever sent or read; all objects are as public as the bucket
 *  - listings use ListObjectsV2 and remember the size and date they return
 *  - one HEAD per object per request at most, shared by size/date/MIME type
 *  - every path goes through PathGuard before it reaches the client
 *
 * This version is read-only: every write operation is refused.
 *
 * Core MODX processors call the Flysystem API directly, bypassing the media
 * source class, so these rules must hold here and not only in R2MediaSource.
 */
final class R2Adapter implements FilesystemAdapter
{
    /** Upper bound on remembered metadata entries, to cap memory on huge listings. */
    private const MAX_REMEMBERED = 10000;
    private const READ_ONLY = 'This version of the Cloudflare R2 media source is read-only.';

    private PathPrefixer $prefixer;
    private MimeTypeDetector $mimeTypes;

    /** @var array<string, array{size: ?int, lastModified: ?int, mimeType: ?string, complete: bool}|false> false = known missing */
    private array $metadata = [];

    private ?S3ClientInterface $client = null;

    /**
     * @param Closure(): S3ClientInterface $clientFactory called on first use, so
     *        that pages which only build URLs never construct an S3 client
     */
    public function __construct(
        private readonly Closure $clientFactory,
        private readonly string $bucket,
        string $prefix = '',
        ?MimeTypeDetector $mimeTypes = null,
    ) {
        $this->prefixer = new PathPrefixer($prefix);
        $this->mimeTypes = $mimeTypes ?? new ExtensionMimeTypeDetector();
    }

    public function fileExists(string $path): bool
    {
        try {
            $normalized = PathGuard::normalize($path);
            if (is_array($this->metadata[$normalized] ?? null)) {
                return true; // seen in a listing or HEAD this request
            }

            return $this->head($normalized) !== false;
        } catch (Throwable $e) {
            throw UnableToCheckFileExistence::forLocation($path, $e);
        }
    }

    public function read(string $path): string
    {
        return (string)$this->getObject($path)->getContents();
    }

    public function readStream(string $path)
    {
        $body = $this->getObject($path);
        $stream = $body->detach();
        if (!is_resource($stream)) {
            throw UnableToReadFile::fromLocation($path, 'The response body is not a stream.');
        }

        return $stream;
    }

    public function fileSize(string $path): FileAttributes
    {
        $meta = $this->metadataFor($path, FileAttributes::ATTRIBUTE_FILE_SIZE, 'size');

        return new FileAttributes($path, $meta['size'], null, $meta['lastModified'], $meta['mimeType']);
    }

    public function lastModified(string $path): FileAttributes
    {
        $meta = $this->metadataFor($path, FileAttributes::ATTRIBUTE_LAST_MODIFIED, 'lastModified');

        return new FileAttributes($path, $meta['size'], null, $meta['lastModified'], $meta['mimeType']);
    }

    public function mimeType(string $path): FileAttributes
    {
        $meta = $this->metadataFor($path, FileAttributes::ATTRIBUTE_MIME_TYPE, 'mimeType');

        return new FileAttributes($path, $meta['size'], null, $meta['lastModified'], $meta['mimeType']);
    }

    /**
     * R2 has no per-object ACLs: everything is as public as the bucket, and
     * this media source only serves public buckets. Answered without a request.
     */
    public function visibility(string $path): FileAttributes
    {
        return new FileAttributes($path, null, Visibility::PUBLIC);
    }

    public function listContents(string $path, bool $deep): iterable
    {
        try {
            $relative = PathGuard::normalize($path);
        } catch (InvalidArgumentException $e) {
            throw new UnableToReadFile('Invalid path: ' . $e->getMessage(), 0, $e);
        }
        $prefix = $relative === '' ? $this->prefixer->prefixPath('') : $this->prefixer->prefixDirectoryPath($relative);
        $options = ['Bucket' => $this->bucket, 'Prefix' => $prefix];
        if (!$deep) {
            $options['Delimiter'] = '/';
        }

        try {
            foreach ($this->client()->getPaginator('ListObjectsV2', $options) as $page) {
                foreach ($page['CommonPrefixes'] ?? [] as $common) {
                    $dir = rtrim($this->prefixer->stripPrefix($common['Prefix']), '/');
                    if ($dir !== '') {
                        yield new DirectoryAttributes($dir);
                    }
                }
                foreach ($page['Contents'] ?? [] as $object) {
                    $key = $object['Key'];
                    if ($key === $prefix) {
                        continue; // the folder's own marker object
                    }
                    $file = $this->prefixer->stripPrefix($key);
                    if (str_ends_with($file, '/')) {
                        yield new DirectoryAttributes(rtrim($file, '/'));
                        continue;
                    }
                    $size = isset($object['Size']) ? (int)$object['Size'] : null;
                    $lastModified = isset($object['LastModified']) ? $object['LastModified']->getTimestamp() : null;
                    $this->remember($file, ['size' => $size, 'lastModified' => $lastModified, 'mimeType' => null, 'complete' => false]);
                    yield new FileAttributes($file, $size, null, $lastModified);
                }
            }
        } catch (Throwable $e) {
            throw new UnableToReadFile('Unable to list "' . $relative . '": ' . ErrorDescriber::describe($e), 0, $e);
        }
    }

    public function write(string $path, string $contents, Config $config): void
    {
        throw UnableToWriteFile::atLocation($path, self::READ_ONLY);
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        throw UnableToWriteFile::atLocation($path, self::READ_ONLY);
    }

    public function delete(string $path): void
    {
        throw UnableToDeleteFile::atLocation($path, self::READ_ONLY);
    }

    public function deleteDirectory(string $path): void
    {
        throw UnableToDeleteDirectory::atLocation($path, self::READ_ONLY);
    }

    public function createDirectory(string $path, Config $config): void
    {
        throw UnableToCreateDirectory::atLocation($path, self::READ_ONLY);
    }

    public function setVisibility(string $path, string $visibility): void
    {
        throw UnableToSetVisibility::atLocation($path, 'R2 does not support per-object ACLs; visibility is set on the bucket.');
    }

    public function move(string $source, string $destination, Config $config): void
    {
        throw new UnableToMoveFile(self::READ_ONLY);
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        throw new UnableToCopyFile(self::READ_ONLY);
    }

    /**
     * @return array{size: ?int, lastModified: ?int, mimeType: ?string, complete: bool}
     */
    private function metadataFor(string $path, string $type, string $field): array
    {
        $normalized = PathGuard::tryNormalize($path);
        if ($normalized === null || $normalized === '') {
            throw UnableToRetrieveMetadata::create($path, $type, 'Invalid path.');
        }

        try {
            $meta = $this->metadata[$normalized] ?? null;
            // A listing gives size and date but not the stored Content-Type:
            // ask the object itself (once) instead of guessing from the name.
            if ($meta === null || ($meta !== false && $meta[$field] === null && !$meta['complete'])) {
                unset($this->metadata[$normalized]);
                $meta = $this->head($normalized);
            }
        } catch (Throwable $e) {
            throw UnableToRetrieveMetadata::create($path, $type, ErrorDescriber::describe($e), $e);
        }
        if ($meta === false) {
            throw UnableToRetrieveMetadata::create($path, $type, 'File not found.');
        }

        if ($field === 'mimeType' && $meta['mimeType'] === null) {
            $meta['mimeType'] = $this->mimeTypes->detectMimeTypeFromPath($normalized) ?? 'application/octet-stream';
        }
        if ($meta[$field] === null) {
            throw UnableToRetrieveMetadata::create($path, $type, 'Not available.');
        }

        return $meta;
    }

    /**
     * One HEAD request per object per request, remembered (including "missing").
     *
     * @return array{size: ?int, lastModified: ?int, mimeType: ?string, complete: bool}|false
     */
    private function head(string $path): array|false
    {
        $normalized = PathGuard::normalize($path);
        if ($normalized === '') {
            return false;
        }
        $known = $this->metadata[$normalized] ?? null;
        if ($known === false || (is_array($known) && $known['complete'])) {
            return $known;
        }

        try {
            $result = $this->client()->headObject([
                'Bucket' => $this->bucket,
                'Key' => $this->prefixer->prefixPath($normalized),
            ]);
        } catch (Throwable $e) {
            if (ErrorDescriber::isNotFound($e)) {
                $this->remember($normalized, false);

                return false;
            }
            throw $e;
        }

        $type = $result['ContentType'] ?? null;
        $meta = [
            'size' => isset($result['ContentLength']) ? (int)$result['ContentLength'] : null,
            'lastModified' => isset($result['LastModified']) ? $result['LastModified']->getTimestamp() : null,
            'mimeType' => is_string($type) && $type !== '' ? $type : null,
            'complete' => true,
        ];
        $this->remember($normalized, $meta);

        return $meta;
    }

    private function getObject(string $path): \Psr\Http\Message\StreamInterface
    {
        try {
            $normalized = PathGuard::normalize($path);
            if ($normalized === '') {
                throw new InvalidArgumentException('No file given.');
            }

            return $this->client()->getObject([
                'Bucket' => $this->bucket,
                'Key' => $this->prefixer->prefixPath($normalized),
            ])['Body'];
        } catch (Throwable $e) {
            throw UnableToReadFile::fromLocation($path, ErrorDescriber::describe($e), $e);
        }
    }

    private function client(): S3ClientInterface
    {
        return $this->client ??= ($this->clientFactory)();
    }

    private function remember(string $path, array|false $meta): void
    {
        if (count($this->metadata) >= self::MAX_REMEMBERED) {
            array_shift($this->metadata);
        }
        $this->metadata[$path] = $meta;
    }
}
