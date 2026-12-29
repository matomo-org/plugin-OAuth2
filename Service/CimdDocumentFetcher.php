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

    private const NO_REDIRECTS_FOLLOW_DEPTH = 5;

    /**
     * Fetches the document with one request. A redirect is not followed: the result is then marked
     * as `redirected` and has no data.
     *
     * @return array{status: int, headers: array, data: string, effectiveUrl: string, redirected: bool}
     */
    public function fetch(string $url): array
    {
        try {
            $response = Http::sendHttpRequestBy(
                'curl',
                $url,
                self::TIMEOUT_SECONDS,
                'Matomo/' . Version::VERSION,
                null,
                null,
                self::NO_REDIRECTS_FOLLOW_DEPTH,
                false,
                false,
                false,
                true,
                'GET',
                null,
                null,
                null,
                ['Accept: application/json'],
                null,
                true,
                true
            );
        } catch (\Exception $e) {
            if (strpos($e->getMessage(), 'Too many redirects') !== 0) {
                throw $e;
            }

            return ['status' => 0, 'headers' => [], 'data' => '', 'effectiveUrl' => '', 'redirected' => true];
        }

        return [
            'status' => (int) ($response['status'] ?? 0),
            'headers' => is_array($response['headers'] ?? null) ? $response['headers'] : [],
            'data' => (string) ($response['data'] ?? ''),
            // without the final URL a redirect cannot be told apart, so the document is rejected
            'effectiveUrl' => (string) ($response['effectiveUrl'] ?? ''),
            'redirected' => false,
        ];
    }
}
