<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\OAuth2\Service;

class CimdClientException extends \Exception
{
    public const NOT_ALLOWED = 'not_allowed';
    public const NOT_REGISTERED = 'not_registered';
    public const INVALID = 'invalid';
    public const NO_DOCUMENT = 'no_document';
    public const CLIENT_ID_MISMATCH = 'client_id_mismatch';
    public const UNAVAILABLE = 'unavailable';

    public function __construct(private string $reason, ?\Throwable $previous = null)
    {
        parent::__construct('The client metadata document client was rejected: ' . $reason, 0, $previous);
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function isTransient(): bool
    {
        return $this->reason === self::UNAVAILABLE;
    }
}
