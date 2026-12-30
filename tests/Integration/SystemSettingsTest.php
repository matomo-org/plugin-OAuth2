<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\OAuth2\tests\Integration;

use Piwik\Plugins\OAuth2\Repositories\ScopeRepository;
use Piwik\Plugins\OAuth2\SystemSettings;
use Piwik\Plugins\OAuth2\tests\Fixtures\OAuth2Fixture;

/**
 * @group OAuth2
 * @group SystemSettings
 * @group Plugins
 */
class SystemSettingsTest extends \Piwik\Tests\Framework\TestCase\IntegrationTestCase
{
    public static $fixture = null;

    private SystemSettings $settings;

    public function setUp(): void
    {
        parent::setUp();

        $this->settings = new SystemSettings();
    }

    public function test_defaults_areConfigured()
    {
        $this->assertSame(3600, $this->settings->accessTokenTtl->getValue());
        $this->assertSame(2592000, $this->settings->refreshTokenTtl->getValue());
        $this->assertSame(600, $this->settings->authCodeTtl->getValue());
        $this->assertTrue($this->settings->enableAuthorizationCode->getValue());
        $this->assertTrue($this->settings->enableClientCredentials->getValue());
        $this->assertTrue($this->settings->enableRefreshTokens->getValue());
        $this->assertSame(
            ['matomo:read', 'matomo:write', 'matomo:admin'],
            $this->settings->defaultScopes->getValue()
        );
        $this->assertFalse($this->settings->enableClientMetadataDocuments->getValue());
        $this->assertSame([], $this->settings->clientMetadataDocumentHosts->getValue());
    }

    public function test_clientMetadataDocumentHosts_areNormalized()
    {
        $this->settings->clientMetadataDocumentHosts->setValue([' ChatGPT.com ', '', 'chatgpt.com', 'sub.example-host.org']);

        $this->assertSame(['chatgpt.com', 'sub.example-host.org'], $this->settings->clientMetadataDocumentHosts->getValue());
    }

    /**
     * @dataProvider getEmptyHostLists
     */
    public function test_clientMetadataDocumentHosts_areRequiredWhileTheSettingIsOn(array $hosts)
    {
        $this->settings->clientMetadataDocumentHosts->setValue($hosts);
        $this->assertSame([], $this->settings->clientMetadataDocumentHosts->getValue());

        $this->settings->enableClientMetadataDocuments->setValue(true);

        $this->expectException(\Piwik\Http\BadRequestException::class);
        $this->expectExceptionMessage('OAuth2_ClientMetadataDocumentHostsRequired');

        $this->settings->clientMetadataDocumentHosts->setValue($hosts);
    }

    public function getEmptyHostLists(): array
    {
        return [
            'no entry' => [[]],
            'blank entries' => [['', ' ']],
        ];
    }

    /**
     * @dataProvider getInvalidHostLists
     */
    public function test_clientMetadataDocumentHosts_rejectInvalidValues(array $hosts)
    {
        $this->expectException(\Piwik\Http\BadRequestException::class);

        $this->settings->clientMetadataDocumentHosts->setValue($hosts);
    }

    public function test_clientMetadataDocumentHosts_rejectAValueThatIsNotAList()
    {
        $this->expectException(\Piwik\Http\BadRequestException::class);

        $this->settings->clientMetadataDocumentHosts->setValue('chatgpt.com');
    }

    public function getInvalidHostLists(): array
    {
        return [
            'scheme' => [['https://chatgpt.com']],
            'path' => [['chatgpt.com/oauth']],
            'port' => [['chatgpt.com:443']],
            'wildcard' => [['*.chatgpt.com']],
            'markup' => [['<b>chatgpt.com</b>']],
            'nested list' => [[['chatgpt.com']]],
            'label too long' => [[str_repeat('a', 64) . '.com']],
            'too many' => [array_map(static function (int $i) {
                return 'host' . $i . '.example';
            }, range(1, 101))],
        ];
    }

    public function test_customValues_canBeSaved()
    {
        $this->settings->accessTokenTtl->setValue(7200);
        $this->settings->refreshTokenTtl->setValue(86400);
        $this->settings->authCodeTtl->setValue(300);
        $this->settings->enableAuthorizationCode->setValue(false);
        $this->settings->enableClientCredentials->setValue(false);
        $this->settings->enableRefreshTokens->setValue(false);
        $this->settings->defaultScopes->setValue(['matomo:read', 'matomo:superuser']);
        $this->settings->save();

        $reloaded = new SystemSettings();

        $this->assertSame(7200, $reloaded->accessTokenTtl->getValue());
        $this->assertSame(86400, $reloaded->refreshTokenTtl->getValue());
        $this->assertSame(300, $reloaded->authCodeTtl->getValue());
        $this->assertFalse($reloaded->enableAuthorizationCode->getValue());
        $this->assertFalse($reloaded->enableClientCredentials->getValue());
        $this->assertFalse($reloaded->enableRefreshTokens->getValue());
        $this->assertSame(['matomo:read', 'matomo:superuser'], $reloaded->defaultScopes->getValue());
    }

    /**
     * @dataProvider getInvalidTtlValues
     */
    public function test_ttlSettings_rejectInvalidValues(string $property, int $value)
    {
        $this->expectException(\Exception::class);

        $this->settings->{$property}->setValue($value);
    }

    public function getInvalidTtlValues(): array
    {
        return [
            ['accessTokenTtl', 0],
            ['refreshTokenTtl', 0],
            ['authCodeTtl', 0],
            ['accessTokenTtl', -1],
            ['refreshTokenTtl', -1],
            ['authCodeTtl', -1],
        ];
    }

    public function test_scopeRepository_usesConfiguredScopes()
    {
        $this->settings->defaultScopes->setValue(['matomo:write', 'matomo:superuser']);
        $this->settings->save();

        $repository = new ScopeRepository(new SystemSettings());

        $this->assertSame(
            [
                'matomo:write' => ScopeRepository::getScopeDescriptions()['matomo:write'],
                'matomo:superuser' => ScopeRepository::getScopeDescriptions()['matomo:superuser'],
            ],
            $repository->describeScopes()
        );
    }
}

SystemSettingsTest::$fixture = new OAuth2Fixture();
