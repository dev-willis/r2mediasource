<?php

namespace R2MediaSource\Api;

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
        if ($ttl < 1 || $ttl > SourceConfig::MAX_SIGNED_URL_TTL) {
            throw new R2Exception(R2Exception::INVALID_ARGUMENT, 'The link lifetime must be 1 to 604800 seconds.');
        }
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
     * @throws R2Exception invalid_path, not_allowed, content_mismatch, exists, request_failed
     */
    public function write(string $path, mixed $contents, bool $overwrite = true): void
    {
        $file = $this->writablePath($path);
        if (is_string($contents)) {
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
        try {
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
     * Uploads a local file, streamed from disk.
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
