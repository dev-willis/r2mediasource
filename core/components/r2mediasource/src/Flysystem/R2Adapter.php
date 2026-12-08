<?php

namespace R2MediaSource\Flysystem;

use Aws\CommandInterface;
use Aws\CommandPool;
use Aws\Exception\AwsException;
use Aws\Exception\MultipartUploadException;
use Aws\Result;
use Aws\S3\MultipartCopy;
use Aws\S3\MultipartUploader;
use Aws\S3\S3ClientInterface;
use Closure;
use GuzzleHttp\Psr7\Request;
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
use R2MediaSource\Client\UploadSigner;
use R2MediaSource\Support\ErrorDescriber;
use R2MediaSource\Support\ListingCache;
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
 *  - Content-Type is set from the file name on every write, and risky types
 *    are stored with "Content-Disposition: attachment"
 *  - folders are a marker object ("dir/") plus everything under that prefix;
 *    folder moves and deletes are capped at $maxObjects and never leave a
 *    folder half moved: everything is copied first, copies are rolled back
 *    if any copy fails, and only then are the originals deleted
 *  - folder listings can be kept between requests (ListingCache); every
 *    write, successful or not, makes the bucket's cached listings stale
 *  - uploads above $multipartThreshold and copies above 5 GiB are multipart,
 *    with equal part sizes (R2 requires it); a failed multipart upload is
 *    aborted so no parts are left behind
 *
 * Core MODX processors call the Flysystem API directly, bypassing the media
 * source class, so these rules must hold here and not only in R2MediaSource.
 */
final class R2Adapter implements FilesystemAdapter
{
    /** Upper bound on remembered metadata entries, to cap memory on huge listings. */
    private const MAX_REMEMBERED = 10000;
    /** R2 object keys are at most 1024 bytes. */
    public const MAX_KEY_BYTES = 1024;
    /** Largest object a single PutObject or CopyObject can handle. */
    public const MAX_SINGLE_PART_BYTES = 5 * 1024 * 1024 * 1024;
    /** Largest object R2 stores (multipart): 5 TiB less 5 GiB, i.e. about 4.995 TiB. */
    public const MAX_OBJECT_BYTES = 5 * 1024 * 1024 * 1024 * 1024 - 5 * 1024 * 1024 * 1024;
    /** Smallest part size used for multipart uploads (R2's own minimum is 5 MiB). */
    public const MIN_UPLOAD_PART_BYTES = 8 * 1024 * 1024;
    /** Part size for multipart copies: copied inside R2, so fewer, larger parts. */
    public const COPY_PART_BYTES = 512 * 1024 * 1024;
    /** R2 allows at most 10,000 parts per multipart upload. */
    public const MAX_PARTS = 10000;
    /** Parallel parts in a multipart upload or copy. */
    private const PART_CONCURRENCY = 3;
    /** Parallel requests for folder copies and deletes. */
    private const CONCURRENCY = 8;
    /** DeleteObjects takes at most 1000 keys. */
    private const DELETE_BATCH = 1000;

    private PathPrefixer $prefixer;
    private MimeTypeDetector $mimeTypes;

    /** @var array<string, array{size: ?int, lastModified: ?int, mimeType: ?string, complete: bool}|false> false = known missing */
    private array $metadata = [];

    private ?S3ClientInterface $client = null;

    /** @var array<string, true> lower-case extensions served as attachments */
    private array $attachmentExtensions;

    /**
     * @param Closure(): S3ClientInterface $clientFactory called on first use, so
     *        that pages which only build URLs never construct an S3 client
     * @param list<string> $attachmentExtensions extensions stored with
     *        "Content-Disposition: attachment"
     * @param int $maxObjects most objects a folder move or delete may touch
     * @param ListingCache|null $listingCache keeps folder listings between
     *        requests; invalidated by every write
     * @param int $multipartThreshold uploads larger than this many bytes are multipart
     */
    public function __construct(
        private readonly Closure $clientFactory,
        private readonly string $bucket,
        private readonly string $prefix = '',
        ?MimeTypeDetector $mimeTypes = null,
        array $attachmentExtensions = [],
        private readonly int $maxObjects = 1000,
        private readonly ?ListingCache $listingCache = null,
        private readonly int $multipartThreshold = self::MAX_SINGLE_PART_BYTES,
    ) {
        $this->prefixer = new PathPrefixer($prefix);
        $this->attachmentExtensions = array_fill_keys(array_map('strtolower', $attachmentExtensions), true);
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

    /**
     * The folders and files directly in a folder, at most $max of them, from
     * the listing cache or one ListObjectsV2 request per 1000 entries. Not part
     * of Flysystem: the media source uses it for the manager's tree and grid.
     * Sizes and dates go into this request's metadata memory either way.
     *
     * @return array{0: list<DirectoryAttributes|FileAttributes>, 1: bool} entries and whether there were more than $max
     */
    public function listFolder(string $path, int $max): array
    {
        try {
            $relative = PathGuard::normalize($path);
        } catch (InvalidArgumentException $e) {
            throw new UnableToReadFile('Invalid path: ' . $e->getMessage(), 0, $e);
        }
        $prefix = $relative === '' ? $this->prefixer->prefixPath('') : $this->prefixer->prefixDirectoryPath($relative);

        $cached = $this->listingCache?->get($prefix);
        if (is_array($cached) && isset($cached['entries'], $cached['truncated']) && is_array($cached['entries'])) {
            $entries = [];
            foreach ($cached['entries'] as $e) {
                if (($e[0] ?? null) === 'd') {
                    $entries[] = new DirectoryAttributes((string)$e[1]);
                } elseif (($e[0] ?? null) === 'f') {
                    $file = (string)$e[1];
                    $this->remember($file, ['size' => $e[2], 'lastModified' => $e[3], 'mimeType' => null, 'complete' => false]);
                    $entries[] = new FileAttributes($file, $e[2], null, $e[3]);
                }
            }

            return [$entries, (bool)$cached['truncated']];
        }

        $entries = $stored = [];
        $truncated = false;
        foreach ($this->listContents($relative, false) as $item) {
            if (count($entries) >= $max) {
                // Only now is it known that there is more; later pages are never fetched.
                $truncated = true;
                break;
            }
            $entries[] = $item;
            $stored[] = $item instanceof FileAttributes
                ? ['f', $item->path(), $item->fileSize(), $item->lastModified()]
                : ['d', $item->path()];
        }
        $this->listingCache?->put($prefix, ['entries' => $stored, 'truncated' => $truncated]);

        return [$entries, $truncated];
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $this->put($path, $contents);
    }

    /**
     * @param resource $contents
     */
    public function writeStream(string $path, $contents, Config $config): void
    {
        if (!is_resource($contents)) {
            throw UnableToWriteFile::atLocation($path, 'Expected a stream.');
        }
        $this->put($path, $contents);
    }

    public function delete(string $path): void
    {
        try {
            $key = $this->fileKey($path);
            $this->client()->deleteObject(['Bucket' => $this->bucket, 'Key' => $key]);
        } catch (Throwable $e) {
            throw UnableToDeleteFile::atLocation($path, ErrorDescriber::describe($e), $e);
        } finally {
            $this->forget();
        }
    }

    /**
     * Deletes the folder marker and everything under the folder, in batches
     * of 1000 keys. Refused (nothing deleted) above $maxObjects.
     */
    public function deleteDirectory(string $path): void
    {
        try {
            $objects = $this->keysUnder($this->dirKey($path));
            $this->deleteKeys(array_column($objects, 0));
        } catch (TooManyObjects $e) {
            throw $e;
        } catch (Throwable $e) {
            throw UnableToDeleteDirectory::atLocation($path, ErrorDescriber::describe($e), $e);
        } finally {
            $this->forget();
        }
    }

    /**
     * R2 has no folders: an empty "dir/" marker object keeps an empty folder
     * visible. Parent folders need no markers; they exist through their content.
     */
    public function createDirectory(string $path, Config $config): void
    {
        try {
            $key = $this->dirKey($path, true);
            $this->client()->putObject(['Bucket' => $this->bucket, 'Key' => $key, 'Body' => '']);
        } catch (Throwable $e) {
            throw UnableToCreateDirectory::atLocation($path, ErrorDescriber::describe($e));
        } finally {
            $this->forget();
        }
    }

    public function setVisibility(string $path, string $visibility): void
    {
        throw UnableToSetVisibility::atLocation($path, 'R2 does not support per-object ACLs; visibility is set on the bucket.');
    }

    /**
     * Copy, then delete the original. The copy keeps the object's stored
     * headers unless the extension changes, in which case Content-Type and
     * Content-Disposition are set for the new name.
     */
    public function move(string $source, string $destination, Config $config): void
    {
        try {
            $from = $this->fileKey($source);
            $to = $this->fileKey($destination, true);
            if ($from === $to) {
                return;
            }
            $this->copyKey($from, $to, $this->knownSize($source));
            $this->client()->deleteObject(['Bucket' => $this->bucket, 'Key' => $from]);
        } catch (Throwable $e) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $e instanceof InvalidArgumentException ? $e : new \RuntimeException(ErrorDescriber::describe($e), 0, $e));
        } finally {
            $this->forget();
        }
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        try {
            $from = $this->fileKey($source);
            $to = $this->fileKey($destination, true);
            if ($from !== $to) {
                $this->copyKey($from, $to, $this->knownSize($source));
            }
        } catch (Throwable $e) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $e instanceof InvalidArgumentException ? $e : new \RuntimeException(ErrorDescriber::describe($e), 0, $e));
        } finally {
            $this->forget();
        }
    }

    /**
     * Whether anything (a marker or any object) exists under "path/". One
     * ListObjectsV2 request for a single key.
     */
    public function directoryExists(string $path): bool
    {
        try {
            $prefix = $this->dirKey($path);
            $result = $this->client()->listObjectsV2(['Bucket' => $this->bucket, 'Prefix' => $prefix, 'MaxKeys' => 1]);

            return (int)($result['KeyCount'] ?? 0) > 0;
        } catch (Throwable $e) {
            throw UnableToCheckFileExistence::forLocation($path, $e);
        }
    }

    /**
     * Moves a folder with everything in it. Refused (nothing changed) above
     * $maxObjects, if the destination is inside the source, or if the
     * destination folder already has content. All objects are copied first,
     * in parallel; if any copy fails the copies are deleted again and the
     * source is untouched. Only after every copy succeeded are the originals
     * deleted.
     *
     * @throws TooManyObjects|UnableToMoveFile
     */
    public function moveDirectory(string $source, string $destination): void
    {
        try {
            $from = $this->dirKey($source);
            $to = $this->dirKey($destination, true);
            if ($from === $to) {
                return;
            }
            if (str_starts_with($to, $from)) {
                throw new InvalidArgumentException('A folder cannot be moved into itself.');
            }
            $objects = $this->keysUnder($from);
            if ($objects === []) {
                throw new InvalidArgumentException('The folder does not exist.');
            }
            if ($this->directoryExists($destination)) {
                throw new InvalidArgumentException('The destination folder already exists.');
            }
            $keys = $small = $large = [];
            foreach ($objects as [$key, $size]) {
                $target = $to . substr($key, strlen($from));
                if (strlen($target) > self::MAX_KEY_BYTES) {
                    throw new InvalidArgumentException('A path in the destination would be longer than R2 allows.');
                }
                $keys[] = $key;
                if ($size > self::MAX_SINGLE_PART_BYTES) {
                    $large[] = [$key, $target, $size];
                } else {
                    $small[] = [$key, $target];
                }
            }

            $client = $this->client();
            $copied = [];
            $failure = null;
            $destinations = array_column($small, 1);
            // CommandPool numbers commands in the order they are yielded.
            $pool = new CommandPool($client, $this->copyCommands($small), [
                'concurrency' => self::CONCURRENCY,
                'fulfilled' => static function ($result, int $index) use (&$copied, $destinations): void {
                    $copied[] = $destinations[$index];
                },
                'rejected' => static function ($reason) use (&$failure): void {
                    $failure ??= $reason;
                },
            ]);
            $pool->promise()->wait();
            // Objects over 5 GiB, one after the other (each copies its parts in parallel).
            foreach ($failure === null ? $large : [] as [$key, $target, $size]) {
                try {
                    $this->multipartCopy($key, $target, $size);
                    $copied[] = $target;
                } catch (Throwable $e) {
                    $failure = $e;
                    break;
                }
            }
            if ($failure !== null) {
                try {
                    $this->deleteKeys($copied);
                } catch (Throwable) {
                    // Reported below; the originals are intact either way.
                }
                throw new \RuntimeException('Copying failed, nothing was moved: ' . ErrorDescriber::describe($failure), 0, $failure instanceof Throwable ? $failure : null);
            }

            try {
                $this->deleteKeys($keys);
            } catch (Throwable $e) {
                throw new PartiallyMoved('Everything was copied to the new folder, but some originals could not be deleted: ' . ErrorDescriber::describe($e), 0, $e);
            }
        } catch (TooManyObjects | PartiallyMoved $e) {
            throw $e;
        } catch (Throwable $e) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $e);
        } finally {
            $this->forget();
        }
    }

    /**
     * @param string|resource $body
     */
    private function put(string $path, $body): void
    {
        try {
            $key = $this->fileKey($path, true);
            $size = is_resource($body) ? (fstat($body)['size'] ?? null) : strlen($body);
            if ($size !== null && $size > self::MAX_OBJECT_BYTES) {
                throw new InvalidArgumentException('The file is larger than R2 can store.');
            }
            if (is_resource($body) && $size !== null && $size > $this->multipartThreshold) {
                $this->multipartUpload($key, $body, $size);
            } else {
                $this->client()->putObject(['Bucket' => $this->bucket, 'Key' => $key, 'Body' => $body] + $this->headersFor($key));
            }
        } catch (Throwable $e) {
            throw UnableToWriteFile::atLocation($path, ErrorDescriber::describe($e), $e);
        } finally {
            $this->forget();
        }
    }

    /**
     * Uploads a stream in equal parts (R2 rejects unequal ones; only the last
     * may be smaller), PART_CONCURRENCY at a time. The SDK retries failed
     * parts; if the upload still fails it is aborted, so no parts are left.
     *
     * @param resource $body
     */
    private function multipartUpload(string $key, $body, int $size): void
    {
        $headers = $this->headersFor($key);
        $uploader = new MultipartUploader($this->client(), $body, [
            'bucket' => $this->bucket,
            'key' => $key,
            'part_size' => self::partSize($size, self::MIN_UPLOAD_PART_BYTES),
            'concurrency' => self::PART_CONCURRENCY,
            'before_initiate' => static function (CommandInterface $command) use ($headers): void {
                foreach ($headers as $name => $value) {
                    $command[$name] = $value;
                }
            },
        ]);
        try {
            $uploader->upload();
        } catch (MultipartUploadException $e) {
            $this->abortUpload($key, $e);
            throw $e;
        }
    }

    /**
     * Copies one object: CopyObject up to 5 GiB, a multipart copy above.
     *
     * @param int|null $size the source's size, if known (null: CopyObject)
     */
    private function copyKey(string $from, string $to, ?int $size): void
    {
        if ($size !== null && $size > self::MAX_SINGLE_PART_BYTES) {
            $this->multipartCopy($from, $to, $size);

            return;
        }
        $this->client()->copyObject($this->copyArgs($from, $to));
    }

    /**
     * Copies an object over 5 GiB with UploadPartCopy. As with CopyObject,
     * the stored headers are kept unless the extension changes, in which case
     * they are set for the new name. The source's metadata is read here and
     * passed on without its ETag, so the SDK sends no x-amz-copy-source-if-match
     * (R2 does not support conditional headers on UploadPartCopy). The source
     * is passed as bucket and key, so the SDK encodes it like copyArgs() does.
     */
    private function multipartCopy(string $from, string $to, int $size): void
    {
        $client = $this->client();
        $source = $client->headObject(['Bucket' => $this->bucket, 'Key' => $from])->toArray();
        unset($source['ETag'], $source['VersionId'], $source['@metadata']);
        $source['ContentLength'] = $size;
        $config = [
            'bucket' => $this->bucket,
            'key' => $to,
            'part_size' => self::partSize($size, self::COPY_PART_BYTES),
            'concurrency' => self::PART_CONCURRENCY,
            'source_metadata' => new Result($source),
            'metadata_directive' => 'COPY',
        ];
        if (strtolower(pathinfo($from, PATHINFO_EXTENSION)) !== strtolower(pathinfo($to, PATHINFO_EXTENSION))) {
            $headers = $this->headersFor($to);
            $config['metadata_directive'] = 'REPLACE';
            $config['before_initiate'] = static function (CommandInterface $command) use ($headers): void {
                foreach ($headers as $name => $value) {
                    $command[$name] = $value;
                }
            };
        }
        $copier = new MultipartCopy($client, ['source_bucket' => $this->bucket, 'source_key' => $from], $config);
        try {
            $copier->copy();
        } catch (MultipartUploadException $e) {
            $this->abortUpload($to, $e);
            throw $e;
        }
    }

    private function abortUpload(string $key, MultipartUploadException $e): void
    {
        $uploadId = $e->getState()->getId()['UploadId'] ?? null;
        if (!is_string($uploadId) || $uploadId === '') {
            return; // the upload was never started
        }
        try {
            $this->client()->abortMultipartUpload(['Bucket' => $this->bucket, 'Key' => $key, 'UploadId' => $uploadId]);
        } catch (Throwable) {
            // R2 aborts incomplete uploads after 7 days by default.
        }
    }

    /**
     * Part size for an object: at least $minimum, whole MiB, and large enough
     * to stay within MAX_PARTS parts.
     */
    public static function partSize(int $size, int $minimum): int
    {
        $mib = 1024 * 1024;

        return max($minimum, (int)ceil($size / self::MAX_PARTS / $mib) * $mib);
    }

    /**
     * The object's size from this request's metadata memory or one HEAD;
     * null if unknown (the copy then fails or succeeds on its own).
     */
    private function knownSize(string $path): ?int
    {
        try {
            $meta = $this->head(PathGuard::normalize($path));
        } catch (Throwable) {
            return null;
        }

        return is_array($meta) ? $meta['size'] : null;
    }

    /**
     * Content-Type from the file name (never from the client), and
     * attachment disposition for types that could run script in a browser.
     *
     * @return array<string, string>
     */
    public function headersFor(string $key): array
    {
        $headers = ['ContentType' => $this->mimeTypes->detectMimeTypeFromPath($key) ?? 'application/octet-stream'];
        $ext = strtolower(pathinfo($key, PATHINFO_EXTENSION));
        if ($ext !== '' && isset($this->attachmentExtensions[$ext])) {
            $headers['ContentDisposition'] = 'attachment';
        }

        return $headers;
    }

    /**
     * @return array<string, mixed>
     */
    private function copyArgs(string $from, string $to): array
    {
        $args = [
            'Bucket' => $this->bucket,
            'Key' => $to,
            'CopySource' => $this->bucket . '/' . PathGuard::encodeForUrl($from),
        ];
        if (strtolower(pathinfo($from, PATHINFO_EXTENSION)) !== strtolower(pathinfo($to, PATHINFO_EXTENSION))) {
            $args['MetadataDirective'] = 'REPLACE';
            $args += $this->headersFor($to);
        }

        return $args;
    }

    /**
     * @param list<array{0: string, 1: string}> $targets [source key, destination key]
     * @return \Generator<int, CommandInterface>
     */
    private function copyCommands(array $targets): \Generator
    {
        $client = $this->client();
        foreach ($targets as [$from, $to]) {
            // Same name under another folder: stored headers are kept.
            yield $client->getCommand('CopyObject', [
                'Bucket' => $this->bucket,
                'Key' => $to,
                'CopySource' => $this->bucket . '/' . PathGuard::encodeForUrl($from),
            ]);
        }
    }

    /**
     * Every key under a folder prefix, the marker included. Stops listing and
     * throws as soon as there are more than $maxObjects.
     *
     * @return list<array{0: string, 1: int}> [key, size]
     */
    private function keysUnder(string $dirKey): array
    {
        $keys = [];
        foreach ($this->client()->getPaginator('ListObjectsV2', ['Bucket' => $this->bucket, 'Prefix' => $dirKey]) as $page) {
            foreach ($page['Contents'] ?? [] as $object) {
                $keys[] = [(string)$object['Key'], (int)($object['Size'] ?? 0)];
            }
            if (count($keys) > $this->maxObjects) {
                throw new TooManyObjects($this->maxObjects);
            }
        }

        return $keys;
    }

    /**
     * @param list<string> $keys
     */
    private function deleteKeys(array $keys): void
    {
        if ($keys === []) {
            return;
        }
        $client = $this->client();
        $commands = [];
        foreach (array_chunk($keys, self::DELETE_BATCH) as $batch) {
            $commands[] = $client->getCommand('DeleteObjects', [
                'Bucket' => $this->bucket,
                'Delete' => ['Objects' => array_map(static fn ($k) => ['Key' => $k], $batch), 'Quiet' => true],
            ]);
        }
        $failed = 0;
        $first = null;
        foreach (CommandPool::batch($client, $commands, ['concurrency' => self::CONCURRENCY]) as $result) {
            if ($result instanceof Throwable) {
                $first ??= $result;
                $failed++;
            } elseif (!empty($result['Errors'])) {
                $failed += count($result['Errors']);
                $first ??= new \RuntimeException('DeleteObjects, ' . ($result['Errors'][0]['Code'] ?? 'error'));
            }
        }
        if ($first !== null) {
            throw $first;
        }
    }

    /**
     * Full object key for a file path. Refuses the root and keys over R2's
     * length limit. Keys being written must also be displayable: the manager
     * hides names it cannot display safely, so such objects could be created
     * but never seen or removed there.
     */
    private function fileKey(string $path, bool $forWrite = false): string
    {
        $normalized = PathGuard::normalize($path);
        if ($normalized === '') {
            throw new InvalidArgumentException('No file given.');
        }
        if ($forWrite) {
            self::assertDisplaySafe($normalized);
        }
        $key = $this->prefixer->prefixPath($normalized);
        if (strlen($key) > self::MAX_KEY_BYTES) {
            throw new InvalidArgumentException('The path is longer than R2 allows.');
        }

        return $key;
    }

    /**
     * Full key prefix ("…/") of a folder path. Refuses the root: the media
     * source root itself cannot be deleted or moved.
     */
    private function dirKey(string $path, bool $forWrite = false): string
    {
        $normalized = PathGuard::normalize($path);
        if ($normalized === '') {
            throw new InvalidArgumentException('The root folder cannot be changed.');
        }
        if ($forWrite) {
            self::assertDisplaySafe($normalized);
        }
        $key = $this->prefixer->prefixDirectoryPath($normalized);
        if (strlen($key) > self::MAX_KEY_BYTES) {
            throw new InvalidArgumentException('The path is longer than R2 allows.');
        }

        return $key;
    }

    private static function assertDisplaySafe(string $path): void
    {
        foreach (explode('/', $path) as $segment) {
            if (!PathGuard::isDisplaySafe($segment)) {
                throw new InvalidArgumentException('The name contains characters the manager cannot display safely.');
            }
        }
    }

    /**
     * Drops remembered metadata after a write. Writes are rare next to reads,
     * so the whole memo is cleared rather than tracking affected paths.
     */
    private function forget(): void
    {
        $this->metadata = [];
        $this->listingCache?->invalidate();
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

    /**
     * A presigned GET URL for a file, valid from $start for $ttl seconds.
     * Signed locally: no request is made (the client is built if needed).
     *
     * @param array<string, string> $overrides response headers to sign in:
     *        ResponseCacheControl, ResponseContentDisposition, ResponseContentType
     */
    public function presignedGetUrl(string $path, int $start, int $ttl, array $overrides = []): string
    {
        $allowed = array_intersect_key($overrides, array_flip(['ResponseCacheControl', 'ResponseContentDisposition', 'ResponseContentType']));
        $command = $this->client()->getCommand('GetObject', ['Bucket' => $this->bucket, 'Key' => $this->fileKey($path)] + $allowed);

        return (string)$this->client()->createPresignedRequest($command, $start + $ttl, ['start_time' => $start])->getUri();
    }

    /**
     * A presigned PutObject for a direct upload, valid $ttl seconds from now.
     * Content-Type and disposition come from the name, as for every write;
     * with $ifNoneMatch R2 refuses the upload if the key exists, and with
     * $size it accepts exactly that many bytes. All of these are signed
     * (UploadSigner), so the uploader must send them unchanged. Local: no
     * request.
     *
     * @return array{url: string, headers: array<string, string>} the headers
     *         the uploader must send (Content-Length is set by HTTP clients)
     */
    public function presignedPutUrl(string $path, int $ttl, bool $ifNoneMatch, ?int $size): array
    {
        $key = $this->fileKey($path, true);
        $headers = [];
        foreach ($this->headersFor($key) as $param => $value) {
            $headers[$param === 'ContentType' ? 'Content-Type' : 'Content-Disposition'] = $value;
        }
        if ($ifNoneMatch) {
            $headers['If-None-Match'] = '*';
        }
        $signed = $headers + ($size !== null ? ['Content-Length' => (string)$size] : []);
        $client = $this->client();
        // The SDK builds the URL (endpoint, bucket, key encoding); the request
        // to sign carries only our headers.
        $command = $client->getCommand('PutObject', ['Bucket' => $this->bucket, 'Key' => $key]);
        $command->getHandlerList()->remove('signer');
        $command->getHandlerList()->remove('s3.checksum');
        $uri = \Aws\serialize($command)->getUri();
        $request = (new UploadSigner($client->getRegion()))->presign(
            new Request('PUT', $uri, $signed),
            $client->getCredentials()->wait(),
            time() + $ttl,
        );

        return ['url' => (string)$request->getUri(), 'headers' => $headers];
    }

    /**
     * Starts a multipart upload with the headers for the name, set here so
     * the uploader of the parts cannot change them. One request.
     */
    public function startMultipart(string $path): string
    {
        $key = $this->fileKey($path, true);
        $result = $this->client()->createMultipartUpload(['Bucket' => $this->bucket, 'Key' => $key] + $this->headersFor($key));

        return (string)$result['UploadId'];
    }

    /**
     * A presigned UploadPart, valid $ttl seconds from now. Local: no request.
     */
    public function presignedPartUrl(string $path, string $uploadId, int $part, int $ttl): string
    {
        $client = $this->client();
        $command = $client->getCommand('UploadPart', [
            'Bucket' => $this->bucket,
            'Key' => $this->fileKey($path, true),
            'UploadId' => $uploadId,
            'PartNumber' => $part,
        ]);

        return (string)$client->createPresignedRequest($command, time() + $ttl)->getUri();
    }

    /**
     * Completes a multipart upload; with $ifNoneMatch R2 refuses it (412) if
     * the key exists by then. Empties the listing cache either way.
     *
     * @param list<array{partNumber: int, etag: string}> $parts sorted
     */
    public function completeMultipart(string $path, string $uploadId, array $parts, bool $ifNoneMatch): void
    {
        $args = [
            'Bucket' => $this->bucket,
            'Key' => $this->fileKey($path, true),
            'UploadId' => $uploadId,
            'MultipartUpload' => ['Parts' => array_map(static fn (array $p) => ['PartNumber' => $p['partNumber'], 'ETag' => $p['etag']], $parts)],
        ];
        if ($ifNoneMatch) {
            $args['IfNoneMatch'] = '*';
        }
        try {
            $this->client()->completeMultipartUpload($args);
        } finally {
            $this->forget();
        }
    }

    /**
     * Aborts a multipart upload; one that is already gone is not an error.
     */
    public function abortMultipart(string $path, string $uploadId): void
    {
        try {
            $this->client()->abortMultipartUpload(['Bucket' => $this->bucket, 'Key' => $this->fileKey($path, true), 'UploadId' => $uploadId]);
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() !== 'NoSuchUpload' && $e->getStatusCode() !== 404) {
                throw $e;
            }
        }
    }

    /**
     * For checking a direct upload: forgets what this request knew about
     * files and empties the listing cache (the upload bypassed both), then
     * reads the first $bytes with one ranged GET, or with $bytes = 0 only
     * the size (one HEAD).
     *
     * @return array{head: string, size: int}|false false: no such file
     */
    public function inspectUpload(string $path, int $bytes): array|false
    {
        $this->forget();
        $key = $this->fileKey($path);
        try {
            if ($bytes <= 0) {
                $result = $this->client()->headObject(['Bucket' => $this->bucket, 'Key' => $key]);

                return ['head' => '', 'size' => (int)($result['ContentLength'] ?? 0)];
            }
            $result = $this->client()->getObject(['Bucket' => $this->bucket, 'Key' => $key, 'Range' => 'bytes=0-' . ($bytes - 1)]);
            $range = (string)($result['ContentRange'] ?? '');
            $size = preg_match('#/(\d+)$#', $range, $m) ? (int)$m[1] : (int)($result['ContentLength'] ?? 0);

            return ['head' => (string)$result['Body'], 'size' => $size];
        } catch (AwsException $e) {
            if (ErrorDescriber::isNotFound($e)) {
                return false;
            }
            if ($e->getStatusCode() === 416) {
                return ['head' => '', 'size' => 0]; // an empty object has no first byte
            }
            throw $e;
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
