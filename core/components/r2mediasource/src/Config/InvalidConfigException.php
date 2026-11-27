<?php

namespace R2MediaSource\Config;

use InvalidArgumentException;

/**
 * Thrown when a media source's properties are missing or malformed.
 *
 * Carries lexicon keys rather than prose so the manager can show translated
 * messages, and never carries property values: a value could be a secret.
 */
final class InvalidConfigException extends InvalidArgumentException
{
    /**
     * @param array<string, string> $errors property name => lexicon key
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('Invalid R2 media source configuration: ' . implode(', ', array_keys($errors)));
    }
}
