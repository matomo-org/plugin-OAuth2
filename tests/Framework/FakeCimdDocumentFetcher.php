<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\OAuth2\tests\Framework;

use Piwik\Plugins\OAuth2\Service\CimdDocumentFetcher;

class FakeCimdDocumentFetcher extends CimdDocumentFetcher
{
    /**
     * @var array<string, array|\Throwable>
     */
    public static array $responses = [];

    /**
     * @var string[]
     */
    public static array $requests = [];

    public static function reset(): void
    {
        self::$responses = [];
        self::$requests = [];
    }

    public static function serveDocument(string $url, array $document, array $headers = []): void
    {
        self::serve($url, 200, (string) json_encode($document), $headers);
    }

    public static function serve(string $url, int $status, string $body, array $headers = [], ?string $effectiveUrl = null): void
    {
        self::$responses[$url] = [
            'status' => $status,
            'headers' => $headers,
            'data' => $body,
            'effectiveUrl' => $effectiveUrl ?? $url,
            'redirected' => false,
        ];
    }

    public static function fail(string $url, \Throwable $exception): void
    {
        self::$responses[$url] = $exception;
    }

    public function fetch(string $url): array
    {
        self::$requests[] = $url;

        $response = self::$responses[$url] ?? new \RuntimeException('No response configured for ' . $url);
        if ($response instanceof \Throwable) {
            throw $response;
        }

        return $response;
    }
}
