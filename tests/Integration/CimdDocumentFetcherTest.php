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
        $settings->clientMetadataDocumentHosts->setValue([]);

        self::$resolvedIps = ['93.184.215.14'];
        $this->sentRequest = null;

        Piwik::addAction('Http.sendHttpRequest', function ($url, $params, &$response, &$status, &$headers) {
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
