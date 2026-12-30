<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\OAuth2\tests\Integration;

use Piwik\Cache;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Http\EgressHostValidator;
use Piwik\Piwik;
use Piwik\Plugins\OAuth2\Service\CimdClientException;
use Piwik\Plugins\OAuth2\Service\CimdClientResolver;
use Piwik\Plugins\OAuth2\Service\CimdDocumentFetcher;
use Piwik\Plugins\OAuth2\SystemSettings;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Version;

/**
 * @group OAuth2
 * @group CimdClient
 * @group Plugins
 */
class CimdDocumentFetcherTest extends \Piwik\Tests\Framework\TestCase\IntegrationTestCase
{
    private const CLIENT_ID = 'https://connector.example/oauth/client.json';

    /**
     * @var string[]
     */
    private static array $resolvedIps = [];

    private ?array $sentRequest = null;

    /**
     * @var string[]
     */
    private array $requestedUrls = [];

    private array $backupServer = [];

    public function setUp(): void
    {
        parent::setUp();

        Cache::getLazyCache()->flushAll();
        $this->backupServer = $_SERVER;

        Config::getInstance()->General['enable_trusted_host_check'] = 0;
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'matomo.example';
        $_SERVER['REQUEST_URI'] = '/index.php';
        $_SERVER['HTTP_USER_AGENT'] = 'TestBrowser/1.0';

        $settings = StaticContainer::get(SystemSettings::class);
        $settings->enableClientMetadataDocuments->setValue(true);
        $settings->clientMetadataDocumentHosts->setValue([(string) parse_url(self::CLIENT_ID, PHP_URL_HOST)]);

        self::$resolvedIps = ['93.184.215.14'];
        $this->sentRequest = null;

        $this->requestedUrls = [];

        Piwik::addAction('Http.sendHttpRequest', function ($url, $params, &$response, &$status, &$headers) {
            $this->requestedUrls[] = $url;

            if ($url !== self::CLIENT_ID) {
                return;
            }

            $this->sentRequest = $params;
            $response = '{}';
            $status = 200;
            $headers = ['content-type' => 'application/json'];
        });
    }

    public function tearDown(): void
    {
        $_SERVER = $this->backupServer;

        parent::tearDown();
    }

    public function test_fetch_sendsTheMatomoUserAgentInsteadOfTheBrowserOne()
    {
        StaticContainer::get(CimdDocumentFetcher::class)->fetch(self::CLIENT_ID);

        $this->assertNotNull($this->sentRequest);
        $this->assertSame('Matomo/' . Version::VERSION, $this->sentRequest['userAgent']);
        $this->assertStringNotContainsString('TestBrowser', implode("\n", $this->sentRequest['headers']));
    }

    public function test_fetch_asksForTheSsrfSafeRequest()
    {
        StaticContainer::get(CimdDocumentFetcher::class)->fetch(self::CLIENT_ID);

        $this->assertTrue($this->sentRequest['validateEgressIp']);
    }

    public function test_fetch_asksForJson()
    {
        StaticContainer::get(CimdDocumentFetcher::class)->fetch(self::CLIENT_ID);

        $this->assertContains('Accept: application/json', $this->sentRequest['headers']);
    }

    public function test_fetch_makesOneRequestAndReportsARedirectWithoutFollowingIt()
    {
        $this->allowTheTestHost();
        $url = Fixture::getRootUrl() . 'tests/resources/redirector.php?redirects=1';

        $response = StaticContainer::get(CimdDocumentFetcher::class)->fetch($url);

        $this->assertSame([$url], $this->requestedUrls);
        $this->assertTrue($response['redirected']);
    }

    public function test_fetch_reportsAResponseWithoutARedirectAsNotRedirected()
    {
        $this->allowTheTestHost();
        $url = Fixture::getRootUrl() . 'tests/resources/redirector.php?redirects=0';

        $response = StaticContainer::get(CimdDocumentFetcher::class)->fetch($url);

        $this->assertSame(200, $response['status']);
        $this->assertFalse($response['redirected']);
        $this->assertSame($url, $response['effectiveUrl']);
    }

    public function test_resolve_rejectsARedirectStatusWithoutALocation()
    {
        Piwik::addAction('Http.sendHttpRequest', function ($url, $params, &$response, &$status) {
            $response = '';
            $status = 302;
        });

        try {
            StaticContainer::get(CimdClientResolver::class)->resolve(self::CLIENT_ID, true);
            $this->fail('expected the client to be rejected');
        } catch (CimdClientException $e) {
            $this->assertSame(CimdClientException::NO_DOCUMENT, $e->getReason());
        }

        $this->assertSame([self::CLIENT_ID], $this->requestedUrls);
    }

    public function test_resolve_reportsAHostThatCannotBeResolvedAsUnavailable()
    {
        self::$resolvedIps = [];

        try {
            StaticContainer::get(CimdClientResolver::class)->resolve(self::CLIENT_ID, true);
            $this->fail('expected the client to be rejected');
        } catch (CimdClientException $e) {
            $this->assertSame(CimdClientException::UNAVAILABLE, $e->getReason());
        }

        $this->assertNull($this->sentRequest);
    }

    private function allowTheTestHost(): void
    {
        $host = (string) parse_url(Fixture::getRootUrl(), PHP_URL_HOST);
        $allowedRanges = ['127.0.0.1', '::1'];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $allowedRanges[] = $host;
        } else {
            $allowedRanges = array_merge($allowedRanges, gethostbynamel($host) ?: []);
        }

        StaticContainer::getContainer()->set(
            EgressHostValidator::class,
            new EgressHostValidator(null, array_unique($allowedRanges))
        );
    }

    public function provideContainerConfig()
    {
        return [
            'Piwik\Access' => new FakeAccess(),
            EgressHostValidator::class => \DI\factory(function () {
                return new EgressHostValidator(function () {
                    return self::$resolvedIps;
                }, []);
            }),
        ];
    }
}
