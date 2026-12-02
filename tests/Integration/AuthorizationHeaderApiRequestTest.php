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
use Piwik\Access;
use Piwik\API\Request;
use Piwik\Container\StaticContainer;
use Piwik\Plugins\OAuth2\Auth\Oauth2Auth;
use Piwik\Plugins\OAuth2\Repositories\AccessTokenRepository;
use Piwik\Plugins\OAuth2\Repositories\AuthCodeRepository;
use Piwik\Plugins\OAuth2\Repositories\ClientRepository;
use Piwik\Plugins\OAuth2\Repositories\RefreshTokenRepository;
use Piwik\Plugins\OAuth2\Repositories\ScopeRepository;
use Piwik\Plugins\OAuth2\Service\ClientManager;
use Piwik\Plugins\OAuth2\Service\ServerFactory;
use Piwik\Plugins\OAuth2\SystemSettings;
use Piwik\Plugins\OAuth2\tests\Fixtures\OAuth2Fixture;
use Piwik\Plugins\OAuth2\tests\Framework\OAuth2TestKeys;
use Piwik\Tests\Framework\Fixture;

/**
 * Runs Bearer API requests the way PHP as CGI/FastCGI delivers them: the header reaches PHP in
 * $_SERVER['HTTP_AUTHORIZATION'] (for example copied there by an auto_prepend_file) but is not listed by
 * getallheaders().
 *
 * @group OAuth2
 * @group AuthorizationHeaderApiRequest
 * @group Plugins
 */
class AuthorizationHeaderApiRequestTest extends \Piwik\Tests\Framework\TestCase\IntegrationTestCase
{
    public static $fixture = null;

    public function setUp(): void
    {
        parent::setUp();

        require_once __DIR__ . '/../Framework/GetAllHeadersStub.php';

        OAuth2TestKeys::install();
    }

    public function tearDown(): void
    {
        unset($_SERVER['HTTP_AUTHORIZATION'], $GLOBALS['oauth2_test_request_headers']);
        parent::tearDown();
    }

    public function test_bearerApiRequest_staysAuthenticatedAfterNestedRequestWithOtherTokenAuth()
    {
        $accessToken = $this->createAccessToken();

        // PHP as CGI/FastCGI: the header is in the server variables only
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $accessToken;
        $GLOBALS['oauth2_test_request_headers'] = ['Host' => 'matomo.example'];

        // what the front controller does for an API request carrying a Bearer header. The test case
        // grants super user access in setUp(), which a real request does not have, and before Matomo
        // 6.0.0-b3 reloadAuthUsingTokenAuth() does not drop it.
        Access::getInstance()->setSuperUserAccess(false);
        Request::reloadAuthUsingTokenAuth();
        $this->assertAuthenticatedWithOauth2Token();

        // A nested request with a different token_auth makes core restore the stored "oauth2:<tokenId>"
        // value afterwards, which is not a JWT, so the restore only works through the Authorization header.
        Request::processRequest('SitesManager.getSitesIdWithAtLeastViewAccess', ['token_auth' => 'anonymous']);

        $this->assertAuthenticatedWithOauth2Token();
    }

    private function assertAuthenticatedWithOauth2Token(): void
    {
        $this->assertInstanceOf(Oauth2Auth::class, StaticContainer::get('Piwik\Auth'));
        $this->assertSame(Fixture::ADMIN_USER_LOGIN, Access::getInstance()->getLogin());
        $this->assertStringStartsWith('oauth2:', (string) Access::getInstance()->getTokenAuth());
    }

    private function createAccessToken(): string
    {
        $client = StaticContainer::get(ClientManager::class)->create([
            'name' => 'Machine client',
            'description' => 'Server to server client',
            'redirect_uris' => [],
            'grant_types' => ['client_credentials'],
            'scopes' => ['matomo:read'],
            'type' => 'confidential',
            'active' => true,
        ], Fixture::ADMIN_USER_LOGIN);

        $serverFactory = new ServerFactory(
            StaticContainer::get(ClientRepository::class),
            StaticContainer::get(AccessTokenRepository::class),
            StaticContainer::get(ScopeRepository::class),
            StaticContainer::get(AuthCodeRepository::class),
            StaticContainer::get(RefreshTokenRepository::class),
            new SystemSettings()
        );
        $response = $serverFactory->makeAuthorizationServer()->respondToAccessTokenRequest(
            (new ServerRequest('POST', 'https://matomo.example/token'))->withParsedBody([
                'grant_type' => 'client_credentials',
                'client_id' => $client['client']['client_id'],
                'client_secret' => $client['secret'],
                'scope' => 'matomo:read',
            ]),
            new Response()
        );

        $payload = json_decode((string) $response->getBody(), true);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotEmpty($payload['access_token']);

        return $payload['access_token'];
    }
}

AuthorizationHeaderApiRequestTest::$fixture = new OAuth2Fixture();
