<?php

namespace R2MediaSource\Sources;

use MODX\Revolution\Sources\modMediaSource;
use R2MediaSource\Config\InvalidConfigException;
use R2MediaSource\Config\SourceConfig;
use xPDO\xPDO;

/**
 * Cloudflare R2 media source (public buckets served from a custom domain).
 *
 * Extends modMediaSource directly rather than modS3MediaSource: the core S3
 * source makes object ACL calls that R2 does not implement, checks the bucket
 * on every initialize and issues per-file metadata requests while listing.
 */
class R2MediaSource extends modMediaSource
{
    public const LEXICON_TOPIC = 'r2mediasource:source';

    protected ?SourceConfig $config = null;

    /**
     * @return bool
     */
    public function initialize()
    {
        parent::initialize();
        $this->xpdo->lexicon->load(self::LEXICON_TOPIC);

        try {
            $this->config = SourceConfig::fromProperties($this->getPropertyList());
        } catch (InvalidConfigException $e) {
            foreach ($e->errors as $field => $lexiconKey) {
                $this->addError($field, $this->xpdo->lexicon($lexiconKey));
            }
            // Field names only: values may contain credentials.
            $this->xpdo->log(
                xPDO::LOG_LEVEL_ERROR,
                '[r2mediasource] Media source "' . $this->get('name') . '" (' . $this->get('id') . ') is misconfigured: '
                . implode(', ', array_keys($e->errors))
            );

            return false;
        }

        // Milestone 2 builds the S3 client and loads the Flysystem adapter here.
        // Until then the source cannot be browsed, so report it as not ready
        // instead of letting the base class call methods on a null filesystem.
        $this->addError('source', $this->xpdo->lexicon('r2mediasource.err_not_ready'));

        return false;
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
            'access_key_id' => $own('access_key_id', 'password', ''),
            'secret_access_key' => $own('secret_access_key', 'password', ''),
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
