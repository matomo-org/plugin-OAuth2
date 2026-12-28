<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\OAuth2\Service;

use Piwik\Http;
use Piwik\Version;

class CimdDocumentFetcher
{
    public const TIMEOUT_SECONDS = 5;

    /**
     * @return array{status: int, headers: array, data: string, effectiveUrl: string}
     */
    public function fetch(string $url): array
    {
        $response = Http::sendHttpRequest(
            $url,
            self::TIMEOUT_SECONDS,
            'Matomo/' . Version::VERSION,
            null,
            0,
            false,
            false,
            true,
            'GET',
            null,
            null,
            true,
            true
        );

        return [
            'status' => (int) ($response['status'] ?? 0),
            'headers' => is_array($response['headers'] ?? null) ? $response['headers'] : [],
            'data' => (string) ($response['data'] ?? ''),
            // without the final URL a redirect cannot be told apart, so the document is rejected
            'effectiveUrl' => (string) ($response['effectiveUrl'] ?? ''),
        ];
    }
}
