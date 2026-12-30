<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\OAuth2\tests\Framework;

use Piwik\Plugins\OAuth2\Service\CimdDocumentFetcher;

/**
 * Serves the client metadata documents of the UI tests, which cannot reach a remote host.
 */
class UiTestCimdDocumentFetcher extends CimdDocumentFetcher
{
    public const CLIENT_ID = 'https://connector.example/oauth/client.json';
    public const STORED_CLIENT_ID = 'https://stored-connector.example/client.json';
    public const PAUSED_CLIENT_ID = 'https://paused-connector.example/client.json';
    public const REDIRECT_URI = 'https://connector.example/callback';
    public const LOCAL_REDIRECT_URI = 'http://localhost/callback';
    public const CLIENT_NAME = 'Connector <b>bold</b> & "quoted"';

    public function fetch(string $url): array
    {
        if ($url !== self::CLIENT_ID) {
            throw new \RuntimeException('No client metadata document for ' . $url);
        }

        return [
            'status' => 200,
            'headers' => [],
            'data' => (string) json_encode([
                'client_id' => self::CLIENT_ID,
                'client_name' => self::CLIENT_NAME,
                'redirect_uris' => [self::REDIRECT_URI, self::LOCAL_REDIRECT_URI],
                'grant_types' => ['authorization_code', 'refresh_token'],
                'token_endpoint_auth_method' => 'none',
            ]),
            'effectiveUrl' => self::CLIENT_ID,
        ];
    }
}
