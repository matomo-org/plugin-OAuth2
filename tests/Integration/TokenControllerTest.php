<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\OAuth2\tests\Integration;

use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\Plugins\OAuth2\Controller;
use Piwik\Plugins\OAuth2\Service\ClientManager;
use Piwik\Plugins\OAuth2\tests\Fixtures\OAuth2Fixture;
use Piwik\Plugins\OAuth2\tests\Framework\OAuth2TestKeys;
use Piwik\Tests\Framework\Fixture;

/**
 * Dispatches the token action the way PHP as CGI/FastCGI delivers a request: the Authorization header
 * is not listed by getallheaders() and only reaches PHP in a server variable.
 *
 * @group OAuth2
 * @group TokenController
 * @group Plugins
 */
class TokenControllerTest extends \Piwik\Tests\Framework\TestCase\IntegrationTestCase
{
    public static $fixture = null;

    private Controller $controller;
    private ClientManager $clientManager;

    private array $backupGet;
    private array $backupPost;
    private array $backupRequest;
    private $backupRequestMethod;

    public function setUp(): void
    {
        parent::setUp();

        require_once __DIR__ . '/../Framework/GetAllHeadersStub.php';

        OAuth2TestKeys::install();

        $this->backupGet = $_GET;
        $this->backupPost = $_POST;
        $this->backupRequest = $_REQUEST;
        $this->backupRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;

        $this->controller = StaticContainer::get(Controller::class);
        $this->clientManager = StaticContainer::get(ClientManager::class);
    }

    public function tearDown(): void
    {
        $_GET = $this->backupGet;
        $_POST = $this->backupPost;
        $_REQUEST = $this->backupRequest;

        if ($this->backupRequestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->backupRequestMethod;
        }

        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['oauth2_test_request_headers']);

        if (property_exists(Common::class, 'headersSentInTests')) {
            Common::$headersSentInTests = [];
        }

        parent::tearDown();
    }

    public function test_token_acceptsClientSecretBasicWhenHeaderOnlyArrivesAsRedirectHttpAuthorization()
    {
        $client = $this->createClient();
        $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode($client['client']['client_id'] . ':' . $client['secret']);

        $payload = $this->requestToken(['grant_type' => 'client_credentials', 'scope' => 'matomo:read']);

        $this->assertArrayNotHasKey('error', $payload);
        $this->assertNotEmpty($payload['access_token']);
    }

    public function test_token_rejectsRequestWithoutAnyClientCredentials()
    {
        $this->createClient();

        $payload = $this->requestToken(['grant_type' => 'client_credentials', 'scope' => 'matomo:read']);

        $this->assertSame('invalid_request', $payload['error'] ?? null);
        $this->assertArrayNotHasKey('access_token', $payload);
    }

    private function requestToken(array $post): array
    {
        // PHP as CGI/FastCGI: getallheaders() lists no Authorization header
        $GLOBALS['oauth2_test_request_headers'] = [
            'Host' => 'matomo.example',
            'Content-Type' => 'application/x-www-form-urlencoded',
        ];

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET = [];
        $_POST = $post;
        $_REQUEST = $post;

        ob_start();
        try {
            $result = $this->controller->token();
        } finally {
            $echoed = ob_get_clean();
        }

        $payload = json_decode((string) ($result ?? $echoed), true);
        $this->assertIsArray($payload, 'the token action should answer with a JSON document');

        return $payload;
    }

    private function createClient(): array
    {
        return $this->clientManager->create([
            'name' => 'Machine client',
            'description' => 'Server to server client',
            'redirect_uris' => [],
            'grant_types' => ['client_credentials'],
            'scopes' => ['matomo:read'],
            'type' => 'confidential',
            'active' => true,
        ], Fixture::ADMIN_USER_LOGIN);
    }
}

TokenControllerTest::$fixture = new OAuth2Fixture();
