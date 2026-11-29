<?php

namespace R2MediaSource\Flysystem;

use Aws\CommandInterface;
use Aws\CommandPool;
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
 *  - Content-Type is set from the file name on every write, and risky types
 *    are stored with "Content-Disposition: attachment"
 *  - folders are a marker object ("dir/") plus everything under that prefix;
 *    folder moves and deletes are capped at $maxObjects and never leave a
 *    folder half moved: everything is copied first, copies are rolled back
 *    if any copy fails, and only then are the originals deleted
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
     */
    public function __construct(
        private readonly Closure $clientFactory,
        private readonly string $bucket,
        private readonly string $prefix = '',
        ?MimeTypeDetector $mimeTypes = null,
        array $attachmentExtensions = [],
        private readonly int $maxObjects = 1000,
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
            $this->forget();
        } catch (Throwable $e) {
            throw UnableToDeleteFile::atLocation($path, ErrorDescriber::describe($e), $e);
        }
    }

    /**
     * Deletes the folder marker and everything under the folder, in batches
     * of 1000 keys. Refused (nothing deleted) above $maxObjects.
     */
    public function deleteDirectory(string $path): void
    {
        try {
            $keys = $this->keysUnder($this->dirKey($path));
            $this->deleteKeys($keys);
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
            $this->forget();
        } catch (Throwable $e) {
            throw UnableToCreateDirectory::atLocation($path, ErrorDescriber::describe($e));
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
            $this->client()->copyObject($this->copyArgs($from, $to));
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
                $this->client()->copyObject($this->copyArgs($from, $to));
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
            $keys = $this->keysUnder($from);
            if ($keys === []) {
                throw new InvalidArgumentException('The folder does not exist.');
            }
            if ($this->directoryExists($destination)) {
                throw new InvalidArgumentException('The destination folder already exists.');
            }
            $targets = [];
            foreach ($keys as $key) {
                $target = $to . substr($key, strlen($from));
                if (strlen($target) > self::MAX_KEY_BYTES) {
                    throw new InvalidArgumentException('A path in the destination would be longer than R2 allows.');
                }
                $targets[$key] = $target;
            }

            $client = $this->client();
            $copied = [];
            $failure = null;
            $destinations = array_values($targets);
            // CommandPool numbers commands in the order they are yielded.
            $pool = new CommandPool($client, $this->copyCommands($targets), [
                'concurrency' => self::CONCURRENCY,
                'fulfilled' => static function ($result, int $index) use (&$copied, $destinations): void {
                    $copied[] = $destinations[$index];
                },
                'rejected' => static function ($reason) use (&$failure): void {
                    $failure ??= $reason;
                },
            ]);
            $pool->promise()->wait();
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
            $this->client()->putObject(['Bucket' => $this->bucket, 'Key' => $key, 'Body' => $body] + $this->headersFor($key));
            $this->forget();
        } catch (Throwable $e) {
            throw UnableToWriteFile::atLocation($path, ErrorDescriber::describe($e), $e);
        }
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
     * @param array<string, string> $targets source key => destination key
     * @return \Generator<int, CommandInterface>
     */
    private function copyCommands(array $targets): \Generator
    {
        $client = $this->client();
        foreach ($targets as $from => $to) {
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
     * @return list<string>
     */
    private function keysUnder(string $dirKey): array
    {
        $keys = [];
        foreach ($this->client()->getPaginator('ListObjectsV2', ['Bucket' => $this->bucket, 'Prefix' => $dirKey]) as $page) {
            foreach ($page['Contents'] ?? [] as $object) {
                $keys[] = $object['Key'];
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
