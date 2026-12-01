<?php

namespace App\Microsoft;

use RuntimeException;

/**
 * An access token of the Outlook sidebar was not accepted (E12). The message names the reason
 * only, never the token or a claim value (R11c).
 */
class AddinTokenRejected extends RuntimeException
{
    /** The signing keys of the tenant could not be loaded: try again later, not a bad token. */
    public const KEYS_UNAVAILABLE = 'keys_unavailable';

    public function __construct(public readonly string $reason)
    {
        parent::__construct("Outlook add-in token rejected: {$reason}.");
    }

    public function isTemporary(): bool
    {
        return $this->reason === self::KEYS_UNAVAILABLE;
    }
}
