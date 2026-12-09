<?php

namespace R2MediaSource\Api;

use Aws\Exception\AwsException;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\MimeTypeDetection\ExtensionMimeTypeDetector;
use MODX\Revolution\modX;
use R2MediaSource\Config\SourceConfig;
use R2MediaSource\Flysystem\R2Adapter;
use R2MediaSource\Flysystem\TooManyObjects;
use R2MediaSource\Sources\R2MediaSource;
use R2MediaSource\Support\ContentCheck;
use R2MediaSource\Support\ErrorDescriber;
use R2MediaSource\Support\PathGuard;
use R2MediaSource\Support\SigningWindow;
use Throwable;

/**
 * Files of one R2 media source, for snippets, plugins and other extras.
 * Get one from R2::source().
 *
 * Trust: this API is for code the site owner installs. It does not check the
 * current user's permissions or media source access policies. It always
 * applies the manager's safety rules: paths cannot leave the source's prefix,
 * names must be safe to show, extensions must be allowed (allowedFileTypes,
 * else upload_files; never one a web server would run), files with an image
 * extension must contain that image, and Content-Type and disposition come
 * from the file name. Paths taken from a request are therefore safe to pass
 * in, but can reach any file of the source.
 *
 * Paths are relative to the source root, with "/" separators.
 */
final class Files
{
    /** Default lifetime of upload URLs, in seconds. */
    public const DEFAULT_UPLOAD_TTL = 900;

    /** Highest multipart part number R2 accepts. */
    public const MAX_PART_NUMBER = 10000;

    /** R2's answers to a bad completion: the caller's mistake, not a failure. */
    private const BAD_COMPLETION = ['InvalidPart', 'InvalidPartOrder', 'EntityTooSmall', 'NoSuchUpload', 'MalformedXML', 'InvalidArgument'];

    private readonly FilesystemOperator $filesystem;
    private readonly R2Adapter $adapter;
    private readonly SourceConfig $config;

    /**
     * @internal use R2::source()
     */
    public function __construct(private readonly modX $modx, private readonly R2MediaSource $source)
    {
        $this->filesystem = $source->getFilesystem();
        $this->adapter = $source->apiAdapter();
        $this->config = $source->getConfig();
    }

    public function id(): int
    {
        return (int)$this->source->get('id');
    }

    public function name(): string
    {
        return (string)$this->source->get('name');
    }

    public function isPrivate(): bool
    {
        return $this->config->private;
    }

    /**
     * Whether the source lets snippets link to its files: always for public
     * sources, only with snippet_access on for private ones.
     */
    public function allowsSnippets(): bool
    {
        return !$this->config->private || $this->config->snippetAccess;
    }

    /*
     * URLs: built locally, no request.
     */

    /**
     * The public URL of a file. Does not check that it exists.
     *
     * @throws R2Exception not_public, invalid_path
     */
    public function url(string $path): string
    {
        if ($this->config->private) {
            throw new R2Exception(R2Exception::NOT_PUBLIC, 'Media source "' . $this->name() . '" is private: use signedUrl().');
        }
        $file = $this->filePath($path);

        return $this->config->publicUrl . PathGuard::encodeForUrl($this->config->prefix) . PathGuard::encodeForUrl($file);
    }

    /**
     * A presigned GET URL, for public and private sources, valid for at least
     * $ttl seconds. Built locally: no request, and no check that the file
     * exists. The same URL is returned for a while (up to half of $ttl), so
     * browsers and pages can cache it.
     *
     * @param int $ttl seconds, 1 to 604800 (7 days)
     * @param string|null $download makes the browser save the file under this
     *        name instead of showing it
     *
     * @throws R2Exception invalid_path, invalid_argument
     */
    public function signedUrl(string $path, int $ttl = 3600, ?string $download = null): string
    {
        $file = $this->filePath($path);
        self::checkTtl($ttl);
        // Signed at the start of a window and valid $ttl past its end, so
        // every URL handed out lasts at least $ttl; R2 allows 7 days at most.
        $window = SigningWindow::for(time(), $ttl);
        $step = $window['expires'] - $window['start'] - $window['maxAge'];
        [$start, $lifetime] = $ttl + $step <= SourceConfig::MAX_SIGNED_URL_TTL
            ? [$window['start'], $ttl + $step]
            : [time(), $ttl];
        $overrides = [];
        if ($download !== null) {
            // Only ever "attachment": an override could otherwise make an
            // HTML or SVG file display inline.
            $overrides['ResponseContentDisposition'] = self::attachmentHeader($download);
        }
        try {
            return $this->adapter->presignedGetUrl($file, $start, $lifetime, $overrides);
        } catch (Throwable $e) {
            throw $this->failed('sign a URL for', $file, $e);
        }
    }

    /*
     * Reading
     */

    /**
     * One HEAD request (remembered for the rest of the request).
     *
     * @throws R2Exception invalid_path, request_failed
     */
    public function exists(string $path): bool
    {
        $file = $this->filePath($path);
        try {
            return $this->filesystem->fileExists($file);
        } catch (FilesystemException $e) {
            throw $this->failed('check', $file, $e);
        }
    }

    /**
     * Size, date and stored Content-Type: one HEAD request.
     *
     * @throws R2Exception invalid_path, not_found, request_failed
     */
    public function info(string $path): FileInfo
    {
        $file = $this->existingFile($path);
        try {
            return new FileInfo(
                $file,
                $this->filesystem->fileSize($file),
                $this->filesystem->lastModified($file),
                self::extension($file),
                $this->filesystem->mimeType($file),
            );
        } catch (FilesystemException $e) {
            throw $this->failed('read metadata of', $file, $e);
        }
    }

    /**
     * Files and folders in a folder ('' for the root), sorted by name. Names
     * the manager hides as unsafe are left out. Non-recursive listings use the
     * listing cache. At most $limit entries (the manager's limit by default).
     *
     * @return list<FileInfo|FolderInfo>
     *
     * @throws R2Exception invalid_path, request_failed
     */
    public function list(string $folder = '', bool $recursive = false, int $limit = R2MediaSource::MAX_LIST_ENTRIES): array
    {
        $dir = $this->folderPath($folder, true);
        $limit = max(1, $limit);
        try {
            $items = $recursive
                ? $this->deepListing($dir, $limit)
                : $this->adapter->listFolder($dir, $limit)[0];
        } catch (FilesystemException $e) {
            throw $this->failed('list', $dir === '' ? '/' : $dir, $e);
        }
        $detector = new ExtensionMimeTypeDetector();
        $out = [];
        foreach ($items as $item) {
            $path = $item->path();
            if (PathGuard::tryNormalize($path) === null || !$this->displaySafe($path)) {
                continue;
            }
            $out[$path] = $item instanceof DirectoryAttributes
                ? new FolderInfo($path)
                : new FileInfo(
                    $path,
                    (int)($item instanceof FileAttributes ? $item->fileSize() : 0),
                    $item instanceof FileAttributes ? $item->lastModified() : null,
                    self::extension($path),
                    $detector->detectMimeTypeFromPath($path) ?? 'application/octet-stream',
                );
        }
        ksort($out, SORT_STRING);

        return array_values($out);
    }

    /**
     * The whole file as a string; refused above 16 MB (use readStream()).
     *
     * @throws R2Exception invalid_path, not_found, too_large, request_failed
     */
    public function read(string $path): string
    {
        $file = $this->existingFile($path);
        try {
            if ($this->filesystem->fileSize($file) > R2MediaSource::MAX_READ_BYTES) {
                throw new R2Exception(R2Exception::TOO_LARGE, '"' . $file . '" is larger than 16 MB: use readStream().');
            }

            return $this->filesystem->read($file);
        } catch (FilesystemException $e) {
            throw $this->failed('read', $file, $e);
        }
    }

    /**
     * @return resource a stream of the file; close it when done
     *
     * @throws R2Exception invalid_path, not_found, request_failed
     */
    public function readStream(string $path)
    {
        $file = $this->existingFile($path);
        try {
            return $this->filesystem->readStream($file);
        } catch (FilesystemException $e) {
            throw $this->failed('read', $file, $e);
        }
    }

    /*
     * Writing: every write applies the safety rules above.
     */

    /**
     * Writes a file from a string or a stream resource. Streams larger than
     * the source's multipart_threshold go up in parts.
     *
     * @param string|resource $contents
     *
     * Refused (too_large) over the source's upload_max_mb, if it sets one.
     *
     * @throws R2Exception invalid_path, not_allowed, content_mismatch, exists, too_large, request_failed
     */
    public function write(string $path, mixed $contents, bool $overwrite = true): void
    {
        $file = $this->writablePath($path);
        if (is_string($contents)) {
            $this->checkWriteSize($file, strlen($contents));
            $this->checkContent($file, substr($contents, 0, ContentCheck::HEAD_BYTES));
            $this->checkOverwrite($file, $overwrite);
            try {
                $this->filesystem->write($file, $contents);
            } catch (FilesystemException $e) {
                throw $this->failed('write', $file, $e);
            }

            return;
        }
        if (!is_resource($contents)) {
            throw new R2Exception(R2Exception::INVALID_ARGUMENT, 'write() takes a string or a stream resource.');
        }
        $stream = $contents;
        if (!(stream_get_meta_data($stream)['seekable'] ?? false)) {
            // The first bytes are checked and the stream sent from the start.
            $stream = fopen('php://temp', 'w+b');
            stream_copy_to_stream($contents, $stream);
        }
        $offset = ftell($stream) ?: 0;
        $head = (string)fread($stream, ContentCheck::HEAD_BYTES);
        fseek($stream, $offset);
        $total = fstat($stream)['size'] ?? null;
        try {
            $this->checkWriteSize($file, $total === null ? null : max(0, $total - $offset));
            $this->checkContent($file, $head);
            $this->checkOverwrite($file, $overwrite);
            $this->filesystem->writeStream($file, $stream);
        } catch (FilesystemException $e) {
            throw $this->failed('write', $file, $e);
        } finally {
            if ($stream !== $contents) {
                fclose($stream);
            }
        }
    }

    /**
     * Uploads a local file, streamed from disk. Refused (too_large) over the
     * source's upload_max_mb, if it sets one.
     *
     * @throws R2Exception invalid_argument, invalid_path, not_allowed, content_mismatch, exists, too_large, request_failed
     */
    public function upload(string $localFile, string $path, bool $overwrite = true): void
    {
        if (!is_file($localFile) || !is_readable($localFile)) {
            throw new R2Exception(R2Exception::INVALID_ARGUMENT, 'Not a readable file: ' . basename($localFile));
        }
        if ((int)filesize($localFile) > R2Adapter::MAX_OBJECT_BYTES) {
            throw new R2Exception(R2Exception::TOO_LARGE, basename($localFile) . ' is larger than R2 allows.');
        }
        $stream = fopen($localFile, 'rb');
        if (!is_resource($stream)) {
            throw new R2Exception(R2Exception::INVALID_ARGUMENT, 'Cannot open ' . basename($localFile));
        }
        try {
            $this->write($path, $stream, $overwrite);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Deletes a file. Deleting a file that does not exist is not an error.
     *
     * @throws R2Exception invalid_path, request_failed
     */
    public function delete(string $path): void
    {
        $file = $this->filePath($path);
        try {
            $this->filesystem->delete($file);
        } catch (FilesystemException $e) {
            throw $this->failed('delete', $file, $e);
        }
    }

    /**
     * Moves (renames) a file within this source: a server-side copy, then a
     * delete. A change of extension updates Content-Type and disposition.
     *
     * @throws R2Exception invalid_path, not_found, not_allowed, exists, request_failed
     */
    public function move(string $from, string $to, bool $overwrite = false): void
    {
        [$source, $target] = $this->transfer($from, $to, $overwrite);
        try {
            $this->filesystem->move($source, $target);
        } catch (FilesystemException $e) {
            throw $this->failed('move', $source, $e);
        }
    }

    /**
     * Copies a file within this source, server-side.
     *
     * @throws R2Exception invalid_path, not_found, not_allowed, exists, request_failed
     */
    public function copy(string $from, string $to, bool $overwrite = false): void
    {
        [$source, $target] = $this->transfer($from, $to, $overwrite);
        try {
            $this->filesystem->copy($source, $target);
        } catch (FilesystemException $e) {
            throw $this->failed('copy', $source, $e);
        }
    }

    /**
     * Creates a folder (and any missing parents).
     *
     * @throws R2Exception invalid_path, request_failed
     */
    public function createFolder(string $path): void
    {
        $dir = $this->folderPath($path);
        if (($reason = $this->source->apiFolderRefusal($dir)) !== null) {
            throw new R2Exception($reason, 'Unsafe folder name: "' . $dir . '".');
        }
        try {
            $this->filesystem->createDirectory($dir);
        } catch (FilesystemException $e) {
            throw $this->failed('create folder', $dir, $e);
        }
    }

    /**
     * Deletes a folder and everything in it; refused (nothing deleted) for
     * folders with more objects than max_rename_objects.
     *
     * @throws R2Exception invalid_path, too_large, request_failed
     */
    public function deleteFolder(string $path): void
    {
        $dir = $this->folderPath($path);
        try {
            $this->filesystem->deleteDirectory($dir);
        } catch (Throwable $e) {
            if (self::causedBy($e, TooManyObjects::class)) {
                throw new R2Exception(R2Exception::TOO_LARGE, 'Folder "' . $dir . '" has more than ' . $this->config->maxRenameObjects . ' objects.', $e);
            }
            throw $this->failed('delete folder', $dir, $e);
        }
    }

    /*
     * Direct uploads: a client (usually a browser) sends the file straight to
     * R2 with presigned URLs. The caller decides who may upload; the path
     * rules of write() apply, and Content-Type and disposition are fixed by
     * the API. The content check and the listing cache are bypassed until
     * verify() runs: call it after every direct upload.
     */

    /**
     * A presigned PUT for one file, valid $ttl seconds. The client must send
     * the returned headers unchanged, or R2 refuses the upload (403). Signed
     * locally: no request.
     *
     * @param bool $overwrite false: R2 refuses the upload (412) if the file
     *        exists when it arrives
     * @param int|null $size if given, R2 accepts exactly this many bytes;
     *        checked against the upload limit (upload_max_mb, else upload_maxsize)
     *
     * @return array{url: string, method: string, headers: array<string, string>}
     *
     * @throws R2Exception invalid_path, not_allowed, invalid_argument, too_large, request_failed
     */
    public function signedUploadUrl(string $path, int $ttl = self::DEFAULT_UPLOAD_TTL, bool $overwrite = true, ?int $size = null): array
    {
        $file = $this->writablePath($path);
        self::checkTtl($ttl);
        if ($size !== null) {
            if ($size < 0) {
                throw new R2Exception(R2Exception::INVALID_ARGUMENT, 'The size cannot be negative.');
            }
            if ($size > $this->maxUploadBytes()) {
                throw new R2Exception(R2Exception::TOO_LARGE, 'The file is larger than this source\'s upload limit.');
            }
            if ($size > R2Adapter::MAX_SINGLE_PART_BYTES) {
                throw new R2Exception(R2Exception::TOO_LARGE, 'Files over 5 GiB need a multipart upload.');
            }
        }
        try {
            $signed = $this->adapter->presignedPutUrl($file, $ttl, !$overwrite, $size);
        } catch (Throwable $e) {
            throw $this->failed('sign an upload of', $file, $e);
        }

        return ['url' => $signed['url'], 'method' => 'PUT', 'headers' => $signed['headers']];
    }

    /**
     * Starts a multipart upload (one request) and returns its upload ID.
     * Content-Type and disposition are set here, from the name.
     *
     * Every part but the last must be the same size, at least 5 MiB (R2's
     * rule; completeUpload() fails otherwise), and there are at most 10,000.
     *
     * @param bool $overwrite false: refused now if the file exists; pass the
     *        same to completeUpload(), which makes the check that counts
     *
     * @throws R2Exception invalid_path, not_allowed, exists, request_failed
     */
    public function startUpload(string $path, bool $overwrite = true): string
    {
        $file = $this->writablePath($path);
        $this->checkOverwrite($file, $overwrite);
        try {
            return $this->adapter->startMultipart($file);
        } catch (Throwable $e) {
            throw $this->failed('start an upload of', $file, $e);
        }
    }

    /**
     * A presigned PUT for one part of a multipart upload. The response's ETag
     * header is needed for completeUpload() (browsers: expose it with CORS).
     * Signed locally: no request.
     *
     * @return array{url: string, method: string, headers: array<string, string>}
     *
     * @throws R2Exception invalid_path, not_allowed, invalid_argument, request_failed
     */
    public function signedPartUrl(string $path, string $uploadId, int $part, int $ttl = self::DEFAULT_UPLOAD_TTL): array
    {
        $file = $this->writablePath($path);
        self::checkUploadId($uploadId);
        if ($part < 1 || $part > self::MAX_PART_NUMBER) {
            throw new R2Exception(R2Exception::INVALID_ARGUMENT, 'Part numbers are 1 to 10000.');
        }
        self::checkTtl($ttl);
        try {
            return ['url' => $this->adapter->presignedPartUrl($file, $uploadId, $part, $ttl), 'method' => 'PUT', 'headers' => []];
        } catch (Throwable $e) {
            throw $this->failed('sign an upload of', $file, $e);
        }
    }

    /**
     * Completes a multipart upload (one request) and empties the listing
     * cache. With $overwrite false, R2 refuses it if the file exists by now;
     * the upload is then aborted. Call verify() afterwards.
     *
     * @param list<array{partNumber: int, etag: string}> $parts every part, any order
     *
     * @throws R2Exception invalid_path, not_allowed, invalid_argument, exists, request_failed
     */
    public function completeUpload(string $path, string $uploadId, array $parts, bool $overwrite = true): void
    {
        $file = $this->writablePath($path);
        self::checkUploadId($uploadId);
        $sorted = self::checkParts($parts);
        try {
            $this->adapter->completeMultipart($file, $uploadId, $sorted, !$overwrite);
        } catch (Throwable $e) {
            $code = self::awsCode($e);
            if ($code === 'PreconditionFailed') {
                $this->abortQuietly($file, $uploadId);
                throw new R2Exception(R2Exception::EXISTS, '"' . $file . '" already exists.', $e);
            }
            if (in_array($code, self::BAD_COMPLETION, true)) {
                $this->modx->log(modX::LOG_LEVEL_ERROR, '[r2mediasource] API: could not complete the upload of "' . $file . '" in media source "'
                    . $this->name() . '" (' . $this->id() . '): R2 answered ' . $code . '.');
                throw new R2Exception(R2Exception::INVALID_ARGUMENT, 'R2 refused the parts (' . $code . ').', $e);
            }
            throw $this->failed('complete the upload of', $file, $e);
        }
    }

    /**
     * Aborts a multipart upload and frees its parts (one request). An upload
     * that is already gone is not an error.
     *
     * @throws R2Exception invalid_path, not_allowed, invalid_argument, request_failed
     */
    public function abortUpload(string $path, string $uploadId): void
    {
        $file = $this->writablePath($path);
        self::checkUploadId($uploadId);
        try {
            $this->adapter->abortMultipart($file, $uploadId);
        } catch (Throwable $e) {
            throw $this->failed('abort the upload of', $file, $e);
        }
    }

    /**
     * Checks a file uploaded directly and empties the listing cache. Images
     * get the content check on their first bytes (one ranged GET), other
     * files a HEAD. A file that fails, or is over the upload limit (upload_max_mb,
     * else upload_maxsize), is
     * deleted.
     *
     * @return bool false if there is no such file (yet)
     *
     * @throws R2Exception invalid_path, not_allowed, content_mismatch, too_large, request_failed
     */
    public function verify(string $path): bool
    {
        $file = $this->writablePath($path);
        $ext = self::extension($file);
        $bytes = ContentCheck::applies($ext) ? ContentCheck::HEAD_BYTES : 0;
        try {
            $found = $this->adapter->inspectUpload($file, $bytes);
        } catch (Throwable $e) {
            throw $this->failed('verify', $file, $e);
        }
        if ($found === false) {
            return false;
        }
        if ($found['size'] > $this->maxUploadBytes()) {
            $this->reject($file, 'larger than the upload limit');
            throw new R2Exception(R2Exception::TOO_LARGE, '"' . basename($file) . '" is larger than this source\'s upload limit; it was deleted.');
        }
        if ($bytes > 0 && !ContentCheck::matches($ext, $found['head'])) {
            $this->reject($file, 'not a valid .' . $ext . ' file');
            throw new R2Exception(R2Exception::CONTENT_MISMATCH, '"' . basename($file) . '" is not a valid .' . $ext . ' file; it was deleted.');
        }

        return true;
    }

    /**
     * The media source itself.
     *
     * @internal not part of the public API
     */
    public function mediaSource(): R2MediaSource
    {
        return $this->source;
    }

    /*
     * Helpers
     */

    private function filePath(string $path): string
    {
        $file = PathGuard::tryNormalize($path);
        if ($file === null || $file === '') {
            throw new R2Exception(R2Exception::INVALID_PATH, 'Not a valid file path.');
        }

        return $file;
    }

    private function folderPath(string $path, bool $rootAllowed = false): string
    {
        $dir = PathGuard::tryNormalize($path);
        if ($dir === null || ($dir === '' && !$rootAllowed)) {
            throw new R2Exception(R2Exception::INVALID_PATH, 'Not a valid folder path.');
        }

        return $dir;
    }

    private function existingFile(string $path): string
    {
        if (!$this->exists($path)) {
            throw new R2Exception(R2Exception::NOT_FOUND, 'No file "' . $this->filePath($path) . '".');
        }

        return $this->filePath($path);
    }

    private function writablePath(string $path): string
    {
        $reason = $this->source->apiWriteRefusal($path);
        if ($reason !== null) {
            throw new R2Exception($reason, $reason === R2Exception::NOT_ALLOWED
                ? 'Files of this type may not be written: "' . basename((string)PathGuard::tryNormalize($path)) . '".'
                : 'Not a valid file path, or a name the manager cannot show safely.');
        }

        return $this->filePath($path);
    }

    private function checkContent(string $file, string $head): void
    {
        $ext = self::extension($file);
        if (ContentCheck::applies($ext) && !ContentCheck::matches($ext, $head)) {
            throw new R2Exception(R2Exception::CONTENT_MISMATCH, '"' . basename($file) . '" is not a valid .' . $ext . ' file.');
        }
    }

    private function checkOverwrite(string $file, bool $overwrite): void
    {
        if (!$overwrite && $this->exists($file)) {
            throw new R2Exception(R2Exception::EXISTS, '"' . $file . '" already exists.');
        }
    }

    /**
     * @return array{string, string}
     */
    private function transfer(string $from, string $to, bool $overwrite): array
    {
        $source = $this->existingFile($from);
        $target = $this->writablePath($to);
        if ($source === $target) {
            throw new R2Exception(R2Exception::INVALID_ARGUMENT, 'Source and target are the same file.');
        }
        $this->checkOverwrite($target, $overwrite);

        return [$source, $target];
    }

    /**
     * @return iterable<FileAttributes|DirectoryAttributes>
     */
    private function deepListing(string $dir, int $limit): iterable
    {
        $count = 0;
        foreach ($this->adapter->listContents($dir, true) as $item) {
            if ($count++ >= $limit) {
                return;
            }
            yield $item;
        }
    }

    private function displaySafe(string $path): bool
    {
        foreach (explode('/', $path) as $segment) {
            if (!PathGuard::isDisplaySafe($segment)) {
                return false;
            }
        }

        return true;
    }

    private function failed(string $action, string $path, Throwable $e): R2Exception
    {
        if ($e instanceof R2Exception) {
            return $e;
        }
        $this->modx->log(modX::LOG_LEVEL_ERROR, '[r2mediasource] API: could not ' . $action . ' "' . $path . '" in media source "'
            . $this->name() . '" (' . $this->id() . '): ' . ErrorDescriber::describe($e));

        return new R2Exception(R2Exception::REQUEST_FAILED, 'Could not ' . $action . ' "' . $path . '".', $e);
    }

    /** The source's upload_max_mb, else the site's upload_maxsize. */
    private function maxUploadBytes(): int
    {
        return $this->source->maxUploadBytes();
    }

    /**
     * write() and upload(): refused over the source's own upload_max_mb. Without
     * one they have no limit (as in 1.1), because they also serve code that
     * writes generated files.
     */
    private function checkWriteSize(string $file, ?int $size): void
    {
        if ($size !== null && $this->source->hasOwnUploadLimit() && $size > $this->maxUploadBytes()) {
            throw new R2Exception(R2Exception::TOO_LARGE, '"' . basename($file) . '" is larger than this source\'s upload_max_mb allows.');
        }
    }

    private function reject(string $file, string $why): void
    {
        $this->modx->log(modX::LOG_LEVEL_ERROR, '[r2mediasource] API: deleted "' . $file . '" from media source "' . $this->name()
            . '" (' . $this->id() . '), uploaded directly: ' . $why . '.');
        try {
            $this->filesystem->delete($file);
        } catch (FilesystemException $e) {
            throw $this->failed('delete', $file, $e);
        }
    }

    private function abortQuietly(string $file, string $uploadId): void
    {
        try {
            $this->adapter->abortMultipart($file, $uploadId);
        } catch (Throwable) {
            // R2 aborts incomplete uploads after 7 days by default.
        }
    }

    private static function checkTtl(int $ttl): void
    {
        if ($ttl < 1 || $ttl > SourceConfig::MAX_SIGNED_URL_TTL) {
            throw new R2Exception(R2Exception::INVALID_ARGUMENT, 'The link lifetime must be 1 to 604800 seconds.');
        }
    }

    private static function checkUploadId(string $uploadId): void
    {
        if (!preg_match('/^[\x21-\x7E]{1,1024}$/', $uploadId)) {
            throw new R2Exception(R2Exception::INVALID_ARGUMENT, 'Not a valid upload ID.');
        }
    }

    /**
     * @return list<array{partNumber: int, etag: string}> sorted by part number
     */
    private static function checkParts(array $parts): array
    {
        if ($parts === [] || count($parts) > self::MAX_PART_NUMBER || !array_is_list($parts)) {
            throw new R2Exception(R2Exception::INVALID_ARGUMENT, 'Give a list of 1 to 10000 parts.');
        }
        $out = [];
        foreach ($parts as $part) {
            $n = is_array($part) ? ($part['partNumber'] ?? null) : null;
            $etag = is_array($part) ? ($part['etag'] ?? null) : null;
            if (!is_int($n) || $n < 1 || $n > self::MAX_PART_NUMBER || isset($out[$n])
                || !is_string($etag) || !preg_match('/^[\x20-\x7E]{1,256}$/', $etag)) {
                throw new R2Exception(R2Exception::INVALID_ARGUMENT, 'Each part needs a unique partNumber (1 to 10000) and its etag.');
            }
            $out[$n] = ['partNumber' => $n, 'etag' => $etag];
        }
        ksort($out);

        return array_values($out);
    }

    private static function awsCode(Throwable $e): ?string
    {
        for ($t = $e; $t !== null; $t = $t->getPrevious()) {
            if ($t instanceof AwsException) {
                return $t->getAwsErrorCode() ?? ($t->getStatusCode() === 412 ? 'PreconditionFailed' : null);
            }
        }

        return null;
    }

    private static function causedBy(Throwable $e, string $class): bool
    {
        for ($t = $e; $t !== null; $t = $t->getPrevious()) {
            if ($t instanceof $class) {
                return true;
            }
        }

        return false;
    }

    private static function extension(string $path): string
    {
        return strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }

    /**
     * "attachment" with the given file name: an ASCII fallback and the
     * RFC 6266 UTF-8 form.
     */
    private static function attachmentHeader(string $name): string
    {
        $name = trim(basename(str_replace('\\', '/', $name)));
        $name = (string)preg_replace('/[\x00-\x1F\x7F]/u', '', $name);
        if ($name === '') {
            return 'attachment';
        }
        $ascii = (string)preg_replace('/[^\x20-\x7E]|["\\\\]/u', '_', $name);

        return 'attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name);
    }
}
