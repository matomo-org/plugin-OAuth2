<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\OAuth2\tests\Fixtures;

use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Plugins\OAuth2\Model\ClientModel;
use Piwik\Plugins\OAuth2\Service\ClientManager;
use Piwik\Plugins\OAuth2\SystemSettings;
use Piwik\Plugins\OAuth2\tests\Framework\OAuth2TestKeys;
use Piwik\Plugins\OAuth2\tests\Framework\UiTestCimdDocumentFetcher;
use Piwik\Tests\Framework\Fixture;

class OAuth2ConsentFixture extends OAuth2Fixture
{
    public const ADMIN_SCOPE_CLIENT_ID = '11111111111111111111111111111111';
    public const READ_SCOPE_CLIENT_ID = '22222222222222222222222222222222';
    public const REDIRECT_URI = 'https://client.example/callback';

    public function setUp(): void
    {
        parent::setUp();

        OAuth2TestKeys::install();

        // a client is configured with a single scope, as that is all the API accepts, and the
        // consent screen then offers every scope up to that maximum
        $this->createClient(self::ADMIN_SCOPE_CLIENT_ID, 'Admin scope UI client', ['matomo:admin']);
        $this->createClient(self::READ_SCOPE_CLIENT_ID, 'Read scope UI client', ['matomo:read']);

        $settings = StaticContainer::get(SystemSettings::class);
        $settings->enableClientMetadataDocuments->setValue(true);
        $settings->clientMetadataDocumentHosts->setValue([
            'connector.example',
            'stored-connector.example',
            'paused-connector.example',
        ]);
        $settings->save();

        StaticContainer::get(ClientModel::class)->addMetadataDocumentClient(
            UiTestCimdDocumentFetcher::STORED_CLIENT_ID,
            UiTestCimdDocumentFetcher::CLIENT_NAME,
            ['https://stored-connector.example/callback'],
            ['authorization_code', 'refresh_token'],
            ['matomo:admin'],
            Date::factory('2024-01-01 10:00:00')->getDatetime(),
            Date::factory('2024-01-01 11:00:00')->getDatetime()
        );

        StaticContainer::get(ClientModel::class)->addMetadataDocumentClient(
            UiTestCimdDocumentFetcher::PAUSED_CLIENT_ID,
            'Paused connector',
            ['https://paused-connector.example/callback'],
            ['authorization_code'],
            ['matomo:admin'],
            Date::factory('2024-01-01 10:00:00')->getDatetime(),
            Date::factory('2024-01-01 11:00:00')->getDatetime()
        );
        StaticContainer::get(ClientModel::class)->setActive(UiTestCimdDocumentFetcher::PAUSED_CLIENT_ID, false);
    }

    private function createClient(string $clientId, string $name, array $scopes): void
    {
        if (!empty(StaticContainer::get(ClientModel::class)->find($clientId))) {
            return;
        }

        StaticContainer::get(ClientManager::class)->create([
            'client_id' => $clientId,
            'name' => $name,
            'description' => $name . ' for consent screen UI tests',
            'redirect_uris' => [self::REDIRECT_URI],
            'grant_types' => ['authorization_code'],
            'scopes' => $scopes,
            'type' => 'confidential',
            'active' => true,
        ], Fixture::ADMIN_USER_LOGIN);
    }
}
