<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\OAuth2\tests\Integration;

use Piwik\Auth\Password;
use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Db;
use Piwik\Piwik;
use Piwik\Plugins\OAuth2\API;
use Piwik\Plugins\OAuth2\Model\ClientModel;
use Piwik\Plugins\OAuth2\Repositories\ClientRepository;
use Piwik\Plugins\OAuth2\Service\ClientManager;
use Piwik\Plugins\OAuth2\tests\Fixtures\OAuth2Fixture;
use Piwik\Plugins\UsersManager\Model as UserModel;
use Piwik\Plugins\UsersManager\UsersManager;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;

/**
 * @group OAuth2
 * @group API
 * @group Plugins
 */
class APITest extends \Piwik\Tests\Framework\TestCase\IntegrationTestCase
{
    public static $fixture = null;

    private API $api;
    private ClientModel $clientModel;
    private ClientRepository $clientRepository;

    public function setUp(): void
    {
        parent::setUp();

        $this->api = API::getInstance();
        $this->clientModel = new ClientModel();
        $this->clientRepository = StaticContainer::get(ClientRepository::class);
        $this->setSuperUser();
        Fixture::loadAllTranslations();
    }

    /**
     * @dataProvider getSuperUserOnlyReadMethods
     */
    public function test_superUserOnlyReadActions_failForNonSuperUsers(string $method, array $arguments = [])
    {
        $this->expectException(\Piwik\NoAccessException::class);
        $this->expectExceptionMessage('checkUserHasSuperUserAccess');

        $this->setRegularUser();
        $this->api->{$method}(...$arguments);
    }

    public function getSuperUserOnlyReadMethods(): array
    {
        return [
            ['getClients'],
            ['getClient', ['0123456789abcdef0123456789abcdef']],
            ['getScopes'],
        ];
    }

    public function test_createClient_failsForNonSuperUsers()
    {
        $this->expectException(\Piwik\NoAccessException::class);
        $this->expectExceptionMessage('checkUserHasSuperUserAccess');

        $this->setRegularUser();
        $this->api->createClient(
            'Regular user client',
            ['authorization_code', 'refresh_token'],
            'matomo:read',
            ['https://client.example/callback'],
            '',
            'confidential',
            '1',
            Fixture::ADMIN_USER_PASSWORD
        );
    }

    public function test_rotateSecret_failsForNonSuperUsers()
    {
        $client = $this->createConfidentialClient();

        $this->expectException(\Piwik\NoAccessException::class);
        $this->expectExceptionMessage('checkUserHasSuperUserAccess');

        $this->setRegularUser();
        $this->api->rotateSecret($client['client']['client_id'], Fixture::ADMIN_USER_PASSWORD);
    }

    public function test_metadataDocumentClient_canBeReadPausedResumedAndDeletedByItsUrl()
    {
        $clientId = $this->storeMetadataDocumentClient();

        $this->assertSame('cimd', $this->api->getClient($clientId)['type']);

        $this->assertFalse($this->api->setClientActive($clientId, '0')['client']['active']);
        $this->assertTrue($this->api->setClientActive($clientId, '1')['client']['active']);

        $this->assertSame(['deleted' => true], $this->api->deleteClient($clientId, Fixture::ADMIN_USER_PASSWORD));
        $this->assertNull($this->clientModel->find($clientId));
    }

    public function test_metadataDocumentClient_cannotBeEditedOrGivenASecret()
    {
        $clientId = $this->storeMetadataDocumentClient();

        try {
            $this->api->updateClient($clientId, 'Renamed', ['authorization_code'], 'matomo:read', ['https://connector.example/callback'], '', 'public', '1', Fixture::ADMIN_USER_PASSWORD);
            $this->fail('expected updateClient to be rejected');
        } catch (\Piwik\Http\BadRequestException $e) {
            $this->assertSame(Piwik::translate('OAuth2_ClientIdException'), $e->getMessage());
        }

        try {
            $this->api->rotateSecret($clientId, Fixture::ADMIN_USER_PASSWORD);
            $this->fail('expected rotateSecret to be rejected');
        } catch (\Piwik\Http\BadRequestException $e) {
            $this->assertSame(Piwik::translate('OAuth2_ClientIdException'), $e->getMessage());
        }

        $this->assertSame('Test Connector', $this->clientModel->find($clientId)['name']);
    }

    public function test_getClient_rejectsAClientUrlThatIsTooLongAndReportsAnUnknownOneAsNotFound()
    {
        try {
            $this->api->getClient('https://connector.example/' . str_repeat('a', 60) . '.json');
            $this->fail('expected a too long client ID to be rejected');
        } catch (\Piwik\Http\BadRequestException $e) {
            $this->assertSame(Piwik::translate('OAuth2_ClientIdException'), $e->getMessage());
        }

        $this->expectException(\Piwik\Exception\ThingNotFoundException::class);
        $this->api->getClient('https://connector.example/unknown.json');
    }

    public function test_deleteClient_failsForNonSuperUsers()
    {
        $client = $this->createConfidentialClient();

        $this->expectException(\Piwik\NoAccessException::class);
        $this->expectExceptionMessage('checkUserHasSuperUserAccess');

        $this->setRegularUser();
        $this->api->deleteClient($client['client']['client_id'], Fixture::ADMIN_USER_PASSWORD);
    }

    public function test_setClientActive_failsForNonSuperUsers()
    {
        $client = $this->createConfidentialClient();

        $this->expectException(\Piwik\NoAccessException::class);
        $this->expectExceptionMessage('checkUserHasSuperUserAccess');

        $this->setRegularUser();
        $this->api->setClientActive($client['client']['client_id'], '0');
    }

    public function test_getClients_returnsPersistedClientsForSuperUsers()
    {
        $created = $this->createConfidentialClient();

        $clients = $this->api->getClients();

        $this->assertCount(1, $clients);
        $this->assertSame($created['client']['client_id'], $clients[0]['client_id']);
        $this->assertSame('Test confidential client', $clients[0]['name']);
        $this->assertSame(['authorization_code', 'refresh_token'], $clients[0]['grant_types']);
    }

    public function test_getClient_returnsPersistedClientForSuperUsers()
    {
        $created = $this->createConfidentialClient();

        $client = $this->api->getClient($created['client']['client_id']);

        $this->assertSame($created['client']['client_id'], $client['client_id']);
        $this->assertSame('Test confidential client', $client['name']);
    }

    public function test_getClient_failsWith404ForUnknownClient()
    {
        $this->expectException(\Piwik\Exception\ThingNotFoundException::class);
        $this->expectExceptionCode(404);

        $this->api->getClient(str_repeat('a', 32));
    }

    public function testSetClientActiveFailsWith404ForUnknownClient()
    {
        $this->expectException(\Piwik\Exception\ThingNotFoundException::class);
        $this->expectExceptionCode(404);
        $this->expectExceptionMessage(Piwik::translate('OAuth2_ClientNotFound'));

        $this->api->setClientActive(str_repeat('a', 32), '1');
    }

    public function testUpdateClientFailsWith404ForUnknownClient()
    {
        $this->expectException(\Piwik\Exception\ThingNotFoundException::class);
        $this->expectExceptionCode(404);
        $this->expectExceptionMessage(Piwik::translate('OAuth2_ClientNotFound'));

        $this->api->updateClient(
            str_repeat('a', 32),
            'Updated client',
            ['authorization_code'],
            'matomo:read',
            ['https://updated.example/callback'],
            '',
            'confidential',
            '1',
            Fixture::ADMIN_USER_PASSWORD
        );
    }

    public function testRotateSecretFailsWith400ForPublicClient()
    {
        $result = $this->api->createClient(
            'Test public client',
            ['authorization_code'],
            'matomo:read',
            ['https://public-client.example/callback'],
            '',
            'public',
            '1',
            Fixture::ADMIN_USER_PASSWORD
        );

        $this->expectException(\Piwik\Http\BadRequestException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage(Piwik::translate('OAuth2_InvalidClientToRotateSecretExceptionMessage'));

        $this->api->rotateSecret($result['client']['client_id'], Fixture::ADMIN_USER_PASSWORD);
    }

    public function test_getClient_failsWith400ForMalformedClientId()
    {
        $this->expectException(\Piwik\Http\BadRequestException::class);
        $this->expectExceptionCode(400);

        $this->api->getClient('not-a-client-id');
    }

    public function test_getScopes_returnsConfiguredScopesForSuperUsers()
    {
        $this->assertSame(
            [
                'matomo:read' => 'Matomo read level access',
                'matomo:write' => 'Matomo write level access',
                'matomo:admin' => 'Matomo admin level access',
            ],
            $this->api->getScopes()
        );
    }

    public function test_createClient_returnsSecretOnceForConfidentialClients()
    {
        $result = $this->createConfidentialClient();

        $this->assertSame('confidential', $result['client']['type']);
        $this->assertNotEmpty($result['secret']);
        $this->assertTrue(
            $this->clientRepository->validateClient(
                $result['client']['client_id'],
                $result['secret'],
                'authorization_code'
            )
        );
    }

    public function test_createClient_doesNotReturnSecretForPublicClients()
    {
        $result = $this->api->createClient(
            'Test public client',
            ['authorization_code', 'refresh_token'],
            'matomo:read',
            ['https://public-client.example/callback'],
            'Public client description',
            'public',
            '1',
            Fixture::ADMIN_USER_PASSWORD
        );

        $stored = $this->clientModel->find($result['client']['client_id']);

        $this->assertSame('public', $result['client']['type']);
        $this->assertNull($result['secret']);
        $this->assertNotNull($stored);
        $this->assertNull($stored['secret_hash']);
    }

    public function test_createClient_rejectsPublicClientCredentialsGrant()
    {
        $this->expectException(\Piwik\Http\BadRequestException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage('Public clients cannot use the client_credentials grant type');

        $this->api->createClient(
            'Invalid public client',
            ['client_credentials'],
            'matomo:read',
            [],
            '',
            'public',
            '1',
            Fixture::ADMIN_USER_PASSWORD
        );
    }

    /**
     * @dataProvider getInvalidRedirectUris
     */
    public function test_createClient_rejectsInvalidRedirectUris($redirectUris)
    {
        $this->expectException(\Piwik\Http\BadRequestException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage('Invalid redirect_uri');

        $this->api->createClient(
            'Invalid redirect client',
            ['authorization_code', 'refresh_token'],
            'matomo:read',
            $redirectUris,
            'Invalid redirect test',
            'confidential',
            '1',
            Fixture::ADMIN_USER_PASSWORD
        );
    }

    /**
     * @dataProvider getEmptyGrantTypes
     */
    public function test_createClient_rejectsEmptyGrantTypes(array $grantTypes)
    {
        $this->expectException(\Piwik\Http\BadRequestException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage(Piwik::translate('OAuth2_GrantTypeRequired'));

        $this->api->createClient(
            'No grant client',
            $grantTypes,
            'matomo:read',
            ['https://client.example/callback'],
            '',
            'confidential',
            '1',
            Fixture::ADMIN_USER_PASSWORD
        );
    }

    /**
     * @dataProvider getEmptyGrantTypes
     */
    public function test_updateClient_rejectsEmptyGrantTypes(array $grantTypes)
    {
        $result = $this->createConfidentialClient();
        $clientId = $result['client']['client_id'];

        try {
            $this->api->updateClient(
                $clientId,
                'No grant client',
                $grantTypes,
                'matomo:read',
                ['https://client.example/callback'],
                '',
                'confidential',
                '1',
                Fixture::ADMIN_USER_PASSWORD
            );
            $this->fail('Expected an exception for empty grant types');
        } catch (\Piwik\Http\BadRequestException $e) {
            $this->assertSame(Piwik::translate('OAuth2_GrantTypeRequired'), $e->getMessage());
        }

        $this->assertSame(
            ['authorization_code', 'refresh_token'],
            $this->clientModel->find($clientId)['grant_types']
        );
        $this->assertTrue(
            $this->clientRepository->validateClient($clientId, $result['secret'], 'authorization_code')
        );
    }

    public function getEmptyGrantTypes(): array
    {
        return [
            'empty array' => [[]],
            'blank values' => [['', ' ']],
        ];
    }

    /**
     * @dataProvider getEmptyGrantTypes
     */
    public function test_clientManagerCreate_rejectsEmptyGrantTypes(array $grantTypes)
    {
        $this->expectException(\Piwik\Http\BadRequestException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage('At least one grant type is required');

        StaticContainer::get(ClientManager::class)->create([
            'name' => 'No grant client',
            'redirect_uris' => ['https://client.example/callback'],
            'grant_types' => $grantTypes,
            'scopes' => ['matomo:read'],
            'type' => 'confidential',
            'active' => true,
        ], Fixture::ADMIN_USER_LOGIN);
    }

    /**
     * @dataProvider getEmptyGrantTypes
     */
    public function test_clientManagerUpdate_rejectsEmptyGrantTypes(array $grantTypes)
    {
        $result = $this->createConfidentialClient();
        $clientId = $result['client']['client_id'];

        try {
            StaticContainer::get(ClientManager::class)->update($clientId, [
                'name' => 'No grant client',
                'redirect_uris' => ['https://client.example/callback'],
                'grant_types' => $grantTypes,
                'scopes' => ['matomo:read'],
                'type' => 'confidential',
                'active' => true,
            ]);
            $this->fail('Expected an exception for empty grant types');
        } catch (\Piwik\Http\BadRequestException $e) {
            $this->assertSame('At least one grant type is required', $e->getMessage());
        }

        $this->assertSame(
            ['authorization_code', 'refresh_token'],
            $this->clientModel->find($clientId)['grant_types']
        );
    }

    /**
     * @dataProvider getStoredEmptyGrantTypes
     */
    public function test_clientWithStoredEmptyGrantTypes_isNotAllowedAnyGrant(?string $storedGrantTypes)
    {
        $result = $this->createConfidentialClient();
        $clientId = $result['client']['client_id'];

        Db::query(
            'UPDATE ' . Common::prefixTable('oauth2_client') . ' SET grant_types = ? WHERE client_id = ?',
            [$storedGrantTypes, $clientId]
        );

        $clientEntity = $this->clientRepository->getClientEntity($clientId);
        $this->assertNotNull($clientEntity);

        foreach (['authorization_code', 'client_credentials', 'refresh_token'] as $grantType) {
            $this->assertFalse(
                $this->clientRepository->validateClient($clientId, $result['secret'], $grantType),
                $grantType
            );
            $this->assertFalse($clientEntity->supportsGrantType($grantType), $grantType);
        }
    }

    public function getStoredEmptyGrantTypes(): array
    {
        return [
            'empty json array' => ['[]'],
            'blank values' => ['["", " "]'],
            'empty string' => [''],
            'null' => [null],
        ];
    }

    public function test_createClient_allowsRedirectUriWithUrlInQueryString()
    {
        $result = $this->api->createClient(
            'Valid redirect client',
            ['authorization_code', 'refresh_token'],
            'matomo:read',
            ['https://example.com/callback?redirect=https://other.example/path'],
            'Valid redirect test',
            'confidential',
            '1',
            Fixture::ADMIN_USER_PASSWORD
        );

        $this->assertSame(
            ['https://example.com/callback?redirect=https://other.example/path'],
            $result['client']['redirect_uris']
        );
    }

    public function test_rotateSecret_invalidatesPreviousSecret()
    {
        $result = $this->createConfidentialClient();

        $rotated = $this->api->rotateSecret($result['client']['client_id'], Fixture::ADMIN_USER_PASSWORD);

        $this->assertSame($result['client']['client_id'], $rotated['client_id']);
        $this->assertNotSame($result['secret'], $rotated['secret']);
        $this->assertFalse(
            $this->clientRepository->validateClient(
                $result['client']['client_id'],
                $result['secret'],
                'authorization_code'
            )
        );
        $this->assertTrue(
            $this->clientRepository->validateClient(
                $result['client']['client_id'],
                $rotated['secret'],
                'authorization_code'
            )
        );
    }

    public function test_deleteClient_removesPersistedClient()
    {
        $result = $this->createConfidentialClient();

        $deleted = $this->api->deleteClient($result['client']['client_id'], Fixture::ADMIN_USER_PASSWORD);

        $this->assertSame(['deleted' => true], $deleted);
        $this->assertNull($this->clientModel->find($result['client']['client_id']));
    }

    public function testDeleteClientFailsWith404ForUnknownClient()
    {
        $this->expectException(\Piwik\Exception\ThingNotFoundException::class);
        $this->expectExceptionCode(404);

        $this->api->deleteClient(str_repeat('a', 32), Fixture::ADMIN_USER_PASSWORD);
    }

    public function test_setClientActive_updatesPersistedClientStatus()
    {
        $result = $this->createConfidentialClient();

        $paused = $this->api->setClientActive($result['client']['client_id'], '0');
        $this->assertFalse($paused['client']['active']);

        $resumed = $this->api->setClientActive($result['client']['client_id'], '1');
        $this->assertTrue($resumed['client']['active']);
    }

    public function test_updateClient_updatesPersistedClient()
    {
        $result = $this->createConfidentialClient();

        $updated = $this->api->updateClient(
            $result['client']['client_id'],
            'Updated client',
            ['authorization_code', 'refresh_token'],
            'matomo:write',
            ['https://updated.example/callback'],
            'Updated description',
            'confidential',
            '0',
            Fixture::ADMIN_USER_PASSWORD
        );

        $this->assertSame('Updated client', $updated['client']['name']);
        $this->assertSame('Updated description', $updated['client']['description']);
        $this->assertSame(['matomo:write'], $updated['client']['scopes']);
        $this->assertSame(['https://updated.example/callback'], $updated['client']['redirect_uris']);
        $this->assertFalse($updated['client']['active']);
        $this->assertNull($updated['secret']);
    }

    public function test_updateClient_preservesExistingOwnerWhenEditedByAnotherSuperUser()
    {
        $result = $this->createConfidentialClient();
        $this->createSuperUser('otherSuperUser');

        FakeAccess::clearAccess(true, [], [], 'otherSuperUser');

        $updated = $this->api->updateClient(
            $result['client']['client_id'],
            'Updated client',
            ['authorization_code', 'refresh_token'],
            'matomo:write',
            ['https://updated.example/callback'],
            'Updated description',
            'confidential',
            '1',
            'test-password'
        );

        $this->assertSame(Fixture::ADMIN_USER_LOGIN, $updated['client']['owner_login']);
        $this->assertSame(
            Fixture::ADMIN_USER_LOGIN,
            $this->clientModel->find($result['client']['client_id'])['owner_login']
        );
    }

    public function test_updateClient_generatesSecretWhenChangingPublicClientToConfidential()
    {
        $result = $this->api->createClient(
            'Test public client',
            ['authorization_code', 'refresh_token'],
            'matomo:read',
            ['https://public-client.example/callback'],
            'Public client description',
            'public',
            '1',
            Fixture::ADMIN_USER_PASSWORD
        );

        $updated = $this->api->updateClient(
            $result['client']['client_id'],
            'Updated public client',
            ['authorization_code', 'refresh_token'],
            'matomo:read',
            ['https://public-client.example/callback'],
            'Updated public client description',
            'confidential',
            '1',
            Fixture::ADMIN_USER_PASSWORD
        );

        $this->assertSame('confidential', $updated['client']['type']);
        $this->assertNotEmpty($updated['secret']);
        $this->assertTrue(
            $this->clientRepository->validateClient(
                $result['client']['client_id'],
                $updated['secret'],
                'authorization_code'
            )
        );
    }

    public function test_updateClient_clearsSecretWhenChangingConfidentialClientToPublic()
    {
        $result = $this->createConfidentialClient();

        $updated = $this->api->updateClient(
            $result['client']['client_id'],
            'Now public client',
            ['authorization_code', 'refresh_token'],
            'matomo:read',
            ['https://client.example/callback'],
            'Now public client description',
            'public',
            '1',
            Fixture::ADMIN_USER_PASSWORD
        );

        $stored = $this->clientModel->find($result['client']['client_id']);

        $this->assertSame('public', $updated['client']['type']);
        $this->assertNull($updated['secret']);
        $this->assertNotNull($stored);
        $this->assertNull($stored['secret_hash']);
    }

    public function provideContainerConfig()
    {
        return [
            'Piwik\Access' => new FakeAccess(),
        ];
    }

    private function setSuperUser(): void
    {
        FakeAccess::clearAccess(true);
    }

    public function getInvalidRedirectUris(): array
    {
        return [
            ["https://example.com/callback\thttps://example.com/other"],
            ["https://example.com/callback https://example.com/other"],
            ["https://example.com/callback\\t"],
            ["https://example.com/callback\\n"],
            ["https://example.com/callbackhttps://example.org/other"],
            ["https://example.com/callback,https://example.org/other"],
            [" https://example.com/callback"],
            ["https://example.com/callback "],
            [["https://example.com/callback\t"]],
            [["https://example.com/callback\\t"]],
            [["https://example.com/callback https://example.com/other"]],
            [["https://example.com/callbackhttps://example.org/other"]],
        ];
    }

    private function setRegularUser(): void
    {
        FakeAccess::clearAccess(false);
        FakeAccess::$identity = 'regularUser';
        FakeAccess::$idSitesView = [1];
    }

    private function createConfidentialClient(): array
    {
        return $this->api->createClient(
            'Test confidential client',
            ['authorization_code', 'refresh_token'],
            'matomo:read',
            ['https://client.example/callback'],
            'Confidential client description',
            'confidential',
            '1',
            Fixture::ADMIN_USER_PASSWORD
        );
    }

    private function createSuperUser(string $login): void
    {
        $userModel = new UserModel();
        $passwordHelper = new Password();
        $hashedPassword = $passwordHelper->hash(UsersManager::getPasswordHash('test-password'));

        if (empty($userModel->getUser($login))) {
            $userModel->addUser($login, $hashedPassword, $login . '@example.org', Date::now()->getDatetime());
        } else {
            $userModel->updateUser($login, $hashedPassword, $login . '@example.org');
        }

        $userModel->setSuperUserAccess($login, true);
    }

    private function storeMetadataDocumentClient(): string
    {
        $clientId = 'https://connector.example/oauth/client.json';
        $this->clientModel->addMetadataDocumentClient(
            $clientId,
            'Test Connector',
            ['https://connector.example/callback'],
            ['authorization_code', 'refresh_token'],
            ['matomo:admin'],
            Date::now()->getDatetime(),
            Date::now()->addHour(1)->getDatetime()
        );

        return $clientId;
    }
}

APITest::$fixture = new OAuth2Fixture();
