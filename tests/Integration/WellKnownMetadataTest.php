<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\OAuth2\tests\Integration;

use Piwik\Common;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Plugins\OAuth2\Controller;
use Piwik\Plugins\OAuth2\Repositories\ScopeRepository;
use Piwik\Plugins\OAuth2\Service\AuthorizationServerMetadata;
use Piwik\Plugins\OAuth2\SystemSettings;
use Piwik\Plugins\OAuth2\tests\Fixtures\OAuth2Fixture;

/**
 * @group OAuth2
 * @group WellKnownMetadata
 * @group Plugins
 */
class WellKnownMetadataTest extends \Piwik\Tests\Framework\TestCase\IntegrationTestCase
{
    public static $fixture = null;

    /** Enables the metadata-extension observer for a single test without affecting the others. */
    public static bool $extendMetadata = false;

    private SystemSettings $settings;

    public function setUp(): void
    {
        parent::setUp();

        $this->settings = new SystemSettings();

        // Resolve the host from the request without trusted-host validation so the
        // simulated requests below produce predictable issuer URLs.
        Config::getInstance()->General['enable_trusted_host_check'] = 0;
        $this->simulateRequest('matomo.example', AuthorizationServerMetadata::WELL_KNOWN_PATH);
    }

    public function test_build_returnsFullMetadataForDefaultConfiguration()
    {
        $metadata = $this->makeMetadata()->build();

        $this->assertSame('https://matomo.example', $metadata['issuer']);
        $this->assertSame('https://matomo.example/index.php?module=OAuth2&action=authorize', $metadata['authorization_endpoint']);
        $this->assertSame('https://matomo.example/index.php?module=OAuth2&action=token', $metadata['token_endpoint']);
        $this->assertSame(['matomo:read', 'matomo:write', 'matomo:admin'], $metadata['scopes_supported']);
        $this->assertSame(['code'], $metadata['response_types_supported']);
        $this->assertSame(['S256', 'plain'], $metadata['code_challenge_methods_supported']);
        $this->assertSame(['authorization_code', 'client_credentials', 'refresh_token'], $metadata['grant_types_supported']);
        $this->assertSame(['client_secret_basic', 'client_secret_post', 'none'], $metadata['token_endpoint_auth_methods_supported']);
        $this->assertTrue($metadata['authorization_response_iss_parameter_supported']);
        $this->assertArrayNotHasKey('client_id_metadata_document_supported', $metadata);
    }

    public function test_build_announcesClientMetadataDocumentsOnlyWhenEnabledWithAllowedHosts()
    {
        $this->settings->enableClientMetadataDocuments->setValue(true);

        $this->assertArrayNotHasKey('client_id_metadata_document_supported', $this->makeMetadata()->build());

        $this->settings->clientMetadataDocumentHosts->setValue(['connector.example']);

        $this->assertTrue($this->makeMetadata()->build()['client_id_metadata_document_supported']);

        $this->settings->enableAuthorizationCode->setValue(false);

        $this->assertArrayNotHasKey('client_id_metadata_document_supported', $this->makeMetadata()->build());
    }

    public function test_build_resolvesIssuerForSubdirectoryInstall_rfc8414Form()
    {
        // RFC 8414: well-known string inserted between host and the issuer's path component.
        $this->simulateRequest('matomo.example', AuthorizationServerMetadata::WELL_KNOWN_PATH . '/analytics');

        $metadata = $this->makeMetadata()->build();

        $this->assertSame('https://matomo.example/analytics', $metadata['issuer']);
        $this->assertSame('https://matomo.example/analytics/index.php?module=OAuth2&action=token', $metadata['token_endpoint']);
    }

    public function test_build_resolvesIssuerForSubdirectoryInstall_appendedForm()
    {
        // Appended (OpenID-Connect style) form, also accepted.
        $this->simulateRequest('matomo.example', '/analytics' . AuthorizationServerMetadata::WELL_KNOWN_PATH);

        $metadata = $this->makeMetadata()->build();

        $this->assertSame('https://matomo.example/analytics', $metadata['issuer']);
        $this->assertSame('https://matomo.example/analytics/index.php?module=OAuth2&action=token', $metadata['token_endpoint']);
    }

    public function test_build_usesMatomoBaseUrlWhenRequestedWithoutWellKnownPath()
    {
        // Direct requests, and rewrites that pass the rewritten URL on (e.g. some IIS setups).
        $this->simulateRequest('matomo.example', '/analytics/index.php?module=OAuth2&action=metadata');

        $this->assertSame('https://matomo.example/analytics', $this->makeMetadata()->build()['issuer']);
    }

    /**
     * @dataProvider getCleanRoutes
     */
    public function test_getIssuer_doesNotDependOnTheCleanRoutes(string $requestUri, string $expectedIssuer)
    {
        $this->simulateRequest('matomo.example', $requestUri);

        $this->assertSame($expectedIssuer, $this->makeMetadata()->getIssuer());
    }

    public function getCleanRoutes(): array
    {
        return [
            'authorize' => ['/oauth2/authorize?client_id=a', 'https://matomo.example'],
            'token' => ['/oauth2/token', 'https://matomo.example'],
            'trailing slash' => ['/oauth2/authorize/', 'https://matomo.example'],
            'subdirectory' => ['/analytics/oauth2/authorize', 'https://matomo.example/analytics'],
            'Matomo in a directory named oauth2' => ['/oauth2/index.php', 'https://matomo.example/oauth2'],
        ];
    }

    public function test_build_listsNoneOnlyWhenAPublicClientCanUseTheTokenEndpoint()
    {
        $this->settings->enableAuthorizationCode->setValue(false);
        $this->assertContains('none', $this->makeMetadata()->build()['token_endpoint_auth_methods_supported']);

        $this->settings->enableRefreshTokens->setValue(false);
        $this->assertSame(
            ['client_secret_basic', 'client_secret_post'],
            $this->makeMetadata()->build()['token_endpoint_auth_methods_supported']
        );
    }

    public function test_build_usesGivenIssuer()
    {
        $metadata = $this->makeMetadata()->build('https://other.example');

        $this->assertSame('https://other.example', $metadata['issuer']);
        $this->assertSame('https://other.example/index.php?module=OAuth2&action=token', $metadata['token_endpoint']);
    }

    public function test_build_omitsAuthorizationCodeMetadataWhenGrantDisabled()
    {
        $this->settings->enableAuthorizationCode->setValue(false);

        $metadata = $this->makeMetadata()->build();

        $this->assertArrayNotHasKey('authorization_endpoint', $metadata);
        $this->assertArrayNotHasKey('response_types_supported', $metadata);
        $this->assertArrayNotHasKey('code_challenge_methods_supported', $metadata);
        $this->assertArrayNotHasKey('authorization_response_iss_parameter_supported', $metadata);
        $this->assertSame(['client_credentials', 'refresh_token'], $metadata['grant_types_supported']);
    }

    public function test_build_reflectsDisabledGrants()
    {
        $this->settings->enableClientCredentials->setValue(false);
        $this->settings->enableRefreshTokens->setValue(false);

        $metadata = $this->makeMetadata()->build();

        $this->assertSame(['authorization_code'], $metadata['grant_types_supported']);
    }

    public function test_build_allowsOtherPluginsToExtendMetadataViaEvent()
    {
        self::$extendMetadata = true;

        try {
            $metadata = $this->makeMetadata()->build();
        } finally {
            self::$extendMetadata = false;
        }

        $this->assertSame('https://matomo.example/oauth/register', $metadata['registration_endpoint']);
        // The observer can also override values built by this plugin.
        $this->assertSame('https://matomo.example/oauth/token', $metadata['token_endpoint']);
    }

    public function test_metadataAction_mayOnlyBeCachedByTheClient()
    {
        // Its URLs come from the request's host, which a shared cache may not key on.
        $_SERVER['REQUEST_METHOD'] = 'GET';
        Common::$headersSentInTests = [];

        ob_start();
        try {
            StaticContainer::get(Controller::class)->metadata();
        } finally {
            $body = (string) ob_get_clean();
            unset($_SERVER['REQUEST_METHOD']);
        }

        $this->assertSame('private, max-age=3600', Common::getSentHeader('Cache-Control'));
        $this->assertSame('https://matomo.example', json_decode($body, true)['issuer']);
    }

    private function simulateRequest(string $host, string $requestUri): void
    {
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = $host;
        $_SERVER['REQUEST_URI'] = $requestUri;
    }

    private function makeMetadata(): AuthorizationServerMetadata
    {
        return new AuthorizationServerMetadata($this->settings, new ScopeRepository($this->settings));
    }

    public function provideContainerConfig()
    {
        return [
            'observers.global' => \DI\add(
                [
                    [
                        'OAuth2.authorizationServerMetadata',
                        \DI\value(
                            function (array &$metadata) {
                                if (!WellKnownMetadataTest::$extendMetadata) {
                                    return;
                                }
                                $metadata['registration_endpoint'] = 'https://matomo.example/oauth/register';
                                $metadata['token_endpoint'] = 'https://matomo.example/oauth/token';
                            }
                        ),
                    ],
                ]
            ),
        ];
    }
}

WellKnownMetadataTest::$fixture = new OAuth2Fixture();
