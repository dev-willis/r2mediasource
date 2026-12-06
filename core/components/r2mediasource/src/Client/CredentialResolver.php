<?php

namespace R2MediaSource\Client;

/**
 * Finds the R2 API token for a media source. First match wins, and the key ID
 * and secret always come from the same place:
 *
 *  1. the config file (core/config/r2mediasource.config.php), entry for this
 *     media source's ID:
 *         return [12 => ['access_key_id' => '…', 'secret_access_key' => '…']];
 *  2. the media source's own access_key_id and secret_access_key properties
 *  3. the environment variables R2_ACCESS_KEY_ID and R2_SECRET_ACCESS_KEY
 *  4. the system settings r2mediasource.access_key_id and
 *     r2mediasource.secret_access_key (context settings of the same keys
 *     override them, as for any setting)
 *
 * The config file and the properties give each media source its own token;
 * the environment and settings are shared by all of them. The config file
 * and environment keep the token out of the database entirely.
 *
 * A place that has either value is used, even if the other is missing or
 * invalid: the result is then null, never a token from a later place.
 */
final class CredentialResolver
{
    public const ENV_ACCESS_KEY_ID = 'R2_ACCESS_KEY_ID';
    public const ENV_SECRET_ACCESS_KEY = 'R2_SECRET_ACCESS_KEY';
    public const SETTING_ACCESS_KEY_ID = 'r2mediasource.access_key_id';
    public const SETTING_SECRET_ACCESS_KEY = 'r2mediasource.secret_access_key';
    public const MAX_LENGTH = 256;

    /** @var array<string, array|null> config files already read this request */
    private static array $fileCache = [];

    /**
     * @param string $configFile path of the optional config file
     * @param callable(string): (string|false)|null $getenv for tests; defaults to getenv()
     */
    public function __construct(
        private readonly string $configFile,
        private readonly mixed $getenv = null,
    ) {
    }

    /**
     * @param callable(string): mixed $getSetting reads a MODX setting by key, e.g. $modx->getOption(...)
     * @param array{access_key_id?: mixed, secret_access_key?: mixed} $sourceToken the media source's own token properties
     */
    public function resolve(int $sourceId, callable $getSetting, array $sourceToken = []): ?Credentials
    {
        $file = $this->readConfigFile();
        if (isset($file[$sourceId]) && is_array($file[$sourceId])) {
            return self::make($file[$sourceId]['access_key_id'] ?? null, $file[$sourceId]['secret_access_key'] ?? null, Credentials::SOURCE_CONFIG_FILE);
        }

        $propKey = $sourceToken['access_key_id'] ?? '';
        $propSecret = $sourceToken['secret_access_key'] ?? '';
        if (!self::isBlank($propKey) || !self::isBlank($propSecret)) {
            return self::make($propKey, $propSecret, Credentials::SOURCE_PROPERTIES);
        }

        $getenv = $this->getenv ?? static fn (string $name) => getenv($name);
        $envKey = $getenv(self::ENV_ACCESS_KEY_ID);
        $envSecret = $getenv(self::ENV_SECRET_ACCESS_KEY);
        if (is_string($envKey) && $envKey !== '' && is_string($envSecret) && $envSecret !== '') {
            return self::make($envKey, $envSecret, Credentials::SOURCE_ENVIRONMENT);
        }

        return self::make($getSetting(self::SETTING_ACCESS_KEY_ID), $getSetting(self::SETTING_SECRET_ACCESS_KEY), Credentials::SOURCE_SETTINGS);
    }

    /**
     * Returns null unless both values are non-empty, printable ASCII without
     * spaces and of a sane length. Values are trimmed first, as they are
     * usually pasted.
     */
    private static function make(mixed $key, mixed $secret, string $origin): ?Credentials
    {
        if (!is_string($key) || !is_string($secret)) {
            return null;
        }
        $key = trim($key);
        $secret = trim($secret);
        foreach ([$key, $secret] as $value) {
            if ($value === '' || strlen($value) > self::MAX_LENGTH || !preg_match('/^[\x21-\x7E]+$/D', $value)) {
                return null;
            }
        }

        return new Credentials($key, $secret, $origin);
    }

    private static function isBlank(mixed $value): bool
    {
        return $value === null || (is_scalar($value) && trim((string)$value) === '');
    }

    /**
     * @return array<int, mixed>
     */
    private function readConfigFile(): array
    {
        if (!array_key_exists($this->configFile, self::$fileCache)) {
            $data = null;
            if (is_file($this->configFile) && is_readable($this->configFile)) {
                $data = (static fn (string $f) => include $f)($this->configFile);
            }
            self::$fileCache[$this->configFile] = is_array($data) ? $data : null;
        }

        return self::$fileCache[$this->configFile] ?? [];
    }
}
