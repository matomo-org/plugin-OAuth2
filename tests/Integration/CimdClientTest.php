<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\OAuth2\tests\Integration;

use Matomo\Dependencies\OAuth2\League\OAuth2\Server\Exception\OAuthServerException;
use Matomo\Cache\Backend\ArrayCache;
use Matomo\Cache\Lazy;
use Piwik\Cache;
use Piwik\Common;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Db;
use Piwik\Http\EgressBlockedException;
use Piwik\Log\LoggerInterface;
use Piwik\Piwik;
use Piwik\Plugins\OAuth2\Model\ClientModel;
use Piwik\Plugins\OAuth2\Model\RefreshTokenModel;
use Piwik\Plugins\OAuth2\Repositories\ClientRepository;
use Piwik\Plugins\OAuth2\Service\CimdClientException;
use Piwik\Plugins\OAuth2\Service\CimdClientResolver;
use Piwik\Plugins\OAuth2\Service\CimdDocumentFetcher;
use Piwik\Plugins\OAuth2\SystemSettings;
use Piwik\Plugins\OAuth2\tests\Fixtures\OAuth2Fixture;
use Piwik\Plugins\OAuth2\tests\Framework\FakeCimdDocumentFetcher;
use Piwik\Plugins\OAuth2\tests\Framework\OAuth2TestKeys;
use Piwik\Tests\Framework\Mock\FakeAccess;

/**
 * @group OAuth2
 * @group CimdClient
 * @group Plugins
 */
class CimdClientTest extends \Piwik\Tests\Framework\TestCase\IntegrationTestCase
{
    public static $fixture = null;

    public const CLIENT_ID = 'https://connector.example/oauth/client.json';
    public const REDIRECT_URI = 'https://connector.example/callback';

    private SystemSettings $settings;
    private CimdClientResolver $resolver;
    private ClientModel $clientModel;

    public function setUp(): void
    {
        parent::setUp();

        OAuth2TestKeys::install();
        FakeAccess::clearAccess(true);
        FakeCimdDocumentFetcher::reset();
        Cache::getLazyCache()->flushAll();

        Config::getInstance()->General['enable_trusted_host_check'] = 0;
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'matomo.example';
        $_SERVER['REQUEST_URI'] = '/analytics/index.php';

        $this->settings = StaticContainer::get(SystemSettings::class);
        $this->settings->enableClientMetadataDocuments->setValue(true);
        $this->settings->clientMetadataDocumentHosts->setValue(['connector.example']);

        $this->resolver = StaticContainer::get(CimdClientResolver::class);
        $this->clientModel = StaticContainer::get(ClientModel::class);
    }

    public static function makeDocument(string $clientId = self::CLIENT_ID, array $values = []): array
    {
        return array_merge([
            'client_id' => $clientId,
            'client_name' => 'Test Connector',
            'redirect_uris' => [self::REDIRECT_URI],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ], $values);
    }

    public function test_resolve_buildsAPublicClientFromAValidDocumentWithoutStoringIt()
    {
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, self::makeDocument(self::CLIENT_ID, [
            'grant_types' => ['authorization_code', 'refresh_token', 'client_credentials'],
        ]));

        $client = $this->resolver->resolve(self::CLIENT_ID, true);

        $this->assertSame(self::CLIENT_ID, $client->getIdentifier());
        $this->assertSame('Test Connector', $client->getName());
        $this->assertFalse($client->isConfidential());
        $this->assertSame(ClientModel::TYPE_METADATA_DOCUMENT, $client->type);
        $this->assertSame(['authorization_code', 'refresh_token'], $client->allowedGrantTypes);
        $this->assertSame(['matomo:admin'], $client->getAllowedScopes());
        $this->assertSame(self::REDIRECT_URI, $client->getRedirectUri());
        $this->assertNull($this->clientModel->find(self::CLIENT_ID));
        $this->assertSame([self::CLIENT_ID], FakeCimdDocumentFetcher::$requests);
    }

    public function test_resolve_doesNotFetchAnUnregisteredClientUnlessAllowed()
    {
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, self::makeDocument());

        $this->assertResolveFails(CimdClientException::NOT_REGISTERED, false);
        $this->assertSame([], FakeCimdDocumentFetcher::$requests);
    }

    public function test_resolve_fetchesNothingWhileTheSettingIsOff()
    {
        $this->settings->enableClientMetadataDocuments->setValue(false);
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, self::makeDocument());

        $this->assertResolveFails(CimdClientException::NOT_ALLOWED);
        $this->assertFalse($this->resolver->isAllowed(self::CLIENT_ID));
        $this->assertSame([], FakeCimdDocumentFetcher::$requests);
    }

    public function test_resolve_onlyAcceptsHostsOnTheAllowlist()
    {
        $this->settings->clientMetadataDocumentHosts->setValue(['other.example']);
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, self::makeDocument());

        $this->assertResolveFails(CimdClientException::NOT_ALLOWED);
        $this->assertSame([], FakeCimdDocumentFetcher::$requests);

        $this->settings->clientMetadataDocumentHosts->setValue(['other.example', 'Connector.Example']);

        $this->assertSame(self::CLIENT_ID, $this->resolver->resolve(self::CLIENT_ID, true)->getIdentifier());
    }

    public function test_resolve_acceptsNoClientWhileTheAllowlistIsEmpty()
    {
        $this->storeClient();
        FakeCimdDocumentFetcher::reset();
        $this->settings->enableClientMetadataDocuments->setValue(false);
        $this->settings->clientMetadataDocumentHosts->setValue([]);
        $this->settings->enableClientMetadataDocuments->setValue(true);

        $this->assertResolveFails(CimdClientException::NOT_ALLOWED);
        $this->assertFalse($this->resolver->isAllowed(self::CLIENT_ID));
        $this->assertSame([], FakeCimdDocumentFetcher::$requests);
    }

    /**
     * @dataProvider getInvalidClientIds
     */
    public function test_resolve_rejectsClientIdsThatBreakTheUrlRules(string $clientId)
    {
        FakeCimdDocumentFetcher::serveDocument($clientId, self::makeDocument($clientId));

        $this->assertResolveFails(CimdClientException::INVALID, true, $clientId);
        $this->assertSame([], FakeCimdDocumentFetcher::$requests);
    }

    public function test_resolve_rejectsEveryCharacterThatApiRequestsEncode()
    {
        for ($code = 0x21; $code < 0x7F; $code++) {
            $character = chr($code);
            if (Common::sanitizeInputValue($character) === $character) {
                continue;
            }

            $this->assertResolveFails(CimdClientException::INVALID, true, 'https://connector.example/a' . $character . 'client.json');
        }

        $this->assertSame([], FakeCimdDocumentFetcher::$requests);
    }

    public function getInvalidClientIds(): array
    {
        return [
            'http' => ['http://connector.example/client.json'],
            'no path' => ['https://connector.example'],
            'root path' => ['https://connector.example/'],
            'user info' => ['https://user:pass@connector.example/client.json'],
            'fragment' => ['https://connector.example/client.json#a'],
            'query' => ['https://connector.example/client.json?a=1'],
            'dot segment' => ['https://connector.example/a/./client.json'],
            'dot dot segment' => ['https://connector.example/a/../client.json'],
            'whitespace' => ['https://connector.example/client .json'],
            'backslash' => ['https://connector.example/a\\client.json'],
            'ampersand' => ['https://connector.example/a&client.json'],
            'apostrophe' => ["https://connector.example/a'client.json"],
            'double quote' => ['https://connector.example/a"client.json'],
            'less than' => ['https://connector.example/a<client.json'],
            'greater than' => ['https://connector.example/a>client.json'],
            'longer than 80 characters' => ['https://connector.example/' . str_repeat('a', 60) . '.json'],
            'the issuer' => ['https://matomo.example/analytics'],
            'uppercase host' => ['https://Connector.example/client.json'],
            'non-ASCII host' => ["https://connect\u{f6}r.example/client.json"],
            'host with a trailing dot' => ['https://connector.example./client.json'],
        ];
    }

    /**
     * @dataProvider getFailedResponses
     */
    public function test_resolve_rejectsFailedOrUnusableResponses(int $status, string $body, ?string $effectiveUrl, string $reason)
    {
        FakeCimdDocumentFetcher::serve(self::CLIENT_ID, $status, $body, [], $effectiveUrl);

        $this->assertResolveFails($reason);
    }

    public function getFailedResponses(): array
    {
        $document = (string) json_encode(self::makeDocument());

        return [
            'not found' => [404, $document, null, CimdClientException::NO_DOCUMENT],
            'server error' => [503, $document, null, CimdClientException::UNAVAILABLE],
            'rate limited' => [429, $document, null, CimdClientException::UNAVAILABLE],
            'other final URL' => [200, $document, 'https://connector.example/other.json', CimdClientException::INVALID],
            'too large' => [200, (string) json_encode(self::makeDocument(self::CLIENT_ID, ['logo' => str_repeat('a', 5200)])), null, CimdClientException::INVALID],
            'not json' => [200, '<html></html>', null, CimdClientException::NO_DOCUMENT],
            'json list' => [200, '[1, 2]', null, CimdClientException::NO_DOCUMENT],
            'too deep' => [200, (string) json_encode(self::makeDocument(self::CLIENT_ID, ['x' => [[[[[[[[1]]]]]]]]])), null, CimdClientException::NO_DOCUMENT],
        ];
    }

    public function test_resolve_rejectsARedirectAndLogsIt()
    {
        FakeCimdDocumentFetcher::$responses[self::CLIENT_ID] = ['status' => 0, 'headers' => [], 'data' => '', 'effectiveUrl' => '', 'redirected' => true];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            $this->anything(),
            $this->callback(function (array $context) {
                return $context['reason'] === CimdClientException::NO_DOCUMENT && $context['detail'] === 'redirected';
            })
        );
        $this->resolver = $this->makeResolver(['logger' => $logger]);

        $this->assertResolveFails(CimdClientException::NO_DOCUMENT);
    }

    public function test_resolve_reportsAFailedRequestAsUnavailable()
    {
        FakeCimdDocumentFetcher::fail(self::CLIENT_ID, new \Exception('timeout'));

        $this->assertResolveFails(CimdClientException::UNAVAILABLE);
    }

    /**
     * @dataProvider getInvalidDocuments
     */
    public function test_resolve_rejectsDocumentsThatBreakTheRules(array $values, string $reason = CimdClientException::INVALID)
    {
        $document = self::makeDocument();
        foreach ($values as $key => $value) {
            if ($value === null) {
                unset($document[$key]);
            } else {
                $document[$key] = $value;
            }
        }

        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, $document);

        $this->assertResolveFails($reason);
    }

    public function getInvalidDocuments(): array
    {
        return [
            'other client_id' => [['client_id' => 'https://connector.example/other.json'], CimdClientException::CLIENT_ID_MISMATCH],
            'no client_id' => [['client_id' => null]],
            'client secret' => [['client_secret' => 'secret']],
            'client secret expiry' => [['client_secret_expires_at' => 0]],
            'jwks and jwks_uri' => [['jwks' => ['keys' => []], 'jwks_uri' => 'https://connector.example/jwks']],
            'auth method other than none' => [['token_endpoint_auth_method' => 'private_key_jwt']],
            'auth method list without none' => [['token_endpoint_auth_methods_supported' => ['private_key_jwt']]],
            'auth method list read before the single one' => [['token_endpoint_auth_methods_supported' => ['private_key_jwt'], 'token_endpoint_auth_method' => 'none']],
            'shared secret auth method' => [['token_endpoint_auth_methods_supported' => ['none', 'client_secret_basic']]],
            'auth method list not a list' => [['token_endpoint_auth_methods_supported' => 'none']],
            'no authorization code grant' => [['grant_types' => ['refresh_token']]],
            'no code response type' => [['response_types' => ['token']]],
            'no redirect uris' => [['redirect_uris' => null]],
            'empty redirect uris' => [['redirect_uris' => []]],
            'redirect uri not a string' => [['redirect_uris' => [['https://connector.example/callback']]]],
            'javascript redirect uri' => [['redirect_uris' => ['javascript:alert(1)']]],
            'http redirect uri' => [['redirect_uris' => ['http://connector.example/callback']]],
            'redirect uri with fragment' => [['redirect_uris' => ['https://connector.example/callback#x']]],
            'redirect uri with whitespace' => [['redirect_uris' => ["https://connector.example/call\nback"]]],
            'redirect uri with backslash' => [['redirect_uris' => ['https://connector.example\\@other.example/']]],
            'name not a string' => [['client_name' => ['Test']]],
            'name with a control character' => [['client_name' => "Test\x07"]],
            'name with a direction override' => [['client_name' => "Test \u{202E}rotcennoC"]],
            'name with a zero width character' => [['client_name' => "Te\u{200B}st"]],
            'name too long' => [['client_name' => str_repeat('é', 256)]],
        ];
    }

    /**
     * @dataProvider getValidAuthMethods
     */
    public function test_resolve_acceptsDocumentsThatAllowTheNoneAuthMethod(array $values)
    {
        $document = array_merge(self::makeDocument(), $values);
        unset($document['token_endpoint_auth_method']);
        $document = array_merge($document, $values);

        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, $document);

        $this->assertSame(self::CLIENT_ID, $this->resolver->resolve(self::CLIENT_ID, true)->getIdentifier());
    }

    public function getValidAuthMethods(): array
    {
        return [
            'no auth method' => [[]],
            'single none' => [['token_endpoint_auth_method' => 'none']],
            'list with none' => [['token_endpoint_auth_methods_supported' => ['private_key_jwt', 'none']]],
            'list read before the single one' => [['token_endpoint_auth_methods_supported' => ['none'], 'token_endpoint_auth_method' => 'private_key_jwt']],
        ];
    }

    public function test_resolve_usesDefaultsWhereTheDocumentOmitsValues()
    {
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, [
            'client_id' => self::CLIENT_ID,
            'redirect_uris' => ['http://127.0.0.1/callback', 'http://localhost:8080/callback', 'http://[::1]/callback'],
        ]);

        $client = $this->resolver->resolve(self::CLIENT_ID, true);

        $this->assertSame('connector.example', $client->getName());
        $this->assertSame(['authorization_code'], $client->allowedGrantTypes);
    }

    public function test_register_storesTheClientOnceAndReportsItOnce()
    {
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, self::makeDocument(), ['cache-control' => 'max-age=600']);
        $events = $this->captureAddedClientEvents();

        $this->resolver->resolve(self::CLIENT_ID, true);
        $this->resolver->register(self::CLIENT_ID);
        $this->resolver->register(self::CLIENT_ID);

        $row = $this->clientModel->find(self::CLIENT_ID);
        $this->assertSame(ClientModel::TYPE_METADATA_DOCUMENT, $row['type']);
        $this->assertSame('', $row['owner_login']);
        $this->assertTrue($row['active']);
        $this->assertNull($row['secret_hash']);
        $this->assertSame([self::REDIRECT_URI], $row['redirect_uris']);
        $this->assertSame(['matomo:admin'], $row['scopes']);
        $this->assertSame(600, strtotime($row['metadata_expires_at']) - strtotime($row['metadata_fetched_at']));

        $this->assertCount(1, $events);
        $this->assertSame([
            'version' => 'v1',
            'client' => [
                'client_id' => self::CLIENT_ID,
                'name' => 'Test Connector',
                'type' => 'cimd',
                'active' => true,
            ],
        ], $events[0]);
    }

    public function test_resolve_usesAStoredClientWithoutFetchingWhileItIsCached()
    {
        $this->storeClient();
        FakeCimdDocumentFetcher::reset();

        $client = $this->resolver->resolve(self::CLIENT_ID, false);

        $this->assertSame('Test Connector', $client->getName());
        $this->assertSame([], FakeCimdDocumentFetcher::$requests);
    }

    public function test_resolve_fetchesAnExpiredClientAgainAndUpdatesIt()
    {
        $this->storeClient();
        $this->expireClient();
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, self::makeDocument(self::CLIENT_ID, ['client_name' => 'Renamed']));

        $client = $this->resolver->resolve(self::CLIENT_ID, false);

        $this->assertSame('Renamed', $client->getName());
        $this->assertSame('Renamed', $this->clientModel->find(self::CLIENT_ID)['name']);
        $this->assertSame([self::CLIENT_ID, self::CLIENT_ID], FakeCimdDocumentFetcher::$requests);
    }

    public function test_resolve_doesNotRetryAFailedFetchStraightAway()
    {
        $this->storeClient();
        $this->expireClient();
        FakeCimdDocumentFetcher::reset();
        FakeCimdDocumentFetcher::fail(self::CLIENT_ID, new \Exception('timeout'));

        $this->assertResolveFails(CimdClientException::UNAVAILABLE, false);
        $this->assertResolveFails(CimdClientException::UNAVAILABLE, false);

        $this->assertSame([self::CLIENT_ID], FakeCimdDocumentFetcher::$requests);
    }

    public function test_resolve_keepsTheFetchTimeOfAStoredClientWhenTheFetchFails()
    {
        $this->storeClient();
        $this->expireClient();
        $fetchedAt = $this->clientModel->find(self::CLIENT_ID)['metadata_fetched_at'];
        FakeCimdDocumentFetcher::fail(self::CLIENT_ID, new \Exception('timeout'));

        $this->assertResolveFails(CimdClientException::UNAVAILABLE, false);

        $this->assertSame($fetchedAt, $this->clientModel->find(self::CLIENT_ID)['metadata_fetched_at']);
    }

    public function test_resolve_fetchesAnUnregisteredClientOnceForSeveralRequests()
    {
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, self::makeDocument());

        $this->resolver->resolve(self::CLIENT_ID, true);
        $client = $this->makeResolver()->resolve(self::CLIENT_ID, true);

        $this->assertSame('Test Connector', $client->getName());
        $this->assertSame([self::CLIENT_ID], FakeCimdDocumentFetcher::$requests);
    }

    public function test_resolve_reportsTheSameRejectionAgainWithoutFetching()
    {
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, self::makeDocument(self::CLIENT_ID, ['redirect_uris' => []]));

        $this->assertResolveFails(CimdClientException::INVALID);
        $this->resolver = $this->makeResolver();
        $this->assertResolveFails(CimdClientException::INVALID);

        $this->assertSame([self::CLIENT_ID], FakeCimdDocumentFetcher::$requests);
    }

    public function test_resolve_reportsAnEgressRefusalAsUnavailableAndLogsItsMessage()
    {
        FakeCimdDocumentFetcher::fail(self::CLIENT_ID, new EgressBlockedException('egress refused for test'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            $this->anything(),
            $this->callback(function (array $context) {
                return $context['reason'] === CimdClientException::UNAVAILABLE && $context['detail'] === 'egress refused for test';
            })
        );
        $this->resolver = $this->makeResolver(['logger' => $logger]);

        $this->assertResolveFails(CimdClientException::UNAVAILABLE);
        $this->assertResolveFails(CimdClientException::UNAVAILABLE);

        $this->assertSame([self::CLIENT_ID], FakeCimdDocumentFetcher::$requests);
    }

    public function test_resolve_logsTheMessageOfAFailedRequestOnOneLine()
    {
        FakeCimdDocumentFetcher::fail(self::CLIENT_ID, new \Exception("connection timed out\nsecond line" . str_repeat('a', 300)));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            $this->anything(),
            $this->callback(function (array $context) {
                return strpos($context['detail'], 'connection timed out') !== false
                    && strpos($context['detail'], "\n") === false
                    && strlen($context['detail']) <= 255;
            })
        );
        $this->resolver = $this->makeResolver(['logger' => $logger]);

        $this->assertResolveFails(CimdClientException::UNAVAILABLE);
    }

    public function test_resolve_ignoresACachedDocumentOlderThanTheStoredOne()
    {
        FakeCimdDocumentFetcher::serveDocument(
            self::CLIENT_ID,
            self::makeDocument(self::CLIENT_ID, ['redirect_uris' => [self::REDIRECT_URI, 'https://connector.example/old']]),
            ['cache-control' => 'max-age=86400']
        );
        $this->resolver->resolve(self::CLIENT_ID, true);
        $this->resolver->register(self::CLIENT_ID);
        $this->clientModel->updateMetadataDocumentClient(
            self::CLIENT_ID,
            'Newer',
            [self::REDIRECT_URI],
            ['authorization_code'],
            Date::now()->addPeriod(10, 'minute')->getDatetime(),
            Date::now()->subSeconds(1)->getDatetime()
        );
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, self::makeDocument());

        $client = $this->makeResolver()->resolve(self::CLIENT_ID, false);

        $this->assertSame([self::REDIRECT_URI], (array) $client->getRedirectUri());
        $this->assertSame([self::REDIRECT_URI], $this->clientModel->find(self::CLIENT_ID)['redirect_uris']);
        $this->assertSame([self::CLIENT_ID, self::CLIENT_ID], FakeCimdDocumentFetcher::$requests);
    }

    public function test_resolve_usesALimitedNumberOfCacheEntries()
    {
        $cache = $this->makeRecordingCache();
        $resolver = $this->makeResolver(['cache' => $cache]);

        for ($i = 0; $i < 600; $i++) {
            try {
                $resolver->resolve('https://connector.example/' . $i, true);
            } catch (CimdClientException $e) {
                continue;
            }
        }

        $this->assertCount(600, FakeCimdDocumentFetcher::$requests);
        $this->assertLessThanOrEqual(256, count($cache->lifetimes));
    }

    public function test_resolve_doesNotUseTheCacheEntryOfAnotherClient()
    {
        $cache = $this->makeRecordingCache();
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, self::makeDocument());
        $this->makeResolver(['cache' => $cache])->resolve(self::CLIENT_ID, true);
        $entry = $cache->fetch(array_key_first($cache->lifetimes));

        $lazy = $this->createMock(Lazy::class);
        $lazy->method('fetch')->willReturn($entry);
        $otherClientId = 'https://connector.example/other.json';
        FakeCimdDocumentFetcher::serveDocument($otherClientId, self::makeDocument($otherClientId));

        $client = $this->makeResolver(['cache' => $lazy])->resolve($otherClientId, true);

        $this->assertSame($otherClientId, $client->getIdentifier());
        $this->assertSame([self::CLIENT_ID, $otherClientId], FakeCimdDocumentFetcher::$requests);
    }

    public function test_resolve_keepsAFailureForSixtySeconds()
    {
        $cache = $this->makeRecordingCache();
        FakeCimdDocumentFetcher::fail(self::CLIENT_ID, new \Exception('timeout'));
        $this->resolver = $this->makeResolver(['cache' => $cache]);

        $this->assertResolveFails(CimdClientException::UNAVAILABLE);

        $this->assertSame([60], array_values($cache->lifetimes));
    }

    public function test_resolve_checksThePolicyBeforeTheCache()
    {
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, self::makeDocument());
        $this->resolver->resolve(self::CLIENT_ID, true);

        $this->settings->clientMetadataDocumentHosts->setValue(['other.example']);
        $this->resolver = $this->makeResolver();
        $this->assertResolveFails(CimdClientException::NOT_ALLOWED);

        $this->settings->clientMetadataDocumentHosts->setValue(['connector.example']);
        $this->settings->enableClientMetadataDocuments->setValue(false);
        $this->assertResolveFails(CimdClientException::NOT_ALLOWED);

        $this->settings->enableClientMetadataDocuments->setValue(true);
        $this->assertSame(self::CLIENT_ID, $this->resolver->resolve(self::CLIENT_ID, true)->getIdentifier());
        $this->assertSame([self::CLIENT_ID], FakeCimdDocumentFetcher::$requests);
    }

    public function test_resolve_revokesTheTokensOfTheClientWhenTheDocumentNamesAnotherClient()
    {
        $this->storeClient();
        $this->expireClient();
        $this->insertRefreshToken('cimd-refresh');
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, self::makeDocument('https://connector.example/other.json'));

        $this->assertResolveFails(CimdClientException::CLIENT_ID_MISMATCH, false);

        $this->assertTrue(StaticContainer::get(RefreshTokenModel::class)->isRevoked('cimd-refresh'));
        $this->assertTrue(StaticContainer::get(\Piwik\Plugins\OAuth2\Model\AccessTokenModel::class)->isRevoked('cimd-access'));
    }

    /**
     * @dataProvider getDocumentsWithoutAClientId
     */
    public function test_resolve_keepsTheTokensWhenTheDocumentHasNoClientId(array $document)
    {
        $this->storeClient();
        $this->expireClient();
        $this->insertRefreshToken('cimd-refresh');
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, $document);

        $this->assertResolveFails(CimdClientException::INVALID, false);

        $this->assertFalse(StaticContainer::get(RefreshTokenModel::class)->isRevoked('cimd-refresh'));
        $this->assertFalse(StaticContainer::get(\Piwik\Plugins\OAuth2\Model\AccessTokenModel::class)->isRevoked('cimd-access'));
    }

    public function getDocumentsWithoutAClientId(): array
    {
        $document = self::makeDocument();
        unset($document['client_id']);

        return [
            'no client_id' => [$document],
            'client_id not a string' => [self::makeDocument(self::CLIENT_ID, ['client_id' => ['x']])],
            'unrelated JSON object' => [['status' => 'maintenance']],
        ];
    }

    public function test_clientRepository_answersAnEgressRefusalWithServiceUnavailable()
    {
        $this->storeClient();
        $this->expireClient();
        FakeCimdDocumentFetcher::fail(self::CLIENT_ID, new EgressBlockedException('egress refused for test'));

        try {
            StaticContainer::get(ClientRepository::class)->getClientEntity(self::CLIENT_ID);
            $this->fail('expected an exception');
        } catch (OAuthServerException $e) {
            $this->assertSame(503, $e->getHttpStatusCode());
            $this->assertSame('temporarily_unavailable', $e->getErrorType());
        }
    }

    public function test_resolve_rejectsAClientIdThatDiffersFromAStoredOneOnlyInCase()
    {
        $this->storeClient();
        $variant = 'https://connector.example/OAuth/client.json';
        FakeCimdDocumentFetcher::serveDocument($variant, self::makeDocument($variant));

        $this->assertResolveFails(CimdClientException::NOT_ALLOWED, true, $variant);
        $this->assertSame(self::CLIENT_ID, $this->clientModel->find(self::CLIENT_ID)['client_id']);
    }

    public function test_addMetadataDocumentClient_neverChangesAClientWhoseIdOnlyDiffersInCase()
    {
        $this->storeClient();

        $isAdded = $this->clientModel->addMetadataDocumentClient('https://connector.example/OAUTH/client.json', 'Other', ['https://other.example/cb'], ['authorization_code'], ['matomo:admin'], Date::now()->getDatetime(), Date::now()->addHour(1)->getDatetime());

        $this->assertFalse($isAdded);
        $row = $this->clientModel->find(self::CLIENT_ID);
        $this->assertSame('Test Connector', $row['name']);
        $this->assertSame([self::REDIRECT_URI], $row['redirect_uris']);
    }

    public function test_resolve_rejectsAResponseWithoutTheFinalUrl()
    {
        FakeCimdDocumentFetcher::serve(self::CLIENT_ID, 200, (string) json_encode(self::makeDocument()), [], '');

        $this->assertResolveFails(CimdClientException::INVALID);
    }

    public function test_resolve_addsNoClientOnceTheLimitIsReached()
    {
        for ($i = 0; $i < CimdClientResolver::MAX_CLIENTS; $i++) {
            $this->clientModel->addMetadataDocumentClient('https://c' . $i . '.example/client.json', 'C', [self::REDIRECT_URI], ['authorization_code'], ['matomo:admin'], Date::now()->getDatetime(), Date::now()->addHour(1)->getDatetime());
        }
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, self::makeDocument());

        $this->assertResolveFails(CimdClientException::NOT_ALLOWED);
        $this->assertSame([], FakeCimdDocumentFetcher::$requests);
    }

    public function test_resolve_blocksAPausedClientWithoutFetching()
    {
        $this->storeClient();
        $this->expireClient();
        $this->clientModel->setActive(self::CLIENT_ID, false);
        FakeCimdDocumentFetcher::reset();

        $this->assertResolveFails(CimdClientException::NOT_ALLOWED, true);
        $this->assertSame([], FakeCimdDocumentFetcher::$requests);
    }

    /**
     * @dataProvider getCacheControlHeaders
     */
    public function test_register_keepsTheDocumentAsLongAsCacheControlSaysWithinLimits(array $headers, int $expectedSeconds)
    {
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, self::makeDocument(), $headers);

        $this->resolver->resolve(self::CLIENT_ID, true);
        $this->resolver->register(self::CLIENT_ID);

        $row = $this->clientModel->find(self::CLIENT_ID);
        $this->assertSame($expectedSeconds, strtotime($row['metadata_expires_at']) - strtotime($row['metadata_fetched_at']));
    }

    public function getCacheControlHeaders(): array
    {
        return [
            'none' => [[], 3600],
            'max-age' => [['Cache-Control' => 'public, max-age=7200'], 7200],
            'below the minimum' => [['Cache-Control' => 'max-age=5'], 300],
            'above the maximum' => [['Cache-Control' => 'max-age=99999999'], 86400],
            'no-store' => [['Cache-Control' => 'no-store'], 300],
            'no-cache' => [['Cache-Control' => 'no-cache, max-age=7200'], 300],
        ];
    }

    public function test_clientRepository_answersAnUnregisteredClientWithNoClient()
    {
        $repository = StaticContainer::get(ClientRepository::class);

        $this->assertNull($repository->getClientEntity(self::CLIENT_ID));
        $this->assertFalse($repository->validateClient(self::CLIENT_ID, null, 'authorization_code'));
    }

    public function test_clientRepository_answersATransientFailureWithServiceUnavailable()
    {
        $this->storeClient();
        $this->expireClient();
        FakeCimdDocumentFetcher::fail(self::CLIENT_ID, new \Exception('timeout'));

        try {
            StaticContainer::get(ClientRepository::class)->getClientEntity(self::CLIENT_ID);
            $this->fail('expected an exception');
        } catch (OAuthServerException $e) {
            $this->assertSame(503, $e->getHttpStatusCode());
            $this->assertSame('temporarily_unavailable', $e->getErrorType());
        }
    }

    public function test_clientRepository_validatesAStoredClientForItsGrantTypesOnly()
    {
        $this->storeClient();
        $repository = StaticContainer::get(ClientRepository::class);

        $this->assertTrue($repository->validateClient(self::CLIENT_ID, null, 'refresh_token'));
        $this->assertFalse($repository->validateClient(self::CLIENT_ID, null, 'client_credentials'));
    }

    private function storeClient(): void
    {
        FakeCimdDocumentFetcher::serveDocument(self::CLIENT_ID, self::makeDocument());
        $this->resolver->resolve(self::CLIENT_ID, true);
        $this->resolver->register(self::CLIENT_ID);

        // a new resolver, as a later request would use
        $this->resolver = $this->makeResolver();
    }

    private function makeRecordingCache(): Lazy
    {
        return new class (new ArrayCache()) extends Lazy {
            public array $lifetimes = [];

            public function save($id, $data, $lifeTime = 0)
            {
                $this->lifetimes[$id] = $lifeTime;

                return parent::save($id, $data, $lifeTime);
            }
        };
    }

    private function makeResolver(array $parameters = []): CimdClientResolver
    {
        return StaticContainer::getContainer()->make(CimdClientResolver::class, $parameters);
    }

    private function expireClient(): void
    {
        Cache::getLazyCache()->flushAll();

        Db::query(
            'UPDATE ' . Common::prefixTable('oauth2_client') . ' SET metadata_fetched_at = ?, metadata_expires_at = ? WHERE client_id = ?',
            [Date::now()->subHour(2)->getDatetime(), Date::now()->subHour(1)->getDatetime(), self::CLIENT_ID]
        );
    }

    private function insertRefreshToken(string $tokenId): void
    {
        Db::query(
            'INSERT INTO ' . Common::prefixTable('oauth2_access_token') . ' (token_id, user_login, client_id, scopes, revoked, expires_at, created_at) VALUES (?, ?, ?, ?, 0, ?, ?)',
            ['cimd-access', 'superUserLogin', self::CLIENT_ID, '["matomo:read"]', Date::now()->addHour(1)->getDatetime(), Date::now()->getDatetime()]
        );
        Db::query(
            'INSERT INTO ' . Common::prefixTable('oauth2_refresh_token') . ' (token_id, access_token_id, revoked, expires_at, created_at) VALUES (?, ?, 0, ?, ?)',
            [$tokenId, 'cimd-access', Date::now()->addHour(1)->getDatetime(), Date::now()->getDatetime()]
        );
    }

    private function captureAddedClientEvents(): \ArrayObject
    {
        $events = new \ArrayObject();
        Piwik::addAction('OAuth2.addCimdClient.end', function ($activityData) use ($events) {
            $events[] = $activityData;
        });

        return $events;
    }

    private function assertResolveFails(string $reason, bool $allowUnregistered = true, string $clientId = self::CLIENT_ID): void
    {
        try {
            $this->resolver->resolve($clientId, $allowUnregistered);
            $this->fail('expected the client to be rejected with ' . $reason);
        } catch (CimdClientException $e) {
            $this->assertSame($reason, $e->getReason());
        }
    }

    public function provideContainerConfig()
    {
        return [
            'Piwik\Access' => new FakeAccess(),
            CimdDocumentFetcher::class => \DI\autowire(FakeCimdDocumentFetcher::class),
        ];
    }
}

CimdClientTest::$fixture = new OAuth2Fixture();
