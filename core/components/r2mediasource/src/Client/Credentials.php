<?php

namespace R2MediaSource\Client;

/**
 * An R2 API token's key pair and where it was found.
 *
 * The secret is kept out of var_dump()/print_r() output and serialization,
 * so it cannot end up in a log or cache by accident.
 */
final class Credentials
{
    public const SOURCE_CONFIG_FILE = 'config file';
    public const SOURCE_PROPERTIES = 'media source properties';
    public const SOURCE_ENVIRONMENT = 'environment';
    public const SOURCE_SETTINGS = 'system settings';

    public function __construct(
        public readonly string $accessKeyId,
        #[\SensitiveParameter] private readonly string $secretAccessKey,
        public readonly string $origin,
    ) {
    }

    public function secretAccessKey(): string
    {
        return $this->secretAccessKey;
    }

    /**
     * A stable identifier for caching clients: changes when either key changes,
     * without revealing them.
     */
    public function fingerprint(): string
    {
        return hash('sha256', $this->accessKeyId . "\0" . $this->secretAccessKey);
    }

    public function __debugInfo(): array
    {
        return [
            'accessKeyId' => $this->accessKeyId,
            'secretAccessKey' => '********',
            'origin' => $this->origin,
        ];
    }

    public function __serialize(): array
    {
        throw new \LogicException('Credentials cannot be serialized.');
    }
}
