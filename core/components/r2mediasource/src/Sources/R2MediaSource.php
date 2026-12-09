<?php

namespace R2MediaSource\Sources;

use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;
use League\Flysystem\MountManager;
use MODX\Revolution\Sources\modMediaSource;
use R2MediaSource\Client\ClientFactory;
use R2MediaSource\Client\CredentialResolver;
use R2MediaSource\Client\Credentials;
use R2MediaSource\Config\InvalidConfigException;
use R2MediaSource\Config\SourceConfig;
use R2MediaSource\Flysystem\PartiallyMoved;
use R2MediaSource\Flysystem\R2Adapter;
use R2MediaSource\Flysystem\TooManyObjects;
use R2MediaSource\Support\ErrorDescriber;
use R2MediaSource\Support\ContentCheck;
use R2MediaSource\Support\ListingCache;
use R2MediaSource\Support\PathGuard;
use R2MediaSource\Support\SigningWindow;
use Throwable;
use xPDO\xPDO;

/**
 * Cloudflare R2 media source (public buckets served from a custom domain).
 *
 * Extends modMediaSource directly rather than modS3MediaSource: the core S3
 * source makes object ACL calls that R2 does not implement, checks the bucket
 * on every initialize and issues per-file metadata requests while listing.
 *
 * Browsing, previews, viewing, downloading, uploads, editing text files,
 * folders, renaming, moving and deleting. Folders exist as "dir/" marker
 * objects and key prefixes; folder renames and moves copy every object.
 */
class R2MediaSource extends modMediaSource
{
    public const LEXICON_TOPIC = 'r2mediasource:source';
    /** Stop listing a folder after this many entries, rather than paging through it all. */
    public const MAX_LIST_ENTRIES = 5000;
    /** Shown in place of a stored secret_access_key; saving it back keeps the stored secret. */
    public const SECRET_MASK = '********';
    private const SECRET_PROPERTY = 'secret_access_key';
    /** Largest file the manager may load into memory to view or download. */
    public const MAX_READ_BYTES = 16 * 1024 * 1024;
    /** Longest side of the image core's phpThumb downloads for a TV preview. */
    public const TV_PREVIEW_SIZE = 800;
    /** Formats Cloudflare Image Transformations resizes (it never resizes SVG). */
    private const TRANSFORMABLE_EXTENSIONS = ['jpg', 'jpeg', 'jpe', 'png', 'gif', 'webp', 'avif'];

    private const TEXT_EXTENSIONS = [
        'css', 'csv', 'htm', 'html', 'ics', 'ini', 'js', 'json', 'less', 'log', 'md', 'mjs',
        'scss', 'sql', 'svg', 'tpl', 'tsv', 'txt', 'xml', 'yaml', 'yml',
    ];

    protected $visibility_files = false;
    protected $visibility_dirs = false;

    protected ?SourceConfig $config = null;
    protected ?Credentials $credentials = null;
    /** @var callable|null */
    private $httpHandler = null;
    /** @var callable|null used by instances without their own handler (tests only) */
    private static $defaultHttpHandler = null;

    /**
     * Validates the configuration and prepares the filesystem. Makes no
     * network request and builds no S3 client: the front end calls this for
     * every image/file TV it outputs, and only needs URLs.
     *
     * @return bool
     */
    public function initialize()
    {
        parent::initialize();
        $this->xpdo->lexicon->load(self::LEXICON_TOPIC);
        $properties = $this->getPropertyList();

        try {
            $this->config = SourceConfig::fromProperties($properties);
        } catch (InvalidConfigException $e) {
            foreach ($e->errors as $field => $lexiconKey) {
                $this->addError($field, $this->xpdo->lexicon($lexiconKey));
            }
            $this->logOnce('misconfigured', 'is misconfigured: ' . implode(', ', array_keys($e->errors)));

            return false;
        }

        // The source's own token: both fields or neither, never half of one.
        $sourceToken = [
            'access_key_id' => trim((string)($properties['access_key_id'] ?? '')),
            self::SECRET_PROPERTY => trim($this->storedSecret()),
        ];
        $empty = array_keys(array_filter($sourceToken, static fn (string $v) => $v === ''));
        if (count($empty) === 1) {
            $this->addError($empty[0], $this->xpdo->lexicon('r2mediasource.err_token_incomplete'));
            $this->logOnce('token', 'has only one of access_key_id and secret_access_key');

            return false;
        }

        $xpdo = $this->xpdo;
        $this->credentials = (new CredentialResolver($this->configFilePath()))
            ->resolve((int)$this->get('id'), static fn (string $key) => $xpdo->getOption($key, null, ''), $sourceToken);
        if ($this->credentials === null) {
            // URLs still work (config is set); only bucket access is impossible.
            $this->addError('credentials', $this->xpdo->lexicon('r2mediasource.err_credentials'));
            $this->logOnce('credentials', 'has no usable R2 API token (config file, source properties, environment or r2mediasource settings)');

            return false;
        }

        $config = $this->config;
        $credentials = $this->credentials;
        $handler = $this->httpHandler ?? self::$defaultHttpHandler;
        $this->loadFlySystem(new R2Adapter(
            static fn () => ClientFactory::get($config, $credentials, $handler),
            $config->bucket,
            $config->prefix,
            attachmentExtensions: $config->attachmentExtensions,
            maxObjects: $config->maxRenameObjects,
            listingCache: new ListingCache($this->xpdo, $config->endpoint() . "\0" . $config->bucket, $config->listingCacheTtl),
            multipartThreshold: $config->multipartThresholdBytes,
        ));

        return true;
    }

    /**
     * Replaces the HTTP layer of the S3 client. For tests; call before initialize().
     */
    public function setHttpHandler(?callable $handler): void
    {
        $this->httpHandler = $handler;
    }

    /**
     * Replaces the HTTP layer for every instance that has no handler of its
     * own, including ones core loads by ID, such as the destination of a
     * move to another media source. For tests; never set in production.
     */
    public static function setDefaultHttpHandler(?callable $handler): void
    {
        self::$defaultHttpHandler = $handler;
    }

    /**
     * As core's, but a stored secret_access_key is replaced with SECRET_MASK.
     * Core sends these to the browser (the media source edit page) and builds
     * getPropertyList() from them; this class reads the secret through
     * storedSecret() instead.
     *
     * @param bool $parsed
     * @return array
     */
    public function getProperties($parsed = false)
    {
        $properties = parent::getProperties($parsed);
        if (isset($properties[self::SECRET_PROPERTY]) && is_array($properties[self::SECRET_PROPERTY])) {
            $properties[self::SECRET_PROPERTY]['value'] = $this->storedSecret() !== '' ? self::SECRET_MASK : '';
        }

        return $properties;
    }

    /**
     * As core's, but SECRET_MASK coming back from the edit page keeps the
     * stored secret instead of replacing it. A new value replaces it; an empty
     * one removes it.
     *
     * @param array|string $properties
     * @param bool $merge
     * @return bool
     */
    public function setProperties($properties, $merge = false)
    {
        $stored = $this->storedSecret();
        $set = parent::setProperties($properties, $merge);
        $current = $this->get('properties');
        if (is_array($current) && ($current[self::SECRET_PROPERTY]['value'] ?? null) === self::SECRET_MASK) {
            if ($stored !== '') {
                $current[self::SECRET_PROPERTY]['value'] = $stored;
            } else {
                unset($current[self::SECRET_PROPERTY]);
            }
            $this->set('properties', $current);
        }

        return $set;
    }

    /**
     * As core's, but secret_access_key is emptied unless raw values are asked
     * for. Core sends toArray() to the browser in the media source list (any
     * user with source_view) and copies it when duplicating a source, which
     * therefore never carries the secret. Raw values (xPDO's object cache)
     * are left alone.
     */
    public function toArray($keyPrefix = '', $rawValues = false, $excludeLazy = false, $includeRelated = false)
    {
        $array = parent::toArray($keyPrefix, $rawValues, $excludeLazy, $includeRelated);
        $key = $keyPrefix . 'properties';
        if (!$rawValues && isset($array[$key][self::SECRET_PROPERTY]) && is_array($array[$key][self::SECRET_PROPERTY])) {
            $array[$key][self::SECRET_PROPERTY]['value'] = '';
        }

        return $array;
    }

    /**
     * The stored secret_access_key, unparsed; '' if there is none.
     */
    private function storedSecret(): string
    {
        $properties = $this->get('properties');
        $value = is_array($properties) ? ($properties[self::SECRET_PROPERTY]['value'] ?? '') : '';

        return is_string($value) && $value !== self::SECRET_MASK ? $value : '';
    }

    public function getConfig(): ?SourceConfig
    {
        return $this->config;
    }

    /**
     * @return string
     */
    public function getTypeName()
    {
        $this->xpdo->lexicon->load(self::LEXICON_TOPIC);

        return $this->xpdo->lexicon('r2mediasource.source_type');
    }

    /**
     * @return string
     */
    public function getTypeDescription()
    {
        $this->xpdo->lexicon->load(self::LEXICON_TOPIC);

        return $this->xpdo->lexicon('r2mediasource.source_type_desc');
    }

    /*
     * URLs
     */

    /**
     * Public URL of the media source root (public URL + prefix).
     *
     * @param string $object
     * @return string
     */
    public function getBaseUrl($object = '')
    {
        if (!$this->config || $this->config->private) {
            return '';
        }

        return $this->config->publicUrl . PathGuard::encodeForUrl($this->config->prefix);
    }

    /**
     * Public URL of an object, with each path segment percent-encoded.
     *
     * Private sources: a presigned URL during manager requests, false
     * anywhere else, so code that calls this on the front end cannot hand
     * out links to private files by accident. Code that means to uses the
     * PHP API.
     *
     * @param string $object path relative to the media source root
     * @return string|false
     */
    public function getObjectUrl($object = '')
    {
        $path = $this->config ? PathGuard::tryNormalize((string)$object) : null;
        if ($path === null || $path === '') {
            return false;
        }
        if ($this->config->private) {
            return $this->isManagerRequest() ? ($this->managerSignedUrl($path) ?: false) : false;
        }

        return $this->getBaseUrl() . PathGuard::encodeForUrl($path);
    }

    /**
     * A presigned GET URL for the manager, the same for every request in a
     * signing window so browsers can cache it; '' if it cannot be built.
     */
    private function managerSignedUrl(string $path): string
    {
        if (!$this->config || !$this->filesystem) {
            return '';
        }
        $ttl = $this->config->signedUrlTtl;
        $window = SigningWindow::for(time(), $ttl);
        try {
            return $this->r2()->presignedGetUrl($path, $window['start'], $ttl, [
                'ResponseCacheControl' => 'private, max-age=' . $window['maxAge'],
            ]);
        } catch (Throwable $e) {
            $this->xpdo->log(xPDO::LOG_LEVEL_ERROR, $this->logPrefix() . 'could not sign a URL for "' . $path . '": ' . ErrorDescriber::describe($e));

            return '';
        }
    }

    private function isManagerRequest(): bool
    {
        return $this->xpdo->context !== null && $this->xpdo->context->get('key') === 'mgr';
    }

    /**
     * URL of an image for display in the manager at about $width x $height:
     * resized by Cloudflare Image Transformations when image_transform is on
     * and the format can be resized, otherwise the public URL of the original.
     *
     * Private sources: a presigned URL of the original, or '' (no preview)
     * when $size is known and above private_thumb_max_mb.
     */
    public function imageUrl(string $path, int $width, int $height, ?int $size = null): string
    {
        $normalized = $this->config ? PathGuard::tryNormalize($path) : null;
        if ($normalized === null || $normalized === '') {
            return '';
        }
        if ($this->config->private) {
            if ($size !== null && $size > $this->config->privateThumbMaxBytes) {
                return '';
            }

            return (string)$this->getObjectUrl($normalized);
        }
        if ($this->config->imageTransform && in_array(self::extension($normalized), self::TRANSFORMABLE_EXTENSIONS, true)) {
            return $this->config->transformUrl($normalized, $width, $height);
        }

        return (string)$this->getObjectUrl($normalized);
    }

    /**
     * Front-end output of image/file TVs. Values that are not a valid object
     * path give an empty string rather than being passed through.
     *
     * @param string $value
     * @return string
     */
    public function prepareOutputUrl($value)
    {
        $value = trim((string)$value);
        if ($value === '' || preg_match('#^https?://#i', $value)) {
            return $value;
        }
        if ($this->config?->private) {
            // Private files are not published by templates (1.1 decision);
            // the r2Url snippet or the PHP API can, when that is intended.
            $this->logOnce('private-output', 'is private: TV output is empty. Use the r2Url snippet or the PHP API to link to private files.', xPDO::LOG_LEVEL_WARN);

            return '';
        }

        return $this->getObjectUrl($value) ?: '';
    }

    /**
     * @param string $src
     * @return string
     */
    public function prepareSrcForThumb($src)
    {
        $src = (string)$src;
        // Core's System/PhpThumb fetches an SVG from this URL and echoes it
        // from the manager's own domain, where script in it would run. No
        // preview for SVGs (the TV still stores and outputs them normally).
        if (in_array(self::extension((string)parse_url($src, PHP_URL_PATH)), ['svg', 'svgz'], true)) {
            return '';
        }
        if (preg_match('#^https?://#i', $src)) {
            return $src;
        }

        return $this->imageUrl($src, self::TV_PREVIEW_SIZE, self::TV_PREVIEW_SIZE);
    }

    /**
     * Static elements cannot be stored in R2: there is no local base path.
     *
     * @param string $object
     * @return string
     */
    public function getBasePath($object = '')
    {
        return '';
    }

    /**
     * The base class reads basePath/baseUrl properties that R2 sources do not
     * have; describe the R2 layout instead.
     *
     * @param string $path
     * @return array
     */
    public function getBases($path = '')
    {
        $relative = PathGuard::tryNormalize((string)$path) ?? '';
        $url = $this->getBaseUrl();

        return [
            'path' => '',
            'pathIsRelative' => false,
            'pathAbsolute' => '',
            'pathAbsoluteWithPath' => $relative,
            'pathRelative' => $relative,
            'url' => $url,
            'urlIsRelative' => false,
            'urlAbsolute' => $url,
            'urlAbsoluteWithPath' => $url . PathGuard::encodeForUrl($relative),
            'urlRelative' => $relative,
        ];
    }

    /*
     * Browsing
     */

    /**
     * Folder tree: folders and files directly in $path. One ListObjectsV2
     * request per 1000 entries, no per-file requests.
     *
     * @param string $path
     * @return array
     */
    public function getContainerList($path)
    {
        $properties = $this->getPropertyListWithDefaults();
        $dir = $this->requestPath($path);
        if ($dir === null) {
            return [];
        }

        $listDirs = $this->hasPermission('directory_list');
        $listFiles = $this->hasPermission('file_list') && !$properties['hideFiles'];
        $listing = $this->listDirectory($dir, $properties, $listDirs, $listFiles);
        if ($listing === null) {
            return [];
        }
        [$dirs, $files] = $listing;

        $imageExtensions = $this->imageExtensions($properties);
        $previewWidth = (int)$this->ctx->getOption('filemanager_image_width', 400);
        $previewHeight = (int)$this->ctx->getOption('filemanager_image_height', 300);
        $dirMenu = ['items' => $this->getListDirContextMenu()];
        $dirClasses = implode(' ', $this->getExtJSDirClasses());

        $nodes = [];
        foreach ($dirs as $d) {
            $name = basename($d->path());
            $nodes[] = [
                'id' => rawurlencode($d->path() . '/'),
                'sid' => $this->get('id'),
                // Tree node text is rendered as HTML.
                'text' => self::html($name),
                'cls' => $dirClasses,
                'iconCls' => 'icon icon-folder',
                'type' => 'dir',
                'leaf' => false,
                'path' => $d->path(),
                'pathRelative' => $d->path(),
                'menu' => $dirMenu,
            ];
        }

        foreach ($files as $f) {
            $file = $f->path();
            $name = basename($file);
            $ext = self::extension($file);
            $url = (string)$this->getObjectUrl($file);
            // Private: url/urlAbsolute are the plain path, so nothing saves
            // an expiring link; urlExternal ("open") gets the signed URL.
            $stored = $this->config->private ? $file : $url;
            $node = [
                'id' => rawurlencode($file),
                'sid' => $this->get('id'),
                'text' => self::html($name),
                'cls' => '',
                'iconCls' => 'icon icon-file icon-' . $ext,
                'type' => 'file',
                'leaf' => true,
                'page' => null,
                'path' => $file,
                'pathRelative' => $file,
                'directory' => '',
                'url' => $stored,
                'urlExternal' => $url,
                'urlAbsolute' => $stored,
                'file' => rawurlencode($file),
            ];
            $node['menu'] = ['items' => $this->getListFileContextMenu($file, false, $node)];
            if (!$properties['hideTooltips']) {
                $node['qtip'] = in_array($ext, $imageExtensions, true)
                    ? self::tooltipImage($this->imageUrl($file, $previewWidth, $previewHeight, $f->fileSize()), $previewWidth, $previewHeight, $name)
                    : '';
            }
            $nodes[] = $node;
        }

        return $nodes;
    }

    /**
     * File browser grid: files directly in $path, with size and date taken
     * from the listing itself.
     *
     * @param string $path
     * @return array
     */
    public function getObjectsInContainer($path)
    {
        $properties = $this->getPropertyListWithDefaults();
        $dir = $this->requestPath($path);
        if ($dir === null) {
            return [];
        }

        $listFiles = $this->hasPermission('file_list') && !$properties['hideFiles'];
        $listing = $this->listDirectory($dir, $properties, false, $listFiles);
        if ($listing === null) {
            return [];
        }

        $imageExtensions = $this->imageExtensions($properties);
        $width = (int)$this->ctx->getOption('filemanager_image_width', 800);
        $height = (int)$this->ctx->getOption('filemanager_image_height', 600);
        $thumbWidth = (int)$this->ctx->getOption('filemanager_thumb_width', 100);
        $thumbHeight = (int)$this->ctx->getOption('filemanager_thumb_height', 80);
        $baseUrl = $this->getBaseUrl();

        $rows = [];
        foreach ($listing[1] as $f) {
            $file = $f->path();
            $ext = self::extension($file);
            $url = (string)$this->getObjectUrl($file);
            $size = $f->fileSize();
            $thumb = in_array($ext, $imageExtensions, true) ? $this->imageUrl($file, $thumbWidth, $thumbHeight, $size) : '';
            // Private images over private_thumb_max_mb get the file icon.
            $isImage = $thumb !== '';
            $rows[] = [
                'id' => $file,
                'sid' => $this->get('id'),
                // The browser templates HTML-encode these themselves.
                'name' => basename($file),
                'cls' => 'icon-' . $ext,
                'preview' => $isImage ? 1 : 0,
                'image' => $isImage ? $this->imageUrl($file, $width, $height, $size) : '',
                'image_width' => $width,
                'image_height' => $height,
                'thumb' => $thumb,
                'thumb_width' => $thumbWidth,
                'thumb_height' => $thumbHeight,
                'url' => $file,
                'relativeUrl' => $file,
                // Editors insert this: never an expiring link (private: the path).
                'fullRelativeUrl' => $this->config->private ? $file : $baseUrl . PathGuard::encodeForUrl($file),
                'ext' => $ext,
                'pathname' => $file,
                'pathRelative' => rawurlencode($file),
                'lastmod' => $f->lastModified() ?? 0,
                'disabled' => false,
                'leaf' => true,
                'page' => null,
                'size' => $size ?? 0,
                'menu' => $this->getListFileContextMenu($file, false, ['urlExternal' => $url]),
            ];
        }

        return $rows;
    }

    /**
     * Size, date and type of one object: a single HEAD request.
     *
     * @param string $path
     * @return array|false
     */
    public function getMetaData($path)
    {
        $file = $this->requestPath($path);
        if ($file === null || $file === '' || !$this->filesystem) {
            return false;
        }
        try {
            return [
                'path' => $file,
                'timestamp' => $this->filesystem->lastModified($file),
                'size' => $this->filesystem->fileSize($file),
                'mimetype' => $this->filesystem->mimeType($file),
                'type' => 'file',
            ];
        } catch (FilesystemException $e) {
            $this->logFailure('read metadata of', $file, $e);

            return false;
        }
    }

    /**
     * Used by the manager to view and to download a file. Refuses files over
     * MAX_READ_BYTES, as the whole file is held in memory.
     *
     * @param string $path
     * @return array
     */
    public function getObjectContents($path)
    {
        $file = $this->requestPath($path);
        if ($file === null || $file === '' || !$this->filesystem) {
            $this->addError('file', $this->xpdo->lexicon('file_err_nf'));

            return [];
        }

        try {
            // One HEAD answers existence, size, date and type.
            if (!$this->filesystem->fileExists($file)) {
                $this->addError('file', $this->xpdo->lexicon('file_err_nf'));

                return [];
            }
            $size = $this->filesystem->fileSize($file);
            if ($size > self::MAX_READ_BYTES) {
                $this->addError('file', $this->xpdo->lexicon('r2mediasource.err_too_large', [
                    'max' => (int)(self::MAX_READ_BYTES / 1048576),
                ]));

                return [];
            }
            $lastModified = $this->filesystem->lastModified($file);
            $mime = $this->filesystem->mimeType($file);
            $content = $this->filesystem->read($file);
        } catch (FilesystemException $e) {
            $this->addError('file', $this->xpdo->lexicon('r2mediasource.err_request'));
            $this->logFailure('read', $file, $e);

            return [];
        }

        $properties = $this->getPropertyListWithDefaults();

        return [
            'name' => $file,
            'basename' => basename($file),
            'path' => $file,
            'size' => $size,
            'last_accessed' => $lastModified,
            'last_modified' => $lastModified,
            'content' => $content,
            'mime' => $mime,
            'image' => in_array(self::extension($file), $this->imageExtensions($properties), true),
        ];
    }

    /**
     * @param string $path
     * @return bool
     */
    public function getVisibility($path)
    {
        return false;
    }

    /*
     * Context menus: as core's, without visibility (R2 has no per-object
     * ACLs) and unpacking (local file sources only).
     */

    /**
     * @return array
     */
    protected function getListDirContextMenu()
    {
        $canSave = $this->checkPolicy('save');
        $canCreate = $this->checkPolicy('create');
        $menu = [['text' => $this->xpdo->lexicon('directory_refresh'), 'handler' => 'this.refreshActiveNode']];
        if ($canCreate && $this->hasPermission('directory_create')) {
            $menu[] = ['text' => $this->xpdo->lexicon('file_folder_create_here'), 'handler' => 'this.createDirectory'];
        }
        if ($canSave && $this->hasPermission('directory_update')) {
            $menu[] = ['text' => $this->xpdo->lexicon('file_folder_rename'), 'handler' => 'this.renameDirectory'];
        }
        $menu[] = ['text' => $this->xpdo->lexicon('file_folder_copy_path'), 'handler' => 'this.copyRelativePath'];
        if ($this->checkPolicy('remove') && $this->hasPermission('directory_remove')) {
            $menu[] = '-';
            $menu[] = ['text' => $this->xpdo->lexicon('file_folder_remove'), 'handler' => 'this.removeDirectory'];
        }
        if ($canCreate && $this->hasPermission('file_upload')) {
            $menu[] = '-';
            $menu[] = ['text' => $this->xpdo->lexicon('upload_files'), 'handler' => 'this.uploadFiles'];
        }
        if ($canCreate && $this->hasPermission('file_create')) {
            $menu[] = ['text' => $this->xpdo->lexicon('file_create'), 'handler' => 'this.createFile'];
            $menu[] = ['text' => $this->xpdo->lexicon('quick_create_file'), 'handler' => 'this.quickCreateFile'];
        }

        return $menu;
    }

    /**
     * @param string $path
     * @param bool $editable
     * @param array $data
     * @return array
     */
    protected function getListFileContextMenu($path, $editable = true, $data = [])
    {
        $menu = [];
        if ($this->checkPolicy('save') && $this->hasPermission('file_update')) {
            if (in_array(self::extension((string)$path), self::TEXT_EXTENSIONS, true)) {
                $menu[] = ['text' => $this->xpdo->lexicon('file_edit'), 'handler' => 'this.editFile'];
                $menu[] = ['text' => $this->xpdo->lexicon('quick_update_file'), 'handler' => 'this.quickUpdateFile'];
            }
            $menu[] = ['text' => $this->xpdo->lexicon('file_rename'), 'handler' => 'this.renameFile'];
        }
        if ($this->hasPermission('file_view')) {
            $menu[] = ['text' => $this->xpdo->lexicon('file_copy_path'), 'handler' => 'this.copyRelativePath'];
            if (!empty($data['urlExternal'])) {
                $menu[] = ['text' => $this->xpdo->lexicon('file_open'), 'handler' => 'this.openFile'];
            }
            if ($this->checkPolicy('view')) {
                $menu[] = ['text' => $this->xpdo->lexicon('file_download'), 'handler' => 'this.downloadFile'];
            }
        }
        if ($this->checkPolicy('remove') && $this->hasPermission('file_remove')) {
            $menu[] = '-';
            $menu[] = ['text' => $this->xpdo->lexicon('file_remove'), 'handler' => 'this.removeFile'];
        }

        return $menu;
    }

    /*
     * Writes. Core processors check the user's permission and the source
     * policy before calling these; here every path and new name is checked,
     * and R2's lack of real folders is handled.
     */

    /**
     * @param string $name new folder name; may contain "/" to create nested folders
     * @param string $parentContainer
     * @return bool
     */
    public function createContainer($name, $parentContainer)
    {
        $parent = $this->requestPath($parentContainer);
        $path = $parent === null ? null : $this->newPath($parent, (string)$name, true);
        if ($path === null || !$this->filesystem) {
            return false;
        }

        try {
            if ($this->r2()->directoryExists($path)) {
                $this->addError('name', $this->xpdo->lexicon('file_folder_err_ae'));

                return false;
            }
            $this->filesystem->createDirectory($path);
        } catch (FilesystemException $e) {
            return $this->writeFailed('name', 'create folder', $path, $e);
        }

        $this->xpdo->invokeEvent('OnFileManagerDirCreate', ['directory' => $path, 'source' => $this]);
        $this->xpdo->logManagerAction('directory_create', '', "{$this->get('name')}: {$path}");

        return true;
    }

    /**
     * Deletes a folder and everything in it (refused above max_rename_objects).
     *
     * @param string $path
     * @return bool
     */
    public function removeContainer($path)
    {
        $dir = $this->requestPath($path);
        if ($dir === '') {
            $this->addError('path', $this->xpdo->lexicon('file_folder_err_invalid'));
        }
        if ($dir === null || $dir === '' || !$this->filesystem) {
            return false;
        }

        try {
            $this->filesystem->deleteDirectory($dir);
        } catch (FilesystemException $e) {
            return $this->writeFailed('path', 'delete folder', $dir, $e);
        }

        $this->xpdo->invokeEvent('OnFileManagerDirRemove', ['directory' => $dir, 'source' => $this]);
        $this->xpdo->logManagerAction('directory_remove', '', "{$this->get('name')}: {$dir}");

        return true;
    }

    /**
     * Renames a folder: every object in it is copied, then the originals are
     * deleted (refused above max_rename_objects).
     *
     * @param string $oldPath
     * @param string $newName
     * @return bool
     */
    public function renameContainer($oldPath, $newName)
    {
        $old = $this->requestPath($oldPath);
        if ($old === '') {
            $this->addError('path', $this->xpdo->lexicon('file_folder_err_invalid'));
        }
        $new = $old === null || $old === '' ? null : $this->newPath(self::parentOf($old), (string)$newName);
        if ($new === null || !$this->filesystem) {
            return false;
        }
        if ($new === $old) {
            return true;
        }

        try {
            if ($this->r2()->directoryExists($new)) {
                $this->addError('name', $this->xpdo->lexicon('file_folder_err_ae'));

                return false;
            }
            $this->r2()->moveDirectory($old, $new);
        } catch (FilesystemException $e) {
            return $this->writeFailed('name', 'rename folder', $old, $e);
        }

        $this->xpdo->invokeEvent('OnFileManagerDirRename', ['directory' => $new, 'source' => $this]);
        $this->xpdo->logManagerAction('directory_rename', '', "{$this->get('name')}: {$old} -> {$new}");

        return true;
    }

    /**
     * @param string $path folder
     * @param string $name
     * @param string $content
     * @return bool|string the new file's path, URL-encoded
     */
    public function createObject($path, $name, $content)
    {
        $dir = $this->requestPath($path);
        $file = $dir === null ? null : $this->newPath($dir, (string)$name);
        if ($file === null || !$this->checkFileType($file) || !$this->filesystem
            || !$this->contentMatches($file, substr((string)$content, 0, ContentCheck::HEAD_BYTES), 'name')) {
            return false;
        }

        try {
            if ($this->checkFileExists() && $this->filesystem->fileExists($file)) {
                $this->addError('name', sprintf($this->xpdo->lexicon('file_err_ae'), self::html(basename($file))));

                return false;
            }
            $this->filesystem->write($file, (string)$content);
        } catch (FilesystemException $e) {
            return $this->writeFailed('name', 'create', $file, $e);
        }

        $this->xpdo->invokeEvent('OnFileManagerFileCreate', ['path' => $file, 'source' => $this]);
        $this->xpdo->logManagerAction('file_create', '', "{$this->get('name')}: {$file}");

        return rawurlencode($file);
    }

    /**
     * @param string $path
     * @param string $content
     * @return bool|string the file's path, URL-encoded
     */
    public function updateObject($path, $content)
    {
        $file = $this->requestPath($path);
        if ($file === '') {
            $this->addError('file', $this->xpdo->lexicon('file_err_nf'));
        }
        if ($file === null || $file === '' || !$this->checkFileType($file) || !$this->filesystem
            || !$this->contentMatches($file, substr((string)$content, 0, ContentCheck::HEAD_BYTES), 'file')) {
            return false;
        }

        try {
            if (!$this->filesystem->fileExists($file)) {
                $this->addError('file', $this->xpdo->lexicon('file_err_nf'));

                return false;
            }
            $this->filesystem->write($file, (string)$content);
        } catch (FilesystemException $e) {
            return $this->writeFailed('file', 'update', $file, $e);
        }

        $this->xpdo->invokeEvent('OnFileManagerFileUpdate', ['path' => $file, 'source' => $this]);
        $this->xpdo->logManagerAction('file_update', '', "{$this->get('name')}: {$file}");

        return rawurlencode($file);
    }

    /**
     * @param string $path
     * @return bool
     */
    public function removeObject($path)
    {
        $file = $this->requestPath($path);
        if ($file === '') {
            $this->addError('file', $this->xpdo->lexicon('file_err_nf'));
        }
        if ($file === null || $file === '' || !$this->checkFileType($file) || !$this->filesystem) {
            return false;
        }

        try {
            if (!$this->filesystem->fileExists($file)) {
                $this->addError('file', $this->xpdo->lexicon('file_err_nf'));

                return false;
            }
            $this->filesystem->delete($file);
        } catch (FilesystemException $e) {
            return $this->writeFailed('file', 'delete', $file, $e);
        }

        $this->xpdo->invokeEvent('OnFileManagerFileRemove', ['directory' => $file, 'source' => $this]);
        $this->xpdo->logManagerAction('file_remove', '', "{$this->get('name')}: {$file}");

        return true;
    }

    /**
     * @param string $oldPath
     * @param string $newName
     * @return bool
     */
    public function renameObject($oldPath, $newName)
    {
        $old = $this->requestPath($oldPath);
        if ($old === '') {
            $this->addError('name', $this->xpdo->lexicon('file_err_nf'));
        }
        $new = $old === null || $old === '' ? null : $this->newPath(self::parentOf($old), (string)$newName);
        if ($new === null || !$this->checkFileType($new) || !$this->filesystem) {
            return false;
        }
        if ($new === $old) {
            return true;
        }

        return $this->moveFileWithin($old, $new, 'name', 'OnFileManagerFileRename', 'file_rename');
    }

    /**
     * Drag and drop in the tree. $to is the folder dropped on ("append"), or
     * the item dropped next to ("above"/"below"), whose folder is used.
     * Folders can only be moved within this media source; files can also be
     * moved to another one.
     *
     * @param string $from
     * @param string $to
     * @param string $point
     * @param int $to_source
     * @return bool
     */
    public function moveObject($from, $to, $point = 'append', $to_source = 0)
    {
        $isDir = str_ends_with((string)$from, '/');
        $source = $this->requestPath($from);
        $target = $this->requestPath($to);
        if ($source === '') {
            $this->addError('from', $this->xpdo->lexicon('file_folder_err_ns'));
        }
        if ($source === null || $source === '' || $target === null || !$this->filesystem) {
            return false;
        }
        $destDir = $point === 'append' ? $target : self::parentOf($target);
        $dest = $this->newPath($destDir, basename($source));
        if ($dest === null) {
            return false;
        }

        $toSourceId = (int)$to_source;
        if ($toSourceId && $toSourceId !== (int)$this->get('id')) {
            if ($isDir) {
                $this->addError('source', $this->xpdo->lexicon('no_move_folder'));

                return false;
            }

            return $this->moveToSource($source, $dest, $toSourceId);
        }
        if ($dest === $source) {
            return true;
        }

        if (!$isDir) {
            return $this->moveFileWithin($source, $dest, 'from', 'OnFileManagerMoveObject', null);
        }
        if (str_starts_with($dest . '/', $source . '/')) {
            $this->addError('from', $this->xpdo->lexicon('r2mediasource.err_into_itself'));

            return false;
        }
        try {
            if ($this->r2()->directoryExists($dest)) {
                $this->addError('from', $this->xpdo->lexicon('file_folder_err_ae'));

                return false;
            }
            $this->r2()->moveDirectory($source, $dest);
        } catch (FilesystemException $e) {
            return $this->writeFailed('from', 'move folder', $source, $e);
        }
        $this->xpdo->invokeEvent('OnFileManagerMoveObject', ['from' => $source . '/', 'to' => $dest . '/', 'source' => $this, 'toSource' => false]);
        $this->xpdo->logManagerAction('directory_rename', '', "{$this->get('name')}: {$source} -> {$dest}");

        return true;
    }

    /**
     * Uploads $_FILES-style entries, streaming each file from disk.
     *
     * @param string $container
     * @param array $objects
     * @return bool
     */
    public function uploadObjectsToContainer($container, array $objects = [])
    {
        $dir = $this->requestPath($container);
        if ($dir === null || !$this->filesystem) {
            return false;
        }

        $maxFileSize = $this->maxUploadBytes();
        $uploaded = [];
        foreach ($objects as $key => $file) {
            $this->xpdo->invokeEvent('OnFileManagerBeforeUpload', [
                'files' => &$objects,
                'file' => &$file,
                'directory' => $dir,
                'source' => $this,
            ]);
            if (!is_array($file) || ($file['error'] ?? 1) != 0 || empty($file['name']) || !is_string($file['tmp_name'] ?? null)) {
                continue;
            }
            // Only files PHP received in this request (any file on the server
            // could otherwise be published by passing its path).
            if (PHP_SAPI !== 'cli' && !is_uploaded_file($file['tmp_name'])) {
                $this->addError('path', $this->xpdo->lexicon('file_err_upload'));
                continue;
            }

            $name = (string)$file['name'];
            if ((bool)$this->xpdo->getOption('upload_translit')) {
                $pattern = $this->xpdo->getOption('upload_translit_restrict_chars_pattern');
                $filtered = $this->xpdo->filterPathSegment($name, $pattern
                    ? ['friendly_alias_restrict_chars' => 'pattern', 'friendly_alias_restrict_chars_pattern' => $pattern]
                    : []);
                if ($filtered !== $name) {
                    $name = $filtered;
                    $file['name'] = $filtered;
                    $this->xpdo->invokeEvent('OnFileManagerFileRename', ['path' => ltrim($dir . '/' . $name, '/'), 'source' => $this]);
                }
            }
            $path = $this->newPath($dir, $name);
            if ($path === null || !$this->checkFileType($path)) {
                continue;
            }
            $size = (int)@filesize($file['tmp_name']);
            if ($size > $maxFileSize) {
                $this->addError('path', $this->xpdo->lexicon('file_err_too_large', ['size' => $size, 'allowed' => $maxFileSize]));
                continue;
            }
            if (!$this->contentMatches($path, (string)@file_get_contents($file['tmp_name'], false, null, 0, ContentCheck::HEAD_BYTES), 'path')) {
                continue;
            }

            $stream = null;
            try {
                if ($this->checkFileExists() && $this->filesystem->fileExists($path)) {
                    $this->addError('path', sprintf($this->xpdo->lexicon('file_err_ae'), self::html(basename($path))));
                    continue;
                }
                $stream = @fopen($file['tmp_name'], 'rb');
                if (!is_resource($stream)) {
                    $this->addError('path', $this->xpdo->lexicon('file_err_upload'));
                    continue;
                }
                $this->filesystem->writeStream($path, $stream);
            } catch (FilesystemException $e) {
                $this->writeFailed('path', 'upload', $path, $e);
                continue;
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
            $objects[$key] = $file;
            $uploaded[] = $path;
        }

        $this->xpdo->invokeEvent('OnFileManagerUpload', ['files' => &$objects, 'directory' => $dir, 'source' => $this]);
        if ($uploaded) {
            $this->xpdo->logManagerAction('file_upload', '', "{$this->get('name')}: " . ($dir === '' ? '/' : $dir));
        }

        return !$this->hasErrors();
    }

    /**
     * R2 has no per-object ACLs; bucket access decides.
     */
    public function setVisibility($path, $visibility)
    {
        $this->addError('path', $this->xpdo->lexicon('r2mediasource.err_visibility'));

        return false;
    }

    /**
     * Extension check for every name that is created or changed: the
     * allowedFileTypes property, or else the upload_files system setting;
     * skipExtensions are refused too, as they would be hidden.
     *
     * @param string $filename
     * @return bool
     */
    protected function checkFileType($filename)
    {
        $properties = $this->getPropertyListWithDefaults();
        $allowed = self::extensionList($properties['allowedFileTypes'] ?? '')
            ?: self::extensionList($this->xpdo->getOption('upload_files', null, ''));
        $ext = strtolower(pathinfo((string)$filename, PATHINFO_EXTENSION));
        if (($allowed && !in_array($ext, $allowed, true)) || in_array($ext, self::extensionList($properties['skipExtensions'] ?? ''), true)) {
            $this->addError('path', $this->xpdo->lexicon('file_err_ext_not_allowed', ['ext' => self::html($ext)]));

            return false;
        }

        return true;
    }

    /*
     * Helpers used by the base class
     */

    /**
     * Images are previewed from their public URL; reading their dimensions
     * would mean downloading each one.
     */
    protected function getImageDimensions($path, $ext)
    {
        return false;
    }

    protected function buildManagerImagePreview($path, $ext, $width, $height, $bases, $properties = [])
    {
        return ['src' => $this->imageUrl((string)$path, (int)$width, (int)$height), 'width' => $width, 'height' => $height];
    }

    /**
     * By extension: the base class asks the filesystem for the MIME type,
     * which on R2 is a request per file.
     */
    protected function isFileBinary($file)
    {
        return !in_array(self::extension((string)$file), self::TEXT_EXTENSIONS, true);
    }

    protected function isFileImage($file, $image_extensions = [])
    {
        $extensions = array_map(static fn ($e) => strtolower(trim($e)), (array)$image_extensions);

        return in_array(self::extension((string)$file), $extensions, true);
    }

    /*
     * Internals
     */

    /**
     * Lists one folder, filtered and capped. Stops requesting further pages
     * once MAX_LIST_ENTRIES is reached. Uses the listing cache.
     *
     * @return array{0: list<DirectoryAttributes>, 1: list<FileAttributes>}|null null on failure (error added)
     */
    private function listDirectory(string $dir, array $properties, bool $wantDirs, bool $wantFiles): ?array
    {
        if ((!$wantDirs && !$wantFiles) || !$this->filesystem) {
            return $this->filesystem ? [[], []] : null;
        }

        $skipNames = array_flip(array_filter(array_map('trim', explode(',', (string)($properties['skipFiles'] ?? '')))));
        $allowed = self::extensionList($properties['allowedFileTypes'] ?? '');
        $skipped = self::extensionList($properties['skipExtensions'] ?? '');

        $dirs = $files = [];
        $unsafe = 0;
        try {
            // Capped before filtering: hidden entries count towards the limit too.
            [$items, $truncated] = $this->r2()->listFolder($dir, self::MAX_LIST_ENTRIES);
        } catch (FilesystemException $e) {
            $this->addError('path', $this->xpdo->lexicon('r2mediasource.err_request'));
            $this->logFailure('list', $dir === '' ? '/' : $dir, $e);

            return null;
        }
        foreach ($items as $item) {
            $name = basename($item->path());
            if (isset($skipNames[$name])) {
                continue;
            }
            if (!PathGuard::isDisplaySafe($name) || PathGuard::tryNormalize($item->path()) === null) {
                $unsafe++;
                continue;
            }
            if ($item instanceof DirectoryAttributes) {
                if ($wantDirs) {
                    $dirs[mb_strtolower($name, 'UTF-8') . "\0" . $name] = $item;
                }
            } elseif ($item instanceof FileAttributes && $wantFiles) {
                $ext = self::extension($name);
                if (($allowed && !in_array($ext, $allowed, true)) || in_array($ext, $skipped, true)) {
                    continue;
                }
                $files[mb_strtolower($name, 'UTF-8') . "\0" . $name] = $item;
            }
        }

        if ($unsafe) {
            // Names are not logged: they are the untrusted part.
            $this->xpdo->log(xPDO::LOG_LEVEL_WARN, $this->logPrefix() . "hid {$unsafe} item(s) in \"{$dir}/\" whose names contain characters the manager cannot display safely (' \" < > ` \\ or control characters).");
        }
        if ($truncated) {
            $this->xpdo->log(xPDO::LOG_LEVEL_WARN, $this->logPrefix() . "\"{$dir}/\" has more than " . self::MAX_LIST_ENTRIES . ' entries; only the first ' . self::MAX_LIST_ENTRIES . ' are shown.');
        }

        ksort($dirs, SORT_STRING);
        ksort($files, SORT_STRING);

        return [array_values($dirs), array_values($files)];
    }

    /**
     * Moves one file inside this source: copy, then delete the original.
     */
    private function moveFileWithin(string $old, string $new, string $field, string $event, ?string $logAction): bool
    {
        try {
            if (!$this->filesystem->fileExists($old)) {
                $this->addError($field, $this->xpdo->lexicon('file_err_nf'));

                return false;
            }
            if ($this->checkFileExists() && $this->filesystem->fileExists($new)) {
                $this->addError($field, sprintf($this->xpdo->lexicon('file_err_ae'), self::html(basename($new))));

                return false;
            }
            $this->filesystem->move($old, $new);
        } catch (FilesystemException $e) {
            return $this->writeFailed($field, 'move', $old, $e);
        }

        if ($event === 'OnFileManagerMoveObject') {
            $this->xpdo->invokeEvent($event, ['from' => $old, 'to' => $new, 'source' => $this, 'toSource' => false]);
        } else {
            $this->xpdo->invokeEvent($event, ['path' => $new, 'source' => $this]);
        }
        $this->xpdo->logManagerAction($logAction ?? 'file_rename', '', "{$this->get('name')}: {$old} -> {$new}");

        return true;
    }

    /**
     * Moves a file to another media source, as core does, after checking the
     * user may save there. Names that a web server could execute are refused
     * outright when the destination is not R2: bucket keys can be written by
     * other tools, and a local file source may sit in the web root.
     */
    private function moveToSource(string $source, string $dest, int $toSourceId): bool
    {
        $toSource = modMediaSource::getDefaultSource($this->xpdo, $toSourceId);
        if (!$toSource || (int)$toSource->get('id') !== $toSourceId || !$toSource->getWorkingContext()
            || !$toSource->initialize() || !$toSource->checkPolicy('save')) {
            $this->addError('source', $this->xpdo->lexicon('permission_denied'));

            return false;
        }
        if (!$toSource instanceof self && self::isServerExecutable(basename($dest))) {
            $this->addError('source', $this->xpdo->lexicon('file_err_ext_not_allowed', ['ext' => self::html(strtolower(pathinfo($dest, PATHINFO_EXTENSION)))]));

            return false;
        }
        if (!$toSource->checkFileType($dest)) {
            foreach ($toSource->getErrors() as $message) {
                $this->addError('source', $message);
            }

            return false;
        }

        try {
            if ($toSource->checkFileExists() && $toSource->getFilesystem()->fileExists($dest)) {
                $this->addError('source', sprintf($this->xpdo->lexicon('file_err_ae'), self::html(basename($dest))));

                return false;
            }
            (new MountManager(['from' => $this->filesystem, 'to' => $toSource->getFilesystem()]))
                ->move('from://' . $source, 'to://' . $dest);
        } catch (FilesystemException $e) {
            return $this->writeFailed('source', 'move', $source, $e);
        }

        $this->xpdo->invokeEvent('OnFileManagerMoveObject', ['from' => $source, 'to' => $dest, 'source' => $this, 'toSource' => $toSource]);
        $this->xpdo->logManagerAction('file_rename', '', "{$this->get('name')}: {$source} -> {$toSource->get('name')}: {$dest}");

        return true;
    }

    /**
     * Joins a folder and a new name, and checks the result. A name must not
     * be empty, ".", "..", contain a backslash or control characters, or
     * contain characters the manager cannot display safely (the object would
     * be hidden from listings). "/" is only allowed for nested new folders.
     * Adds an error and returns null if the name is unusable.
     */
    private function newPath(string $dir, string $name, bool $nested = false): ?string
    {
        $name = trim($name);
        if ($nested) {
            $name = trim($name, '/');
        }
        $segments = $name === '' ? [] : explode('/', $name);
        $valid = $segments !== [] && ($nested || count($segments) === 1);
        foreach ($segments as $segment) {
            $valid = $valid && $segment !== '' && trim($segment) === $segment && PathGuard::isDisplaySafe($segment);
        }
        $path = $valid ? PathGuard::tryNormalize(($dir === '' ? '' : $dir . '/') . $name) : null;
        if ($path === null || $path === '') {
            $this->addError('name', $this->xpdo->lexicon('r2mediasource.err_name'));

            return null;
        }

        return $path;
    }

    private function writeFailed(string $field, string $action, string $path, FilesystemException $e): bool
    {
        if ($e instanceof TooManyObjects) {
            $this->addError($field, $this->xpdo->lexicon('r2mediasource.err_too_many_objects', ['max' => $e->limit]));

            return false;
        }
        $this->addError($field, $this->xpdo->lexicon($e instanceof PartiallyMoved ? 'r2mediasource.err_partially_moved' : 'r2mediasource.err_request'));
        $this->logFailure($action, $path, $e);

        return false;
    }

    /**
     * The adapter, for the folder operations Flysystem's API does not have.
     */
    /**
     * Refuses content that does not match an image extension (ContentCheck);
     * adds an error and returns false then.
     */
    private function contentMatches(string $path, string $head, string $field): bool
    {
        $ext = self::extension($path);
        if (!ContentCheck::applies($ext) || ContentCheck::matches($ext, $head)) {
            return true;
        }
        $this->addError($field, $this->xpdo->lexicon('r2mediasource.err_content_mismatch', ['name' => self::html(basename($path)), 'ext' => self::html($ext)]));

        return false;
    }

    private static function tooltipImage(string $src, int $width, int $height, string $name): string
    {
        return $src === '' ? '' : '<img src="' . self::html($src) . '" width="' . $width . '" height="' . $height
            . '" style="object-fit:contain" loading="lazy" alt="' . self::html($name) . '">';
    }

    /**
     * The adapter of an initialized source, for R2MediaSource\Api.
     *
     * @internal not part of the public API
     */
    public function apiAdapter(): ?R2Adapter
    {
        return $this->filesystem && $this->adapter instanceof R2Adapter ? $this->adapter : null;
    }

    /**
     * Why a file may not be written at $path, with the manager's rules (safe
     * names, allowed and skipped extensions, nothing a web server would run),
     * or null if it may. For R2MediaSource\Api.
     *
     * @internal not part of the public API
     * @return 'invalid_path'|'not_allowed'|null
     */
    public function apiWriteRefusal(string $path): ?string
    {
        $normalized = PathGuard::tryNormalize($path);
        if ($normalized === null || $normalized === '') {
            return 'invalid_path';
        }
        foreach (explode('/', $normalized) as $segment) {
            if (trim($segment) !== $segment || !PathGuard::isDisplaySafe($segment)) {
                return 'invalid_path';
            }
        }
        $properties = $this->getPropertyListWithDefaults();
        $allowed = self::extensionList($properties['allowedFileTypes'] ?? '')
            ?: self::extensionList($this->xpdo->getOption('upload_files', null, ''));
        $ext = self::extension($normalized);
        if (($allowed && !in_array($ext, $allowed, true)) || in_array($ext, self::extensionList($properties['skipExtensions'] ?? ''), true)
            || self::isServerExecutable(basename($normalized))) {
            return 'not_allowed';
        }

        return null;
    }

    /**
     * Whether a folder name is one the manager can show safely.
     *
     * @internal not part of the public API
     */
    public function apiFolderRefusal(string $path): ?string
    {
        $normalized = PathGuard::tryNormalize($path);
        if ($normalized === null || $normalized === '') {
            return 'invalid_path';
        }
        foreach (explode('/', $normalized) as $segment) {
            if (trim($segment) !== $segment || !PathGuard::isDisplaySafe($segment)) {
                return 'invalid_path';
            }
        }

        return null;
    }

    /**
     * skipFiles and skipExtensions of this source, for the r2List snippet.
     *
     * @internal not part of the public API
     * @return array{names: list<string>, extensions: list<string>}
     */
    public function apiSkipped(): array
    {
        $properties = $this->getPropertyListWithDefaults();

        return [
            'names' => array_values(array_filter(array_map('trim', explode(',', (string)($properties['skipFiles'] ?? ''))), 'strlen')),
            'extensions' => self::extensionList($properties['skipExtensions'] ?? ''),
        ];
    }

    /**
     * The largest upload this source accepts, in bytes: its upload_max_mb if
     * set (higher or lower than the site's), else the upload_maxsize system
     * setting. Manager uploads are also capped by core's upload dialog, which
     * checks upload_maxsize in the browser.
     *
     * @internal also used by R2MediaSource\Api
     */
    public function maxUploadBytes(): int
    {
        $own = $this->config?->uploadMaxBytes;
        if ($own !== null) {
            return $own;
        }
        $site = (int)$this->xpdo->getOption('upload_maxsize', null, 1048576);

        return $site > 0 ? min($site, R2Adapter::MAX_OBJECT_BYTES) : R2Adapter::MAX_OBJECT_BYTES;
    }

    /**
     * Whether upload_max_mb is set: the API's write() and upload() only check
     * a size when it is (they had no limit before 1.2).
     *
     * @internal
     */
    public function hasOwnUploadLimit(): bool
    {
        return $this->config?->uploadMaxBytes !== null;
    }

    private function r2(): R2Adapter
    {
        return $this->adapter;
    }

    private static function parentOf(string $path): string
    {
        $pos = strrpos($path, '/');

        return $pos === false ? '' : substr($path, 0, $pos);
    }

    /**
     * Names a web server may execute or treat as configuration.
     */
    private static function isServerExecutable(string $name): bool
    {
        $lower = strtolower($name);
        if (in_array($lower, ['.htaccess', '.htpasswd', '.user.ini', 'web.config'], true)) {
            return true;
        }
        foreach (explode('.', $lower) as $i => $part) {
            // Every extension counts: Apache may run "x.php.jpg" as PHP.
            if ($i > 0 && preg_match('/^(php\d*|phtml|pht|phar|phps|cgi|pl|py|asp|aspx|jsp|sh|shtml)$/D', $part)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Normalizes a path from a manager request; adds an error and returns
     * null if it is malformed. Core processors have already URL-decoded it.
     */
    private function requestPath(mixed $path): ?string
    {
        $normalized = PathGuard::tryNormalize((string)$path);
        if ($normalized === null) {
            $this->addError('path', $this->xpdo->lexicon('file_folder_err_invalid'));
        }

        return $normalized;
    }

    /**
     * @return list<string>
     */
    private function imageExtensions(array $properties): array
    {
        return self::extensionList($properties['imageExtensions'] ?? '');
    }

    /**
     * @return list<string>
     */
    private static function extensionList(mixed $value): array
    {
        $list = is_array($value) ? $value : explode(',', (string)$value);

        return array_values(array_filter(array_map(static fn ($e) => ltrim(strtolower(trim((string)$e)), '.'), $list)));
    }

    /**
     * Lower-case extension, limited to letters and digits (it ends up in CSS
     * class names).
     */
    private static function extension(string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return preg_match('/^[a-z0-9]{1,16}$/D', $ext) ? $ext : '';
    }

    private static function html(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private function configFilePath(): string
    {
        return $this->xpdo->getOption('core_path', null, MODX_CORE_PATH) . 'config/r2mediasource.config.php';
    }

    private function logPrefix(): string
    {
        return '[r2mediasource] Media source "' . $this->get('name') . '" (' . $this->get('id') . ') ';
    }

    private function logFailure(string $action, string $path, Throwable $e): void
    {
        $this->xpdo->log(xPDO::LOG_LEVEL_ERROR, $this->logPrefix() . "could not {$action} \"{$path}\": " . ErrorDescriber::describe($e));
    }

    /**
     * Configuration problems are logged once per source per request: the
     * front end initializes the source for every TV it outputs.
     */
    private function logOnce(string $kind, string $message, int $level = xPDO::LOG_LEVEL_ERROR): void
    {
        static $logged = [];
        $key = $kind . ':' . $this->get('id') . ':' . $message;
        if (!isset($logged[$key])) {
            $logged[$key] = true;
            $this->xpdo->log($level, $this->logPrefix() . $message);
        }
    }

    /**
     * @return array
     */
    public function getDefaultProperties()
    {
        $own = static fn (string $name, string $type, mixed $value, array|string $options = ''): array => [
            'name' => $name,
            'desc' => 'r2mediasource.prop.' . $name . '_desc',
            'type' => $type,
            'options' => $options,
            'value' => $value,
            'lexicon' => self::LEXICON_TOPIC,
        ];
        $core = static fn (string $name, string $desc, string $type, mixed $value): array => [
            'name' => $name,
            'desc' => $desc,
            'type' => $type,
            'options' => '',
            'value' => $value,
            'lexicon' => 'core:source',
        ];

        return [
            'account_id' => $own('account_id', 'textfield', ''),
            'access_key_id' => $own('access_key_id', 'textfield', ''),
            'secret_access_key' => $own('secret_access_key', 'textfield', ''),
            'jurisdiction' => $own('jurisdiction', 'list', 'default', [
                ['name' => 'r2mediasource.jurisdiction.default', 'value' => 'default'],
                ['name' => 'r2mediasource.jurisdiction.eu', 'value' => 'eu'],
                ['name' => 'r2mediasource.jurisdiction.fedramp', 'value' => 'fedramp'],
            ]),
            'bucket' => $own('bucket', 'textfield', ''),
            'bucket_access' => $own('bucket_access', 'list', SourceConfig::BUCKET_PUBLIC, [
                ['name' => 'r2mediasource.bucket_access.public', 'value' => SourceConfig::BUCKET_PUBLIC],
                ['name' => 'r2mediasource.bucket_access.private', 'value' => SourceConfig::BUCKET_PRIVATE],
            ]),
            'prefix' => $own('prefix', 'textfield', ''),
            'public_url' => $own('public_url', 'textfield', ''),
            'image_transform' => $own('image_transform', 'combo-boolean', false),
            'signed_url_ttl' => $own('signed_url_ttl', 'numberfield', SourceConfig::DEFAULT_SIGNED_URL_TTL),
            'private_thumb_max_mb' => $own('private_thumb_max_mb', 'numberfield', SourceConfig::DEFAULT_PRIVATE_THUMB_MAX_MB),
            'snippet_access' => $own('snippet_access', 'combo-boolean', false),
            'listing_cache_ttl' => $own('listing_cache_ttl', 'numberfield', SourceConfig::DEFAULT_LISTING_CACHE_TTL),
            'upload_max_mb' => $own('upload_max_mb', 'textfield', ''),
            'multipart_threshold' => $own('multipart_threshold', 'numberfield', SourceConfig::DEFAULT_MULTIPART_THRESHOLD_MB),
            'max_rename_objects' => $own('max_rename_objects', 'numberfield', SourceConfig::DEFAULT_MAX_RENAME_OBJECTS),
            'attachment_extensions' => $own('attachment_extensions', 'textfield', SourceConfig::DEFAULT_ATTACHMENT_EXTENSIONS),
            'allowedFileTypes' => $core('allowedFileTypes', 'prop_file.allowedFileTypes_desc', 'textfield', ''),
            'imageExtensions' => $core('imageExtensions', 'prop_file.imageExtensions_desc', 'textfield', 'jpg,jpeg,png,gif,svg,webp,avif'),
            'skipFiles' => $core('skipFiles', 'prop_file.skipFiles_desc', 'textfield', '.svn,.git,_notes,nbproject,.idea,.DS_Store'),
            'skipExtensions' => $core('skipExtensions', 'prop_file.skipExtensions_desc', 'textfield', ''),
        ];
    }
}
