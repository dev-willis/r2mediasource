<?php

namespace R2MediaSource\Sources;

use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;
use MODX\Revolution\Sources\modMediaSource;
use R2MediaSource\Client\ClientFactory;
use R2MediaSource\Client\CredentialResolver;
use R2MediaSource\Client\Credentials;
use R2MediaSource\Config\InvalidConfigException;
use R2MediaSource\Config\SourceConfig;
use R2MediaSource\Flysystem\R2Adapter;
use R2MediaSource\Support\ErrorDescriber;
use R2MediaSource\Support\PathGuard;
use Throwable;
use xPDO\xPDO;

/**
 * Cloudflare R2 media source (public buckets served from a custom domain).
 *
 * Extends modMediaSource directly rather than modS3MediaSource: the core S3
 * source makes object ACL calls that R2 does not implement, checks the bucket
 * on every initialize and issues per-file metadata requests while listing.
 *
 * This version browses read-only: listing, previews, viewing and downloading.
 * Every write operation is refused here and again in the Flysystem adapter.
 */
class R2MediaSource extends modMediaSource
{
    public const LEXICON_TOPIC = 'r2mediasource:source';
    /** Stop listing a folder after this many entries, rather than paging through it all. */
    public const MAX_LIST_ENTRIES = 5000;
    /** Largest file the manager may load into memory to view or download. */
    public const MAX_READ_BYTES = 16 * 1024 * 1024;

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

        $xpdo = $this->xpdo;
        $this->credentials = (new CredentialResolver($this->configFilePath()))
            ->resolve((int)$this->get('id'), static fn (string $key) => $xpdo->getOption($key, null, ''));
        if ($this->credentials === null) {
            // URLs still work (config is set); only bucket access is impossible.
            $this->addError('credentials', $this->xpdo->lexicon('r2mediasource.err_credentials'));
            $this->logOnce('credentials', 'has no usable R2 API token (config file, environment or r2mediasource settings)');

            return false;
        }

        $config = $this->config;
        $credentials = $this->credentials;
        $handler = $this->httpHandler;
        $this->loadFlySystem(new R2Adapter(
            static fn () => ClientFactory::get($config, $credentials, $handler),
            $config->bucket,
            $config->prefix,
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
        return $this->config ? $this->config->publicUrl . PathGuard::encodeForUrl($this->config->prefix) : '';
    }

    /**
     * Public URL of an object, with each path segment percent-encoded.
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

        return $this->getBaseUrl() . PathGuard::encodeForUrl($path);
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

        return $this->getObjectUrl($value) ?: '';
    }

    /**
     * @param string $src
     * @return string
     */
    public function prepareSrcForThumb($src)
    {
        if (preg_match('#^https?://#i', (string)$src)) {
            return $src;
        }

        return $this->getObjectUrl($src) ?: '';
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
                'url' => $url,
                'urlExternal' => $url,
                'urlAbsolute' => $url,
                'file' => rawurlencode($file),
            ];
            $node['menu'] = ['items' => $this->getListFileContextMenu($file, false, $node)];
            if (!$properties['hideTooltips']) {
                $node['qtip'] = in_array($ext, $imageExtensions, true)
                    ? '<img src="' . self::html($url) . '" width="' . $previewWidth . '" height="' . $previewHeight
                        . '" style="object-fit:contain" loading="lazy" alt="' . self::html($name) . '">'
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
            $isImage = in_array($ext, $imageExtensions, true);
            $rows[] = [
                'id' => $file,
                'sid' => $this->get('id'),
                // The browser templates HTML-encode these themselves.
                'name' => basename($file),
                'cls' => 'icon-' . $ext,
                'preview' => $isImage ? 1 : 0,
                'image' => $isImage ? $url : '',
                'image_width' => $width,
                'image_height' => $height,
                'thumb' => $isImage ? $url : '',
                'thumb_width' => $thumbWidth,
                'thumb_height' => $thumbHeight,
                'url' => $file,
                'relativeUrl' => $file,
                'fullRelativeUrl' => $baseUrl . PathGuard::encodeForUrl($file),
                'ext' => $ext,
                'pathname' => $file,
                'pathRelative' => rawurlencode($file),
                'lastmod' => $f->lastModified() ?? 0,
                'disabled' => false,
                'leaf' => true,
                'page' => null,
                'size' => $f->fileSize() ?? 0,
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
     * Context menus: read-only actions only in this version.
     */

    /**
     * @return array
     */
    protected function getListDirContextMenu()
    {
        return [
            ['text' => $this->xpdo->lexicon('directory_refresh'), 'handler' => 'this.refreshActiveNode'],
            ['text' => $this->xpdo->lexicon('file_folder_copy_path'), 'handler' => 'this.copyRelativePath'],
        ];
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
        if ($this->hasPermission('file_view')) {
            $menu[] = ['text' => $this->xpdo->lexicon('file_copy_path'), 'handler' => 'this.copyRelativePath'];
            if (!empty($data['urlExternal'])) {
                $menu[] = ['text' => $this->xpdo->lexicon('file_open'), 'handler' => 'this.openFile'];
            }
            if ($this->checkPolicy('view')) {
                $menu[] = ['text' => $this->xpdo->lexicon('file_download'), 'handler' => 'this.downloadFile'];
            }
        }

        return $menu;
    }

    /*
     * Writes: refused in this version.
     */

    public function createContainer($name, $parentContainer)
    {
        return $this->refuseWrite('name');
    }

    public function removeContainer($path)
    {
        return $this->refuseWrite('path');
    }

    public function renameContainer($oldPath, $newName)
    {
        return $this->refuseWrite('name');
    }

    public function createObject($path, $name, $content)
    {
        return $this->refuseWrite('name');
    }

    public function updateObject($path, $content)
    {
        return $this->refuseWrite('file');
    }

    public function removeObject($path)
    {
        return $this->refuseWrite('file');
    }

    public function renameObject($oldPath, $newName)
    {
        return $this->refuseWrite('name');
    }

    public function moveObject($from, $to, $point = 'append', $to_source = 0)
    {
        return $this->refuseWrite('from');
    }

    public function uploadObjectsToContainer($container, array $objects = [])
    {
        return $this->refuseWrite('path');
    }

    public function setVisibility($path, $visibility)
    {
        return $this->refuseWrite('path');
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
        return ['src' => (string)$this->getObjectUrl($path), 'width' => $width, 'height' => $height];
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
     * once MAX_LIST_ENTRIES is reached.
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
        $count = $unsafe = 0;
        $truncated = false;
        try {
            foreach ($this->filesystem->listContents($dir, false) as $item) {
                if ($count >= self::MAX_LIST_ENTRIES) {
                    // Only now is it known that there is more; later pages are never fetched.
                    $truncated = true;
                    break;
                }
                $name = basename($item->path());
                if (isset($skipNames[$name])) {
                    continue;
                }
                if (!PathGuard::isDisplaySafe($name) || PathGuard::tryNormalize($item->path()) === null) {
                    $unsafe++;
                    continue;
                }
                if ($item instanceof DirectoryAttributes) {
                    if (!$wantDirs) {
                        continue;
                    }
                    $dirs[mb_strtolower($name, 'UTF-8') . "\0" . $name] = $item;
                } elseif ($item instanceof FileAttributes) {
                    if (!$wantFiles) {
                        continue;
                    }
                    $ext = self::extension($name);
                    if (($allowed && !in_array($ext, $allowed, true)) || in_array($ext, $skipped, true)) {
                        continue;
                    }
                    $files[mb_strtolower($name, 'UTF-8') . "\0" . $name] = $item;
                }
                $count++;
            }
        } catch (FilesystemException $e) {
            $this->addError('path', $this->xpdo->lexicon('r2mediasource.err_request'));
            $this->logFailure('list', $dir === '' ? '/' : $dir, $e);

            return null;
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

    private function refuseWrite(string $field): bool
    {
        $this->addError($field, $this->xpdo->lexicon('r2mediasource.err_read_only'));

        return false;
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
    private function logOnce(string $kind, string $message): void
    {
        static $logged = [];
        $key = $kind . ':' . $this->get('id') . ':' . $message;
        if (!isset($logged[$key])) {
            $logged[$key] = true;
            $this->xpdo->log(xPDO::LOG_LEVEL_ERROR, $this->logPrefix() . $message);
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
            'jurisdiction' => $own('jurisdiction', 'list', 'default', [
                ['name' => 'r2mediasource.jurisdiction.default', 'value' => 'default'],
                ['name' => 'r2mediasource.jurisdiction.eu', 'value' => 'eu'],
                ['name' => 'r2mediasource.jurisdiction.fedramp', 'value' => 'fedramp'],
            ]),
            'bucket' => $own('bucket', 'textfield', ''),
            'prefix' => $own('prefix', 'textfield', ''),
            'public_url' => $own('public_url', 'textfield', ''),
            // Stored as properties for now; milestone 4 encrypts them at rest
            // and stops returning them to the manager.
            'image_transform' => $own('image_transform', 'combo-boolean', false),
            'listing_cache_ttl' => $own('listing_cache_ttl', 'numberfield', SourceConfig::DEFAULT_LISTING_CACHE_TTL),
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
