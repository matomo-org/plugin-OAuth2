<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\OAuth2\tests\Integration;

use Matomo\Dependencies\OAuth2\Nyholm\Psr7\Response;
use Matomo\Dependencies\OAuth2\Nyholm\Psr7\ServerRequest;
use Piwik\Auth\Password;
use Piwik\Cache;
use Piwik\Common;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Db;
use Piwik\NoAccessException;
use Piwik\Piwik;
use Piwik\Plugins\OAuth2\API;
use Piwik\Plugins\OAuth2\Auth\Oauth2Auth;
use Piwik\Plugins\OAuth2\Auth\ResourceServerAuthenticator;
use Piwik\Plugins\OAuth2\Controller;
use Piwik\Plugins\OAuth2\Model\ClientModel;
use Piwik\Plugins\OAuth2\Service\CimdDocumentFetcher;
use Piwik\Plugins\OAuth2\Service\ServerFactory;
use Piwik\Plugins\OAuth2\SystemSettings;
use Piwik\Plugins\OAuth2\tests\Fixtures\OAuth2Fixture;
use Piwik\Plugins\OAuth2\tests\Framework\FakeCimdDocumentFetcher;
use Piwik\Plugins\OAuth2\tests\Framework\OAuth2TestKeys;
use Piwik\Plugins\UsersManager\API as UsersManagerAPI;
use Piwik\Plugins\UsersManager\Model as UserModel;
use Piwik\Plugins\UsersManager\UsersManager;
use Piwik\Session\SessionFingerprint;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;

/**
 * @group OAuth2
 * @group CimdClient
 * @group Plugins
 */
class CimdAuthorizeTest extends \Piwik\Tests\Framework\TestCase\IntegrationTestCase
{
    public static $fixture = null;

    private const CLIENT_ID = CimdClientTest::CLIENT_ID;
    private const REDIRECT_URI = CimdClientTest::REDIRECT_URI;
    private const ISSUER = 'https://matomo.example';
    private const USER_LOGIN = 'cimd_token_user';

    private SystemSettings $settings;
    private string $codeVerifier;

    private array $backupGet;
    private array $backupPost;
    private array $backupRequest;
    private array $backupServer;
    private ?array $backupSession;

    public function setUp(): void
    {
        parent::setUp();

        OAuth2TestKeys::install();
        FakeAccess::clearAccess(true);
        FakeCimdDocumentFetcher::reset();
        Cache::getLazyCache()->flushAll();

        $this->backupGet = $_GET;
        $this->backupPost = $_POST;
        $this->backupRequest = $_REQUEST;
        $this->backupServer = $_SERVER;
        $this->backupSession = $_SESSION ?? null;

        Config::getInstance()->General['enable_trusted_host_check'] = 0;
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'matomo.example';
        $_SERVER['REQUEST_URI'] = '/index.php';
        $_SERVER['SCRIPT_NAME'] = '/index.php';

        $this->signInThroughSession(FakeAccess::$identity);

        $this->settings = StaticContainer::get(SystemSettings::class);
        $this->settings->enableClientMetadataDocuments->setValue(true);
        $this->settings->clientMetadataDocumentHosts->setValue(['connector.example']);

        $this->codeVerifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, CimdClientTest::makeDocument());
    }

    public function tearDown(): void
    {
        $_GET = $this->backupGet;
        $_POST = $this->backupPost;
        $_REQUEST = $this->backupRequest;
        $_SERVER = $this->backupServer;

        if ($this->backupSession === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->backupSession;
        }

        Common::$headersSentInTests = [];
        Fixture::resetTranslations();

        parent::tearDown();
    }

    public function test_get_showsTheConsentScreenWithTheHostAndStoresNothing()
    {
        $html = $this->requestAuthorize($this->authorizeQuery());

        $this->assertStringContainsString('Test Connector', $html);
        $this->assertStringContainsString('class="client-host"', $html);
        $this->assertStringContainsString(Piwik::translate('OAuth2_AuthorizeClientHost', 'connector.example'), $html);
        $this->assertNull($this->getClientModel()->find(self::CLIENT_ID));
    }

    public function test_get_escapesMarkupFromTheDocument()
    {
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, CimdClientTest::makeDocument(self::CLIENT_ID, [
            'client_name' => '<img src=x onerror=alert(1)>"\'&',
        ]));

        $html = $this->requestAuthorize($this->authorizeQuery());

        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
    }

    /**
     * @dataProvider getRoles
     */
    public function test_get_offersTheScopesTheUserCanGrantBelowSuperUser(array $access, array $expectedScopes)
    {
        $this->settings->defaultScopes->setValue(['matomo:read', 'matomo:write', 'matomo:admin', 'matomo:superuser']);
        FakeAccess::clearAccess(...$access);
        $this->signInThroughSession(FakeAccess::$identity);

        $html = $this->requestAuthorize($this->authorizeQuery(''));

        preg_match_all('/name="selected_scope"[^>]*value="([^"]+)"|value="([^"]+)"[^>]*name="selected_scope"/', $html, $matches);
        $offered = array_values(array_filter(array_merge($matches[1], $matches[2])));

        $this->assertSame($expectedScopes, $offered);
    }

    public function getRoles(): array
    {
        return [
            'super user' => [[true], ['matomo:read', 'matomo:write', 'matomo:admin']],
            'admin' => [[false, [1], [], 'adminUserLogin'], ['matomo:read', 'matomo:write', 'matomo:admin']],
            'write' => [[false, [], [], 'writeUserLogin', [1]], ['matomo:read', 'matomo:write']],
            'view' => [[false, [], [1], 'viewUserLogin'], ['matomo:read']],
        ];
    }

    public function test_get_userWithoutAccessToAnySiteGetsNoConsentScreen()
    {
        FakeAccess::clearAccess(false, [], [], 'noAccessUserLogin');
        $this->signInThroughSession(FakeAccess::$identity);

        $html = $this->requestAuthorize($this->authorizeQuery());

        $this->assertStringNotContainsString('name="selected_scope"', $html);
        $this->assertNull($this->getClientModel()->find(self::CLIENT_ID));
    }

    public function test_get_anonymousUserTriggersNoFetch()
    {
        FakeAccess::clearAccess(false, [], [], 'anonymous');

        try {
            $this->requestAuthorize($this->authorizeQuery());
            $this->fail('expected the anonymous user to be refused');
        } catch (NoAccessException $e) {
            $this->assertSame([], FakeCimdDocumentFetcher::$requests);
        }
    }

    public function test_get_showsAnErrorInsteadOfRedirectingForARejectedClient()
    {
        $this->settings->clientMetadataDocumentHosts->setValue(['other.example']);

        $html = $this->requestAuthorize($this->authorizeQuery());

        $this->assertSame(Piwik::translate('OAuth2_ClientMetadataDocumentRejected'), $html);
        $this->assertArrayNotHasKey('Location', Common::$headersSentInTests);
        $this->assertSame([], FakeCimdDocumentFetcher::$requests);
    }

    public function test_get_showsAnErrorForADocumentThatCannotBeLoaded()
    {
        FakeCimdDocumentFetcher::fail(self::CLIENT_ID, new \Exception('timeout'));

        $html = $this->requestAuthorize($this->authorizeQuery());

        $this->assertSame(Piwik::translate('OAuth2_ClientMetadataDocumentUnavailable'), $html);
        $this->assertArrayNotHasKey('Location', Common::$headersSentInTests);
    }

    public function test_get_doesNotFetchAgainRightAfterAFailedFetch()
    {
        FakeCimdDocumentFetcher::fail(self::CLIENT_ID, new \Exception('timeout'));

        $this->requestAuthorize($this->authorizeQuery());
        $html = $this->requestAuthorize($this->authorizeQuery());

        $this->assertSame(Piwik::translate('OAuth2_ClientMetadataDocumentUnavailable'), $html);
        $this->assertSame([self::CLIENT_ID], FakeCimdDocumentFetcher::$requests);
    }

    public function test_get_rejectsARedirectUriTheDocumentDoesNotList()
    {
        $query = $this->authorizeQuery();
        $query['redirect_uri'] = 'https://attacker.example/callback';

        $this->requestAuthorize($query);

        $this->assertArrayNotHasKey('Location', Common::$headersSentInTests);
        $this->assertNull($this->getClientModel()->find(self::CLIENT_ID));
    }

    public function test_get_showsAnErrorInsteadOfRedirectingForAnInvalidRequest()
    {
        $html = $this->requestAuthorize($this->authorizeQuery('unknown'));

        $this->assertSame(Piwik::translate('OAuth2_InvalidAuthorizationRequest'), $html);
        $this->assertArrayNotHasKey('Location', Common::$headersSentInTests);
    }

    public function test_get_showsAnErrorInsteadOfRedirectingForAStoredClientIdWithSurroundingSpaces()
    {
        $this->authorizeAndExchange();

        $query = $this->authorizeQuery('unknown');
        $query['client_id'] = ' ' . self::CLIENT_ID . ' ';
        $html = $this->requestAuthorize($query);

        $this->assertSame(Piwik::translate('OAuth2_InvalidAuthorizationRequest'), $html);
        $this->assertArrayNotHasKey('Location', Common::$headersSentInTests);
    }

    public function test_get_showsAnErrorInsteadOfRedirectingForAStoredClientIdFromBasicAuth()
    {
        $this->authorizeAndExchange();

        $query = $this->authorizeQuery('unknown');
        $query['client_id'] = '';
        $_SERVER['PHP_AUTH_USER'] = self::CLIENT_ID;
        $html = $this->requestAuthorize($query);

        $this->assertSame(Piwik::translate('OAuth2_InvalidAuthorizationRequest'), $html);
        $this->assertArrayNotHasKey('Location', Common::$headersSentInTests);
    }

    public function test_post_deny_storesNoClientAndRedirectsWithTheIssuer()
    {
        $this->requestAuthorize($this->authorizeQuery(), $this->consentForm('deny'));

        $redirect = $this->getRedirectParams();
        $this->assertSame('access_denied', $redirect['error']);
        $this->assertSame(self::ISSUER, $redirect['iss']);
        $this->assertNull($this->getClientModel()->find(self::CLIENT_ID));
    }

    public function test_fullFlow_issuesTokensThatActAsTheConsentingUser()
    {
        $events = new \ArrayObject();
        Piwik::addAction('OAuth2.addCimdClient.end', function ($data) use ($events) {
            $events[] = $data;
        });

        $tokens = $this->authorizeAndExchange();

        $this->assertCount(1, $events);
        $this->assertSame(ClientModel::TYPE_METADATA_DOCUMENT, $this->getClientModel()->find(self::CLIENT_ID)['type']);
        $this->assertNotEmpty($tokens['refresh_token']);

        $auth = $this->authenticateWithToken($tokens['access_token']);
        $this->assertInstanceOf(Oauth2Auth::class, $auth);
        $this->assertSame(FakeAccess::$identity, $auth->getLogin());

        // the refresh grant uses the stored client, without fetching the document again
        $fetches = count(FakeCimdDocumentFetcher::$requests);
        $refreshed = $this->refresh($tokens['refresh_token']);
        $this->assertNotEmpty($refreshed['access_token']);
        $this->assertCount($fetches, FakeCimdDocumentFetcher::$requests);
    }

    public function test_tokens_areRejectedWhenTamperedWithOrRevoked()
    {
        $tokens = $this->authorizeAndExchange();
        [$header, $payload, $signature] = explode('.', $tokens['access_token']);

        $this->assertNull($this->authenticateWithToken($header . '.' . $payload . '.' . strrev($signature)));

        StaticContainer::get(\Piwik\Plugins\OAuth2\Model\AccessTokenModel::class)->revokeByClient(self::CLIENT_ID);

        $this->assertNull($this->authenticateWithToken($tokens['access_token']));
    }

    public function test_tokens_stopWorkingWhenTheSettingIsTurnedOff()
    {
        $tokens = $this->authorizeAndExchange();

        $this->settings->enableClientMetadataDocuments->setValue(false);

        $this->assertNull($this->authenticateWithToken($tokens['access_token']));
    }

    public function test_tokens_stopWorkingWhenTheHostLeavesTheAllowlist()
    {
        $tokens = $this->authorizeAndExchange();

        $this->settings->clientMetadataDocumentHosts->setValue(['other.example']);

        $this->assertNull($this->authenticateWithToken($tokens['access_token']));
    }

    public function test_tokens_stopWorkingWhenTheAllowlistIsEmptied()
    {
        $tokens = $this->authorizeAndExchange();

        $this->settings->enableClientMetadataDocuments->setValue(false);
        $this->settings->clientMetadataDocumentHosts->setValue([]);
        $this->settings->enableClientMetadataDocuments->setValue(true);

        $this->assertNull($this->authenticateWithToken($tokens['access_token']));
    }

    public function test_tokens_stopWorkingWhenTheClientIsPausedAndAgainWhenResumed()
    {
        $tokens = $this->authorizeAndExchange();

        API::getInstance()->setClientActive(self::CLIENT_ID, '0');
        $this->assertNull($this->authenticateWithToken($tokens['access_token']));

        API::getInstance()->setClientActive(self::CLIENT_ID, '1');
        $this->assertInstanceOf(Oauth2Auth::class, $this->authenticateWithToken($tokens['access_token']));
    }

    public function test_deletedClient_losesItsTokensAndIsAddedAgainOnTheNextConsent()
    {
        $tokens = $this->authorizeAndExchange();

        StaticContainer::get(\Piwik\Plugins\OAuth2\Service\ClientManager::class)->delete(self::CLIENT_ID);

        $this->assertNull($this->authenticateWithToken($tokens['access_token']));
        $this->assertNull($this->getClientModel()->find(self::CLIENT_ID));

        $this->authorizeAndExchange();
        $this->assertNotNull($this->getClientModel()->find(self::CLIENT_ID));
    }

    public function test_deletedClient_tokenStoredDuringTheDeleteStaysInvalidAfterTheNextConsent()
    {
        $tokens = $this->authorizeAndExchange();
        $table = Common::prefixTable('oauth2_access_token');
        $row = Db::fetchRow('SELECT * FROM ' . $table . ' WHERE client_id = ?', [self::CLIENT_ID]);

        StaticContainer::get(\Piwik\Plugins\OAuth2\Service\ClientManager::class)->delete(self::CLIENT_ID);
        Db::query(
            'INSERT INTO ' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES (' . Common::getSqlStringFieldsArray($row) . ')',
            array_values($row)
        );

        $newTokens = $this->authorizeAndExchange();

        $this->assertNull($this->authenticateWithToken($tokens['access_token']));
        $this->assertInstanceOf(Oauth2Auth::class, $this->authenticateWithToken($newTokens['access_token']));
    }

    /**
     * @dataProvider getLoopbackRedirectUris
     */
    public function test_get_acceptsAnyPortOfALoopbackAddress(string $documentUri, string $requestedUri, bool $isAccepted)
    {
        FakeCimdDocumentFetcher::serveDocument(
            self::CLIENT_ID,
            CimdClientTest::makeDocument(self::CLIENT_ID, ['redirect_uris' => [$documentUri]])
        );

        $html = $this->requestAuthorize(array_merge($this->authorizeQuery(), ['redirect_uri' => $requestedUri]));

        $this->assertSame($isAccepted, strpos($html, 'name="nonce"') !== false);
    }

    public function getLoopbackRedirectUris(): array
    {
        return [
            'IPv4' => ['http://127.0.0.1/callback', 'http://127.0.0.1:49152/callback', true],
            'IPv6' => ['http://[::1]/callback', 'http://[::1]:49152/callback', true],
            'other path' => ['http://127.0.0.1/callback', 'http://127.0.0.1:49152/other', false],
            'localhost' => ['http://localhost/callback', 'http://localhost:49152/callback', true],
            'localhost with another registered port' => ['http://localhost:3000/callback?a=1', 'http://localhost:49152/callback?a=1', true],
            'localhost without a port' => ['http://localhost:3000/callback', 'http://localhost/callback', true],
            'localhost, other path' => ['http://localhost/callback', 'http://localhost:49152/other', false],
            'localhost, other query' => ['http://localhost/callback', 'http://localhost:49152/callback?a=1', false],
            'localhost, https' => ['http://localhost/callback', 'https://localhost:49152/callback', false],
            'localhost, fragment' => ['http://localhost/callback', 'http://localhost:49152/callback#a', false],
            'localhost, port that is not a number' => ['http://localhost/callback', 'http://localhost:a/callback', false],
            'localhost, port out of range' => ['http://localhost/callback', 'http://localhost:99999/callback', false],
            'host that starts with localhost' => ['http://localhost/callback', 'http://localhost.example:49152/callback', false],
            'localhost as user info' => ['http://localhost/callback', 'http://localhost:49152@connector.example/callback', false],
            'localhost for a listed IP address' => ['http://127.0.0.1/callback', 'http://localhost:49152/callback', false],
        ];
    }

    public function test_get_requiresTheExactPortOfLocalhostForAClientCreatedInMatomo()
    {
        $client = $this->getClientModel()->create([
            'name' => 'Public client',
            'redirect_uris' => ['http://localhost:3000/callback'],
            'grant_types' => ['authorization_code'],
            'scopes' => ['matomo:read'],
            'type' => 'public',
            'active' => true,
            'owner_login' => self::USER_LOGIN,
        ]);
        $this->createUser(self::USER_LOGIN);
        $query = array_merge($this->authorizeQuery(), ['client_id' => $client['client_id']]);

        $exact = $this->requestAuthorize(array_merge($query, ['redirect_uri' => 'http://localhost:3000/callback']));
        $otherPort = $this->requestAuthorize(array_merge($query, ['redirect_uri' => 'http://localhost:49152/callback']));

        $this->assertStringContainsString('name="nonce"', $exact);
        $this->assertStringNotContainsString('client-redirect', $exact);
        $this->assertStringNotContainsString('name="nonce"', $otherPort);
    }

    public function test_fullFlow_worksWithALocalhostRedirectOnARandomPort()
    {
        $redirectUri = 'http://localhost:49152/callback';
        $this->serveLocalClient();
        $query = array_merge($this->authorizeQuery(), ['redirect_uri' => $redirectUri]);
        $html = $this->requestAuthorize($query);
        $this->assertSame(1, preg_match('/name="nonce" value="([^"]+)"/', $html, $matches));

        $this->requestAuthorize($query, ['decision' => 'allow', 'nonce' => $matches[1], 'selected_scope' => 'matomo:read']);

        $location = trim(Common::$headersSentInTests['Location'] ?? '');
        $this->assertStringStartsWith($redirectUri . '?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
        $response = $this->requestToken([
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_ID,
            'code' => $params['code'],
            'redirect_uri' => $redirectUri,
            'code_verifier' => $this->codeVerifier,
        ]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    public function test_get_showsTheRedirectHost()
    {
        Fixture::loadAllTranslations();
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, CimdClientTest::makeDocument(self::CLIENT_ID, [
            'redirect_uris' => ['https://callback.example/callback'],
        ]));
        $query = $this->authorizeQuery();
        $expected = Piwik::translate('OAuth2_AuthorizeRedirectHost', 'callback.example');

        $html = $this->requestAuthorize(array_merge($query, ['redirect_uri' => 'https://callback.example/callback']));
        $this->assertStringContainsString($expected, $html);
        $this->assertStringNotContainsString('client-redirect-warning', $html);

        // the only listed URI is used when the request has none
        unset($query['redirect_uri']);
        $this->assertStringContainsString($expected, $this->requestAuthorize($query));
    }

    /**
     * @dataProvider getLocalRedirectUris
     */
    public function test_get_warnsAboutALocalRedirectHost(string $redirectUri, string $expectedHost)
    {
        Fixture::loadAllTranslations();
        $this->serveLocalClient();

        $html = $this->requestAuthorize(array_merge($this->authorizeQuery(), ['redirect_uri' => $redirectUri]));

        $this->assertStringContainsString(Piwik::translate('OAuth2_AuthorizeRedirectHost', $expectedHost), $html);
        $this->assertStringContainsString('client-redirect-warning', $html);
    }

    public function getLocalRedirectUris(): array
    {
        return [
            ['http://localhost:49152/callback', 'localhost'],
            ['http://127.0.0.1:49152/callback', '127.0.0.1'],
            ['http://[::1]:49152/callback', '[::1]'],
        ];
    }

    public function test_refresh_worksAfterTheDocumentExpired()
    {
        $tokens = $this->authorizeAndExchange();
        $this->expireDocument();
        FakeCimdDocumentFetcher::$requests = [];

        $newTokens = $this->refresh($tokens['refresh_token']);

        $this->assertSame([self::CLIENT_ID], FakeCimdDocumentFetcher::$requests);
        $this->assertInstanceOf(Oauth2Auth::class, $this->authenticateWithToken($newTokens['access_token']));
    }

    /**
     * @dataProvider getUnavailableDocuments
     */
    public function test_tokenEndpoint_answersAnUnavailableDocumentWithServiceUnavailableAndKeepsTheCredentials(int $status, string $body, bool $isRedirected = false)
    {
        $tokens = $this->authorizeAndExchange();
        $code = $this->authorize();
        $this->expireDocument();
        FakeCimdDocumentFetcher::serve(self::CLIENT_ID, $status, $body);
        FakeCimdDocumentFetcher::$responses[self::CLIENT_ID]['redirected'] = $isRedirected;

        $refreshResponse = $this->requestToken([
            'grant_type' => 'refresh_token',
            'client_id' => self::CLIENT_ID,
            'refresh_token' => $tokens['refresh_token'],
        ]);
        $codeResponse = $this->requestToken([
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_ID,
            'code' => $code,
            'redirect_uri' => self::REDIRECT_URI,
            'code_verifier' => $this->codeVerifier,
        ]);

        foreach ([$refreshResponse, $codeResponse] as $response) {
            $this->assertSame(503, $response->getStatusCode(), (string) $response->getBody());
            $this->assertSame('temporarily_unavailable', json_decode((string) $response->getBody(), true)['error']);
        }

        Cache::getLazyCache()->flushAll();
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, CimdClientTest::makeDocument());
        $this->refresh($tokens['refresh_token']);
        $this->exchangeCode($code);
    }

    public function getUnavailableDocuments(): array
    {
        return [
            'forbidden' => [403, ''],
            'not found' => [404, ''],
            'server error' => [503, ''],
            'redirect' => [0, '', true],
            'page instead of a document' => [200, '<html></html>'],
        ];
    }

    public function test_refresh_isRejectedForGoodWhenTheDocumentNamesAnotherClient()
    {
        $tokens = $this->authorizeAndExchange();
        $this->expireDocument();
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, CimdClientTest::makeDocument('https://connector.example/other'));
        $request = ['grant_type' => 'refresh_token', 'client_id' => self::CLIENT_ID, 'refresh_token' => $tokens['refresh_token']];

        $this->assertSame(401, $this->requestToken($request)->getStatusCode());

        Cache::getLazyCache()->flushAll();
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, CimdClientTest::makeDocument());
        $this->assertSame(400, $this->requestToken($request)->getStatusCode());
    }

    public function test_authorize_isUnavailableUntilTheMetadataColumnsExist()
    {
        $table = Common::prefixTable('oauth2_client');
        Db::exec("ALTER TABLE $table DROP COLUMN metadata_fetched_at, DROP COLUMN metadata_expires_at");

        try {
            $html = $this->requestAuthorize($this->authorizeQuery());
        } finally {
            Db::exec("ALTER TABLE $table ADD COLUMN metadata_fetched_at DATETIME NULL, ADD COLUMN metadata_expires_at DATETIME NULL");
        }

        $this->assertSame(Piwik::translate('OAuth2_ClientMetadataDocumentUnavailable'), $html);
        $this->assertSame([], FakeCimdDocumentFetcher::$requests);
    }

    public function test_tokens_stopWorkingAndAreRemovedWhenTheUserIsDeleted()
    {
        $tokens = $this->authorizeAndExchangeAs(self::USER_LOGIN);

        FakeAccess::clearAccess(true);
        UsersManagerAPI::getInstance()->deleteUser(self::USER_LOGIN);

        $this->assertNull($this->authenticateWithToken($tokens['access_token']));
        $this->assertSame(400, $this->requestToken([
            'grant_type' => 'refresh_token',
            'client_id' => self::CLIENT_ID,
            'refresh_token' => $tokens['refresh_token'],
        ])->getStatusCode());
        $this->assertSame(0, (int) Db::fetchOne(
            'SELECT COUNT(*) FROM ' . Common::prefixTable('oauth2_access_token') . ' WHERE user_login = ?',
            [self::USER_LOGIN]
        ));
        $this->assertTrue($this->getClientModel()->find(self::CLIENT_ID)['active']);
    }

    public function test_tokens_stopWorkingWhenTheUserRowIsGoneWithoutTheCleanup()
    {
        $tokens = $this->authorizeAndExchangeAs(self::USER_LOGIN);

        Db::query('DELETE FROM ' . Common::prefixTable('user') . ' WHERE login = ?', [self::USER_LOGIN]);

        $this->assertNull($this->authenticateWithToken($tokens['access_token']));
    }

    public function test_authorizationCode_cannotBeUsedTwice()
    {
        $code = $this->authorize();
        $this->exchangeCode($code);

        $response = $this->requestToken([
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_ID,
            'code' => $code,
            'redirect_uri' => self::REDIRECT_URI,
            'code_verifier' => $this->codeVerifier,
        ]);

        $this->assertSame(400, $response->getStatusCode());
    }

    public function test_tokenEndpoint_rejectsAClientThatWasNeverAuthorized()
    {
        $response = $this->requestToken([
            'grant_type' => 'refresh_token',
            'client_id' => 'https://connector.example/never.json',
            'refresh_token' => 'x',
        ]);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame([], FakeCimdDocumentFetcher::$requests);
    }

    private function serveLocalClient(): void
    {
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, CimdClientTest::makeDocument(self::CLIENT_ID, [
            'redirect_uris' => ['http://localhost/callback', 'http://127.0.0.1/callback', 'http://[::1]/callback'],
        ]));
    }

    private function expireDocument(): void
    {
        Db::query(
            'UPDATE ' . Common::prefixTable('oauth2_client') . ' SET metadata_expires_at = ? WHERE client_id = ?',
            ['2020-01-01 00:00:00', self::CLIENT_ID]
        );
        Cache::getLazyCache()->flushAll();
    }

    private function authorizeAndExchangeAs(string $login): array
    {
        $this->createUser($login);
        FakeAccess::clearAccess(false, [], [1], $login);
        $this->signInThroughSession($login);

        $tokens = $this->authorizeAndExchange();
        $this->assertInstanceOf(Oauth2Auth::class, $this->authenticateWithToken($tokens['access_token']));

        return $tokens;
    }

    private function createUser(string $login): void
    {
        $userModel = new UserModel();
        if (empty($userModel->getUser($login))) {
            $password = (new Password())->hash(UsersManager::getPasswordHash('test-password'));
            $userModel->addUser($login, $password, $login . '@example.org', Date::now()->getDatetime());
        }
    }

    private function authorizeAndExchange(): array
    {
        return $this->exchangeCode($this->authorize());
    }

    private function authorize(): string
    {
        $this->requestAuthorize($this->authorizeQuery());
        $this->requestAuthorize($this->authorizeQuery(), $this->consentForm('allow'));

        $redirect = $this->getRedirectParams();
        $this->assertSame('test-state', $redirect['state']);
        $this->assertSame(self::ISSUER, $redirect['iss']);
        $this->assertNotEmpty($redirect['code']);

        return $redirect['code'];
    }

    private function exchangeCode(string $code): array
    {
        $response = $this->requestToken([
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_ID,
            'code' => $code,
            'redirect_uri' => self::REDIRECT_URI,
            'code_verifier' => $this->codeVerifier,
        ]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true);
    }

    private function refresh(string $refreshToken): array
    {
        $response = $this->requestToken([
            'grant_type' => 'refresh_token',
            'client_id' => self::CLIENT_ID,
            'refresh_token' => $refreshToken,
        ]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true);
    }

    private function requestToken(array $body): \Matomo\Dependencies\OAuth2\Psr\Http\Message\ResponseInterface
    {
        $server = StaticContainer::getContainer()->make(ServerFactory::class)->makeAuthorizationServer();

        try {
            return $server->respondToAccessTokenRequest(
                (new ServerRequest('POST', self::ISSUER . '/index.php?module=OAuth2&action=token'))->withParsedBody($body),
                new Response()
            );
        } catch (\Matomo\Dependencies\OAuth2\League\OAuth2\Server\Exception\OAuthServerException $e) {
            return $e->generateHttpResponse(new Response());
        }
    }

    private function authenticateWithToken(string $accessToken): ?Oauth2Auth
    {
        $previousAuth = StaticContainer::get('Piwik\Auth');
        StaticContainer::getContainer()->set('Piwik\Auth', null);
        StaticContainer::getContainer()->make(ResourceServerAuthenticator::class)->prepareAuthenticationFromToken($accessToken);

        $auth = StaticContainer::get('Piwik\Auth');
        StaticContainer::getContainer()->set('Piwik\Auth', $previousAuth);
        FakeAccess::clearAccess(true);

        return $auth instanceof Oauth2Auth ? $auth : null;
    }

    private function authorizeQuery(string $scope = 'matomo:read'): array
    {
        $query = [
            'module' => 'OAuth2',
            'action' => 'authorize',
            'response_type' => 'code',
            'client_id' => self::CLIENT_ID,
            'redirect_uri' => self::REDIRECT_URI,
            'state' => 'test-state',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->codeVerifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];

        if ($scope !== '') {
            $query['scope'] = $scope;
        }

        return $query;
    }

    private function consentForm(string $decision): array
    {
        $html = $this->requestAuthorize($this->authorizeQuery());
        $this->assertSame(1, preg_match('/name="nonce" value="([^"]+)"/', $html, $matches), 'consent screen should contain a nonce');

        return ['decision' => $decision, 'nonce' => $matches[1], 'selected_scope' => 'matomo:read'];
    }

    private function requestAuthorize(array $query, ?array $post = null): string
    {
        Common::$headersSentInTests = [];
        $_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
        $_GET = $query;
        $_POST = $post ?? [];
        $_REQUEST = array_merge($_POST, $_GET);

        // a new controller and services per request, as the server builds them for each request
        $controller = StaticContainer::getContainer()->make(Controller::class);

        ob_start();
        try {
            $result = $controller->authorize();
        } finally {
            $echoed = ob_get_clean();
        }

        return (string) ($result ?? $echoed);
    }

    private function getRedirectParams(): array
    {
        $location = trim(Common::$headersSentInTests['Location'] ?? '');
        $this->assertStringStartsWith(self::REDIRECT_URI . '?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $params);

        return $params;
    }

    private function signInThroughSession(string $login): void
    {
        $_SESSION[SessionFingerprint::USER_NAME_SESSION_VAR_NAME] = $login;
    }

    private function getClientModel(): ClientModel
    {
        return StaticContainer::get(ClientModel::class);
    }

    public function provideContainerConfig()
    {
        return [
            'Piwik\Access' => new FakeAccess(),
            CimdDocumentFetcher::class => \DI\autowire(FakeCimdDocumentFetcher::class),
        ];
    }
}

CimdAuthorizeTest::$fixture = new OAuth2Fixture();
