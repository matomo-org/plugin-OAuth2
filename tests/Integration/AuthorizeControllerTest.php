<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\OAuth2\tests\Integration;

use Matomo\Dependencies\OAuth2\League\OAuth2\Server\Exception\OAuthServerException;
use Matomo\Dependencies\OAuth2\Nyholm\Psr7\Response;
use Matomo\Dependencies\OAuth2\Nyholm\Psr7\ServerRequest;
use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\Db;
use Piwik\Piwik;
use Piwik\Plugins\OAuth2\Controller;
use Piwik\Plugins\OAuth2\Entities\ClientEntity;
use Piwik\Plugins\OAuth2\Repositories\AccessTokenRepository;
use Piwik\Plugins\OAuth2\Repositories\AuthCodeRepository;
use Piwik\Plugins\OAuth2\Repositories\ClientRepository;
use Piwik\Plugins\OAuth2\Repositories\RefreshTokenRepository;
use Piwik\Plugins\OAuth2\Repositories\ScopeRepository;
use Piwik\Plugins\OAuth2\Service\ClientManager;
use Piwik\Plugins\OAuth2\Service\AuthorizationServerMetadata;
use Piwik\Plugins\OAuth2\Service\ServerFactory;
use Piwik\Plugins\OAuth2\SystemSettings;
use Piwik\Plugins\OAuth2\tests\Fixtures\OAuth2Fixture;
use Piwik\Plugins\OAuth2\tests\Framework\OAuth2TestKeys;
use Piwik\Session\SessionFingerprint;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;

/**
 * @group OAuth2
 * @group AuthorizeController
 * @group Plugins
 */
class AuthorizeControllerTest extends \Piwik\Tests\Framework\TestCase\IntegrationTestCase
{
    public static $fixture = null;

    private const REDIRECT_URI = 'https://client.example/callback';

    private Controller $controller;
    private ClientManager $clientManager;

    private array $backupGet;
    private array $backupPost;
    private array $backupRequest;
    private $backupRequestMethod;
    private ?array $backupSession;

    public function setUp(): void
    {
        parent::setUp();

        OAuth2TestKeys::install();

        FakeAccess::clearAccess(true);

        $this->backupGet = $_GET;
        $this->backupPost = $_POST;
        $this->backupRequest = $_REQUEST;
        $this->backupRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $this->backupSession = $_SESSION ?? null;

        // the consent screen is only answered for the user signed in to the browser session
        $this->signInThroughSession(FakeAccess::$identity);

        $this->controller = StaticContainer::get(Controller::class);
        $this->clientManager = StaticContainer::get(ClientManager::class);
    }

    public function tearDown(): void
    {
        $_GET = $this->backupGet;
        $_POST = $this->backupPost;
        $_REQUEST = $this->backupRequest;

        if ($this->backupSession === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->backupSession;
        }

        if ($this->backupRequestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->backupRequestMethod;
        }

        if ($this->recordsSentHeaders()) {
            Common::$headersSentInTests = [];
        }

        parent::tearDown();
    }

    public function test_get_showsRadioGroupWithLeastPrivilegedScopePreselected()
    {
        $client = $this->createClient(['matomo:admin']);

        $html = $this->requestAuthorize($this->authorizeQuery($client, 'matomo:admin matomo:write matomo:read'));

        $this->assertSame(3, substr_count($html, 'name="selected_scope"'));
        $this->assertStringContainsString('value="matomo:read" checked', $html);
        $this->assertStringContainsString(Piwik::translate('OAuth2_SelectScopeToGrant'), $html);

        // ascending privilege order regardless of the order in the request
        $this->assertLessThan(strpos($html, 'value="matomo:write"'), strpos($html, 'value="matomo:read"'));
        $this->assertLessThan(strpos($html, 'value="matomo:admin"'), strpos($html, 'value="matomo:write"'));
    }

    public function test_get_showsSingleScopeWithoutRadiosWhenClientAllowsOnlyOne()
    {
        $client = $this->createClient(['matomo:read']);

        $html = $this->requestAuthorize($this->authorizeQuery($client, 'matomo:read matomo:write matomo:admin'));

        $this->assertStringNotContainsString('type="radio"', $html);
        $this->assertStringContainsString('type="hidden" name="selected_scope" value="matomo:read"', $html);
        $this->assertStringContainsString(Piwik::translate('OAuth2_RequestedScopes'), $html);
    }

    public function test_get_fallsBackToGloballyAllowedScopesForClientWithoutScopeRestriction()
    {
        $client = $this->createClient([]);

        $html = $this->requestAuthorize($this->authorizeQuery($client, 'matomo:read matomo:write matomo:admin'));

        $this->assertSame(3, substr_count($html, 'name="selected_scope"'));
    }

    public function test_get_offersEveryScopeTheClientAndUserCanHaveWhenNoScopeIsRequested()
    {
        $client = $this->createClient(['matomo:write']);
        $query = $this->authorizeQuery($client, '');
        unset($query['scope']);

        $html = $this->requestAuthorize($query);

        $this->assertSame(2, substr_count($html, 'name="selected_scope"'));
        $this->assertStringContainsString('value="matomo:read" checked', $html);
        $this->assertStringContainsString('value="matomo:write"', $html);
        $this->assertStringNotContainsString('matomo:admin', $html);
    }

    public function test_get_hidesScopesTheUserCannotGrant()
    {
        $client = $this->createClient(['matomo:admin']);
        FakeAccess::clearAccess(false, [], [1], 'writeUserLogin', [1]);
        $this->signInThroughSession(FakeAccess::$identity);

        $html = $this->requestAuthorize($this->authorizeQuery($client, 'matomo:read matomo:write matomo:admin'));

        $this->assertSame(2, substr_count($html, 'name="selected_scope"'));
        $this->assertStringContainsString('value="matomo:read" checked', $html);
        $this->assertStringContainsString('value="matomo:write"', $html);
        $this->assertStringNotContainsString('matomo:admin', $html);
    }

    public function test_get_offersEveryScopeUpToTheClientMaximumOnly()
    {
        // the configured scope is a maximum, so a write client also offers read but never admin
        $client = $this->createClient(['matomo:write']);

        $html = $this->requestAuthorize($this->authorizeQuery($client, 'matomo:read matomo:write matomo:admin'));

        $this->assertSame(2, substr_count($html, 'name="selected_scope"'));
        $this->assertStringContainsString('value="matomo:read" checked', $html);
        $this->assertStringContainsString('value="matomo:write"', $html);
        $this->assertStringNotContainsString('matomo:admin', $html);
    }

    /**
     * @dataProvider getUserAuthorizedGrantTypes
     */
    public function test_finalizeScopes_acceptsAScopeBelowTheClientMaximumForUserAuthorizedGrants(string $grantType)
    {
        // the consent screen may grant less than the client is configured for, so the token
        // endpoint has to accept the downgraded scope when the code is exchanged, and again
        // when the resulting refresh token is used
        $clientEntity = new ClientEntity();
        $clientEntity->allowedScopes = ['matomo:admin'];

        $scopeRepository = StaticContainer::get(ScopeRepository::class);

        $finalized = $scopeRepository->finalizeScopes(
            [$scopeRepository->getScopeEntityByIdentifier('matomo:read')],
            $grantType,
            $clientEntity,
            Fixture::ADMIN_USER_LOGIN
        );

        $this->assertSame(['matomo:read'], array_map(static function ($scope) {
            return $scope->getIdentifier();
        }, $finalized));
    }

    public function getUserAuthorizedGrantTypes(): array
    {
        return [['authorization_code'], ['refresh_token']];
    }

    public function test_finalizeScopes_requiresTheExactClientScopeForClientCredentials()
    {
        // there is no user to pick a lower scope, so the configured scope stays a requirement
        $clientEntity = new ClientEntity();
        $clientEntity->allowedScopes = ['matomo:admin'];

        $scopeRepository = StaticContainer::get(ScopeRepository::class);

        $this->expectException(OAuthServerException::class);

        $scopeRepository->finalizeScopes(
            [$scopeRepository->getScopeEntityByIdentifier('matomo:read')],
            'client_credentials',
            $clientEntity,
            Fixture::ADMIN_USER_LOGIN
        );
    }

    public function test_get_rejectsRequestWhenTheClientAllowsNoneOfTheRequestedScopes()
    {
        $client = $this->createClient(['matomo:read']);

        $response = $this->requestAuthorize($this->authorizeQuery($client, 'matomo:write matomo:admin'));

        $this->assertSame(Piwik::translate('OAuth2_InvalidClientScope'), $response);
        $this->assertResponseCodeSent(400, 'Bad Request');
    }

    public function test_get_rejectsRequestWithADistinctMessageWhenTheUserCannotGrantAnyScope()
    {
        $client = $this->createClient(['matomo:admin']);
        FakeAccess::clearAccess(false, [], [], 'noAccessLogin');
        $this->signInThroughSession(FakeAccess::$identity);

        $response = $this->requestAuthorize($this->authorizeQuery($client, 'matomo:write matomo:admin'));

        $this->assertSame(
            Piwik::translate('OAuth2_NoAccessForRequestedScopes', 'matomo:write, matomo:admin'),
            $response
        );
        $this->assertResponseCodeSent(400, 'Bad Request');
        // the scope mapping is fine here, so the message must not blame the client configuration
        $this->assertStringNotContainsString(Piwik::translate('OAuth2_InvalidClientScope'), $response);
    }

    public function test_get_deduplicatesRequestedScopes()
    {
        $client = $this->createClient(['matomo:admin']);

        $html = $this->requestAuthorize($this->authorizeQuery($client, 'matomo:read matomo:read matomo:write'));

        $this->assertSame(2, substr_count($html, 'name="selected_scope"'));
        $this->assertSame(1, substr_count($html, 'value="matomo:read"'));
    }

    public function test_get_redirectsAnUnknownScopeWithTheErrorStateAndIssuer()
    {
        $client = $this->createClient(['matomo:admin']);

        $this->requestAuthorize($this->authorizeQuery($client, 'matomo:unknown'));

        $redirectParams = $this->parseRedirectOrSkip();
        $this->assertSame('invalid_scope', $redirectParams['error']);
        $this->assertSame('test-state', $redirectParams['state']);
        $this->assertSame(
            StaticContainer::get(\Piwik\Plugins\OAuth2\Service\AuthorizationServerMetadata::class)->getIssuer(),
            $redirectParams['iss']
        );
        $this->assertResponseCodeSent(302, 'Found');
    }

    public function test_post_allow_issuesAuthCodeNarrowedToSelectedScope()
    {
        $client = $this->createClient(['matomo:admin']);
        $capturedEvents = $this->captureAuthorizeDecisionEvents();

        $this->requestAuthorize(
            $this->authorizeQuery($client, 'matomo:read matomo:write matomo:admin'),
            ['decision' => 'allow', 'selected_scope' => 'matomo:write', 'nonce' => $this->getConsentNonce($client)]
        );

        // the issued code carries only the selected scope
        $this->assertSame(['matomo:write'], $this->storedAuthCodeScopes($client['client']['client_id']));
        $this->assertCount(1, $capturedEvents);
        // the audit records the granted scope and, separately, everything that was requested
        $this->assertSame(['matomo:write'], $capturedEvents[0]['scopes']);
        $this->assertSame(['matomo:read', 'matomo:write', 'matomo:admin'], $capturedEvents[0]['requestedScopes']);
        $this->assertSame('allowed', $capturedEvents[0]['decision']);

        $redirectParams = $this->parseRedirectOrSkip();
        $this->assertNotEmpty($redirectParams['code']);
        $this->assertSame('test-state', $redirectParams['state']);
        $this->assertSame(
            StaticContainer::get(\Piwik\Plugins\OAuth2\Service\AuthorizationServerMetadata::class)->getIssuer(),
            $redirectParams['iss']
        );
        $this->assertResponseCodeSent(302, 'Found');

        // the narrowed code passes finalizeScopes at the token endpoint and yields a matomo:write token
        $tokenPayload = $this->exchangeCodeForTokens($client, $redirectParams['code']);
        $this->assertNotEmpty($tokenPayload['access_token']);

        $storedToken = Db::fetchRow(
            'SELECT * FROM ' . Common::prefixTable('oauth2_access_token') . ' ORDER BY created_at DESC LIMIT 1'
        );
        $this->assertSame(['matomo:write'], json_decode($storedToken['scopes'], true));
    }

    public function test_post_allow_rejectsScopeOutsideTheSelectableSet()
    {
        $client = $this->createClient(['matomo:write']);
        $capturedEvents = $this->captureAuthorizeDecisionEvents();

        $response = $this->requestAuthorize(
            $this->authorizeQuery($client, 'matomo:read matomo:write'),
            ['decision' => 'allow', 'selected_scope' => 'matomo:superuser', 'nonce' => $this->getConsentNonce($client)]
        );

        $this->assertSame(Piwik::translate('OAuth2_InvalidScopeValue'), $response);
        $this->assertResponseCodeSent(400, 'Bad Request');
        $this->assertCount(0, $capturedEvents);
        $this->assertSame(0, $this->countAuthCodes($client['client']['client_id']));
    }

    public function test_post_allow_rejectsMissingSelectedScope()
    {
        $client = $this->createClient(['matomo:write']);
        $capturedEvents = $this->captureAuthorizeDecisionEvents();

        $response = $this->requestAuthorize(
            $this->authorizeQuery($client, 'matomo:read matomo:write'),
            ['decision' => 'allow', 'nonce' => $this->getConsentNonce($client)]
        );

        $this->assertSame(Piwik::translate('OAuth2_InvalidScopeValue'), $response);
        $this->assertResponseCodeSent(400, 'Bad Request');
        $this->assertCount(0, $capturedEvents);
        $this->assertSame(0, $this->countAuthCodes($client['client']['client_id']));
    }

    public function test_post_deny_recordsTheRequestedScopesAndNoGrantedScope()
    {
        $client = $this->createClient(['matomo:write']);
        $capturedEvents = $this->captureAuthorizeDecisionEvents();

        $this->requestAuthorize(
            $this->authorizeQuery($client, 'matomo:read matomo:write'),
            ['decision' => 'deny', 'selected_scope' => 'matomo:read', 'nonce' => $this->getConsentNonce($client)]
        );

        $this->assertCount(1, $capturedEvents);
        // denying grants nothing, so no scope is reported as granted, while the request the user
        // refused is still recorded in full
        $this->assertSame([], $capturedEvents[0]['scopes']);
        $this->assertSame(['matomo:read', 'matomo:write'], $capturedEvents[0]['requestedScopes']);
        $this->assertSame('denied', $capturedEvents[0]['decision']);
        $this->assertSame(0, $this->countAuthCodes($client['client']['client_id']));

        $redirectParams = $this->parseRedirectOrSkip();
        $this->assertSame('access_denied', $redirectParams['error']);
    }

    public function test_post_readsTheDecisionFromThePostBodyOnly()
    {
        $client = $this->createClient(['matomo:write']);
        $capturedEvents = $this->captureAuthorizeDecisionEvents();

        // a query string parameter must not override the decision the user submitted
        $query = $this->authorizeQuery($client, 'matomo:read matomo:write');
        $query['decision'] = 'allow';

        $this->requestAuthorize($query, [
            'decision' => 'deny',
            'selected_scope' => 'matomo:read',
            'nonce' => $this->getConsentNonce($client),
        ]);

        $this->assertSame('denied', $capturedEvents[0]['decision']);
        $this->assertSame([], $capturedEvents[0]['scopes']);
        $this->assertSame(0, $this->countAuthCodes($client['client']['client_id']));

        $redirectParams = $this->parseRedirectOrSkip();
        $this->assertSame('access_denied', $redirectParams['error']);
        $this->assertArrayNotHasKey('code', $redirectParams);
    }

    public function test_post_readsTheSelectedScopeFromThePostBodyOnly()
    {
        $client = $this->createClient(['matomo:admin']);
        $capturedEvents = $this->captureAuthorizeDecisionEvents();

        // a query string parameter must not widen the scope the user picked on the consent screen
        $query = $this->authorizeQuery($client, 'matomo:read matomo:write matomo:admin');
        $query['selected_scope'] = 'matomo:admin';

        $this->requestAuthorize($query, [
            'decision' => 'allow',
            'selected_scope' => 'matomo:read',
            'nonce' => $this->getConsentNonce($client),
        ]);

        $this->assertSame(['matomo:read'], $this->storedAuthCodeScopes($client['client']['client_id']));
        $this->assertSame(['matomo:read'], $capturedEvents[0]['scopes']);

        $redirectParams = $this->parseRedirectOrSkip();
        $this->assertNotEmpty($redirectParams['code']);

        $this->exchangeCodeForTokens($client, $redirectParams['code']);
        $storedToken = Db::fetchRow(
            'SELECT * FROM ' . Common::prefixTable('oauth2_access_token') . ' ORDER BY created_at DESC LIMIT 1'
        );
        $this->assertSame(['matomo:read'], json_decode($storedToken['scopes'], true));
    }

    public function test_post_rejectsADecisionValueThatIsNeitherAllowNorDeny()
    {
        $client = $this->createClient(['matomo:read']);
        $capturedEvents = $this->captureAuthorizeDecisionEvents();

        $response = $this->requestAuthorize($this->authorizeQuery($client, 'matomo:read'), [
            'decision' => 'something else',
            'selected_scope' => 'matomo:read',
            'nonce' => $this->getConsentNonce($client),
        ]);

        $this->assertSame(Piwik::translate('OAuth2_InvalidAuthorizationRequest'), $response);
        $this->assertResponseCodeSent(400, 'Bad Request');
        $this->assertCount(0, $capturedEvents);
        $this->assertSame(0, $this->countAuthCodes($client['client']['client_id']));
    }

    public function test_post_allow_singleScopeClientStillIssuesCode()
    {
        $client = $this->createClient(['matomo:read']);

        $this->requestAuthorize(
            $this->authorizeQuery($client, 'matomo:read matomo:write matomo:admin'),
            ['decision' => 'allow', 'selected_scope' => 'matomo:read', 'nonce' => $this->getConsentNonce($client)]
        );

        $this->assertSame(['matomo:read'], $this->storedAuthCodeScopes($client['client']['client_id']));

        $redirectParams = $this->parseRedirectOrSkip();
        $this->assertNotEmpty($redirectParams['code']);

        $tokenPayload = $this->exchangeCodeForTokens($client, $redirectParams['code']);
        $this->assertNotEmpty($tokenPayload['access_token']);
    }

    public function test_get_refusesARequestWithoutASessionOfTheCurrentUser()
    {
        $client = $this->createClient(['matomo:read']);
        // authenticated by a token: no user is signed in to the session
        unset($_SESSION[SessionFingerprint::USER_NAME_SESSION_VAR_NAME]);

        $response = $this->requestAuthorize($this->authorizeQuery($client, 'matomo:read'));

        $this->assertSame(Piwik::translate('OAuth2_AuthorizeRequiresSignIn'), $response);
        $this->assertResponseCodeSent(403, 'Forbidden');
    }

    public function test_post_refusesConsentWhenTheSessionBelongsToAnotherUser()
    {
        $client = $this->createClient(['matomo:read']);
        $capturedEvents = $this->captureAuthorizeDecisionEvents();

        // the request is authenticated as the current user, e.g. by a token, while the session
        // cookie sent along with it belongs to another user. It is refused before the POST body
        // is read, so the nonce doesn't matter here.
        $this->signInThroughSession('otherUser');
        $response = $this->requestAuthorize(
            $this->authorizeQuery($client, 'matomo:read'),
            ['decision' => 'allow', 'selected_scope' => 'matomo:read', 'nonce' => 'unused']
        );

        $this->assertSame(Piwik::translate('OAuth2_AuthorizeRequiresSignIn'), $response);
        $this->assertResponseCodeSent(403, 'Forbidden');
        $this->assertCount(0, $capturedEvents);
        $this->assertSame(0, $this->countAuthCodes($client['client']['client_id']));
    }

    public function test_post_rejectsAConsentFormThatWasShownToAnotherUser()
    {
        $client = $this->createClient(['matomo:read']);
        $capturedEvents = $this->captureAuthorizeDecisionEvents();
        $nonce = $this->getConsentNonceAs('otherUser', $client);

        // the session user matches the current user, but the form was shown to another login
        $response = $this->requestAuthorize(
            $this->authorizeQuery($client, 'matomo:read'),
            ['decision' => 'allow', 'selected_scope' => 'matomo:read', 'nonce' => $nonce]
        );

        $this->assertSame(Piwik::translate('OAuth2_InvalidAuthorizationRequest'), $response);
        $this->assertResponseCodeSent(400, 'Bad Request');
        $this->assertCount(0, $capturedEvents);
        $this->assertSame(0, $this->countAuthCodes($client['client']['client_id']));
    }

    public function test_post_rejectsAFormStillOpenFromBeforeAnotherUserSignedIn()
    {
        $client = $this->createClient(['matomo:read']);
        $capturedEvents = $this->captureAuthorizeDecisionEvents();
        // a consent form is left open for another user, then the current user signs in to the
        // same session and opens a consent screen of their own
        $staleNonce = $this->getConsentNonceAs('otherUser', $client);
        $currentNonce = $this->getConsentNonce($client);
        $this->assertNotSame($staleNonce, $currentNonce);

        $response = $this->requestAuthorize(
            $this->authorizeQuery($client, 'matomo:read'),
            ['decision' => 'allow', 'selected_scope' => 'matomo:read', 'nonce' => $staleNonce]
        );

        $this->assertSame(Piwik::translate('OAuth2_InvalidAuthorizationRequest'), $response);
        $this->assertResponseCodeSent(400, 'Bad Request');
        $this->assertCount(0, $capturedEvents);
        $this->assertSame(0, $this->countAuthCodes($client['client']['client_id']));
    }

    public function test_emitResponse_sendsStatusCodesCoreHasNoReasonPhraseFor()
    {
        if (!$this->recordsSentHeaders()) {
            $this->markTestSkipped('Asserting the sent status line requires Matomo 5.1.0 or higher');
        }

        // the token endpoint answers a GET with 405, which Common::sendResponseCode() does not know
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = ['module' => 'OAuth2', 'action' => 'token'];
        $_POST = [];
        $_REQUEST = $_GET;

        ob_start();
        try {
            $this->controller->token();
        } finally {
            $body = ob_get_clean();
        }

        $this->assertSame(Piwik::translate('OAuth2_TokenEndpointException'), $body);
        $this->assertResponseCodeSent(405, 'Method Not Allowed');
    }

    public function test_checkDoesUserHasAccessAsPerScope_failsClosedForAnUnknownScope()
    {
        // the selectable scope validation makes this unreachable, the check must still not pass silently
        $method = new \ReflectionMethod(Controller::class, 'checkDoesUserHasAccessAsPerScope');
        $method->setAccessible(true);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage(Piwik::translate('OAuth2_InvalidScopeValue'));

        $method->invoke($this->controller, 'matomo:unknown');
    }

    private function signInThroughSession(string $login): void
    {
        $_SESSION[SessionFingerprint::USER_NAME_SESSION_VAR_NAME] = $login;
    }

    /**
     * Opens the consent screen as the current user and returns the nonce of its form.
     */
    private function getConsentNonce(array $client): string
    {
        $html = $this->requestAuthorize($this->authorizeQuery($client, 'matomo:read'));
        $this->assertSame(1, preg_match('/name="nonce" value="([^"]+)"/', $html, $matches), 'consent screen should contain a nonce');

        return $matches[1];
    }

    /**
     * Opens the consent screen as the given user, signed in to the session, and returns the
     * nonce it was shown. Restores the super user afterwards.
     */
    private function getConsentNonceAs(string $login, array $client): string
    {
        FakeAccess::clearAccess(true, [], [], $login);
        $this->signInThroughSession($login);

        $nonce = $this->getConsentNonce($client);

        FakeAccess::clearAccess(true);
        $this->signInThroughSession(FakeAccess::$identity);

        return $nonce;
    }

    private function createClient(array $scopes): array
    {
        return $this->clientManager->create([
            'name' => 'Consent test client',
            'description' => 'Authorize controller test client',
            'redirect_uris' => [self::REDIRECT_URI],
            'grant_types' => ['authorization_code'],
            'scopes' => $scopes,
            'type' => 'confidential',
            'active' => true,
        ], Fixture::ADMIN_USER_LOGIN);
    }

    private function authorizeQuery(array $client, string $scope): array
    {
        return [
            'module' => 'OAuth2',
            'action' => 'authorize',
            'response_type' => 'code',
            'client_id' => $client['client']['client_id'],
            'redirect_uri' => self::REDIRECT_URI,
            'scope' => $scope,
            'state' => 'test-state',
        ];
    }

    private function requestAuthorize(array $query, ?array $post = null): string
    {
        $_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
        $_GET = $query;
        $_POST = $post ?? [];
        $_REQUEST = array_merge($_POST, $_GET);

        ob_start();
        try {
            $result = $this->controller->authorize();
        } finally {
            $echoed = ob_get_clean();
        }

        return (string) ($result ?? $echoed);
    }

    private function captureAuthorizeDecisionEvents(): \ArrayObject
    {
        $capturedEvents = new \ArrayObject();
        Piwik::addAction('OAuth2.authorize.decision.end', function ($activityData) use ($capturedEvents) {
            $capturedEvents[] = $activityData;
        });

        return $capturedEvents;
    }

    /**
     * Core only records sent headers in test mode since Matomo 5.1.0, while the plugin supports
     * 5.0.0 and up, so assertions on the status line and the redirect have to be conditional.
     */
    private function recordsSentHeaders(): bool
    {
        return property_exists(Common::class, 'headersSentInTests');
    }

    private function assertResponseCodeSent(int $statusCode, string $reasonPhrase): void
    {
        if (!$this->recordsSentHeaders()) {
            return;
        }

        // the status line is sent as a header without a colon, so it is recorded as a key in test
        // mode, prefixed with the request protocol or with Status: on FastCGI
        $statusLines = array_filter(array_keys(Common::$headersSentInTests), function (string $header) use ($statusCode, $reasonPhrase) {
            return substr($header, -strlen($statusCode . ' ' . $reasonPhrase)) === $statusCode . ' ' . $reasonPhrase;
        });

        $this->assertCount(1, $statusLines, 'expected a sent status line for ' . $statusCode . ' ' . $reasonPhrase);
    }

    private function parseRedirectOrSkip(): array
    {
        if (!$this->recordsSentHeaders()) {
            $this->markTestSkipped('Reading the redirect requires Matomo 5.1.0 or higher');
        }

        $location = trim(Common::$headersSentInTests['Location'] ?? '');
        $this->assertNotEmpty($location, 'expected authorize() to respond with a redirect');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $redirectParams);

        return $redirectParams;
    }

    private function storedAuthCodeScopes(string $clientId): array
    {
        $scopes = Db::fetchOne(
            'SELECT scopes FROM ' . Common::prefixTable('oauth2_auth_code')
                . ' WHERE client_id = ? ORDER BY created_at DESC LIMIT 1',
            [$clientId]
        );

        return json_decode((string) $scopes, true) ?: [];
    }

    private function countAuthCodes(string $clientId): int
    {
        return (int) Db::fetchOne(
            'SELECT COUNT(*) FROM ' . Common::prefixTable('oauth2_auth_code') . ' WHERE client_id = ?',
            [$clientId]
        );
    }

    private function exchangeCodeForTokens(array $client, string $code): array
    {
        $serverFactory = new ServerFactory(
            StaticContainer::get(ClientRepository::class),
            StaticContainer::get(AccessTokenRepository::class),
            StaticContainer::get(ScopeRepository::class),
            StaticContainer::get(AuthCodeRepository::class),
            StaticContainer::get(RefreshTokenRepository::class),
            new SystemSettings(),
            StaticContainer::get(AuthorizationServerMetadata::class)
        );

        $tokenResponse = $serverFactory->makeAuthorizationServer()->respondToAccessTokenRequest(
            (new ServerRequest('POST', 'https://matomo.example/token'))->withParsedBody([
                'grant_type' => 'authorization_code',
                'client_id' => $client['client']['client_id'],
                'client_secret' => $client['secret'],
                'code' => $code,
                'redirect_uri' => self::REDIRECT_URI,
            ]),
            new Response()
        );

        $this->assertSame(200, $tokenResponse->getStatusCode());

        return json_decode((string) $tokenResponse->getBody(), true);
    }

    public function provideContainerConfig()
    {
        return [
            'Piwik\Access' => new FakeAccess(),
        ];
    }
}

AuthorizeControllerTest::$fixture = new OAuth2Fixture();
