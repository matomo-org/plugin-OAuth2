<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\OAuth2;

use Piwik\Http\BadRequestException;
use Piwik\Piwik;
use Piwik\Settings\FieldConfig;
use Piwik\Settings\Plugin\SystemSettings as BaseSystemSettings;
use Piwik\Settings\Setting;

class SystemSettings extends BaseSystemSettings
{
    public Setting $accessTokenTtl;
    public Setting $refreshTokenTtl;
    public Setting $authCodeTtl;
    public Setting $enableAuthorizationCode;
    public Setting $enableClientCredentials;
    public Setting $enableRefreshTokens;
    public Setting $defaultScopes;
    public Setting $enableClientMetadataDocuments;
    public Setting $clientMetadataDocumentHosts;

    public const MAX_CLIENT_METADATA_DOCUMENT_HOSTS = 100;

    protected function init()
    {
        $this->title = Piwik::translate('OAuth2_SystemSettingOauthTitle');
        $this->accessTokenTtl = $this->makeSetting('accessTokenTtl', 3600, FieldConfig::TYPE_INT, function (FieldConfig $field) {
            $field->title = Piwik::translate('OAuth2_SystemSettingOAuthAccessTokenLifetimeTitle');
            $field->description = Piwik::translate('OAuth2_SystemSettingOAuthAccessTokenLifetimeDescription');
            $field->uiControl = FieldConfig::UI_CONTROL_TEXT;
            $field->validate = function ($value) {
                if ($value <= 0 || !is_numeric($value)) {
                    throw new \Exception(Piwik::translate('OAuth2_InvalidNumericValueException'));
                }
            };
        });

        $this->refreshTokenTtl = $this->makeSetting('refreshTokenTtl', 2592000, FieldConfig::TYPE_INT, function (FieldConfig $field) {
            $field->title = Piwik::translate('OAuth2_SystemSettingOAuthRefreshTokenLifetimeTitle');
            $field->description = Piwik::translate('OAuth2_SystemSettingOAuthRefreshTokenLifetimeDescription');
            $field->uiControl = FieldConfig::UI_CONTROL_TEXT;
            $field->validate = function ($value) {
                if ($value <= 0 || !is_numeric($value)) {
                    throw new \Exception(Piwik::translate('OAuth2_InvalidNumericValueException'));
                }
            };
        });

        $this->authCodeTtl = $this->makeSetting('authCodeTtl', 600, FieldConfig::TYPE_INT, function (FieldConfig $field) {
            $field->title = Piwik::translate('OAuth2_SystemSettingOAuthAuthorizationCodeLifetimeTitle');
            $field->description = Piwik::translate('OAuth2_SystemSettingOAuthAuthorizationCodeLifetimeDescription');
            $field->uiControl = FieldConfig::UI_CONTROL_TEXT;
            $field->validate = function ($value) {
                if ($value <= 0 || !is_numeric($value)) {
                    throw new \Exception(Piwik::translate('OAuth2_InvalidNumericValueException'));
                }
            };
        });

        $this->enableAuthorizationCode = $this->makeSetting('enableAuthorizationCode', true, FieldConfig::TYPE_BOOL, function (FieldConfig $field) {
            $field->title = Piwik::translate('OAuth2_SystemSettingOAuthEnableAuthorizationCodeTitle');
        });

        $this->enableClientCredentials = $this->makeSetting('enableClientCredentials', true, FieldConfig::TYPE_BOOL, function (FieldConfig $field) {
            $field->title = Piwik::translate('OAuth2_SystemSettingOAuthEnableAClientCredentialsTitle');
        });

        $this->enableRefreshTokens = $this->makeSetting('enableRefreshTokens', true, FieldConfig::TYPE_BOOL, function (FieldConfig $field) {
            $field->title = Piwik::translate('OAuth2_SystemSettingOAuthEnableRefreshTokenTitle');
        });

        $scopes = OAuth2::getScopeDescriptions();
        $defaultScopes = $scopes;
        unset($defaultScopes['matomo:superuser']);
        $this->defaultScopes = $this->makeSetting('defaultScopes', array_keys($defaultScopes), FieldConfig::TYPE_ARRAY, function (FieldConfig $field) use ($scopes) {
            $field->title = Piwik::translate('OAuth2_SystemSettingOAuthScopeTitle');
            $field->description = Piwik::translate('OAuth2_SystemSettingOAuthScopeDescription');
            $field->uiControl = FieldConfig::UI_CONTROL_CHECKBOX;
            $field->availableValues = $scopes;
        });

        $this->enableClientMetadataDocuments = $this->makeSetting('enableClientMetadataDocuments', false, FieldConfig::TYPE_BOOL, function (FieldConfig $field) {
            $field->title = Piwik::translate('OAuth2_SystemSettingEnableClientMetadataDocumentsTitle');
            $field->description = Piwik::translate('OAuth2_SystemSettingEnableClientMetadataDocumentsDescription');
        });

        $this->clientMetadataDocumentHosts = $this->makeSetting('clientMetadataDocumentHosts', [], FieldConfig::TYPE_ARRAY, function (FieldConfig $field) {
            $field->title = Piwik::translate('OAuth2_SystemSettingClientMetadataDocumentHostsTitle');
            $field->description = Piwik::translate('OAuth2_SystemSettingClientMetadataDocumentHostsDescription');
            $field->uiControl = FieldConfig::UI_CONTROL_TEXTAREA;
            $field->condition = 'enableClientMetadataDocuments';
            $field->validate = function ($value) {
                if (!is_array($value) || count(array_filter($value, 'is_scalar')) !== count($value)) {
                    throw new BadRequestException(Piwik::translate('OAuth2_ClientMetadataDocumentHostInvalid'));
                }

                $hosts = self::normalizeHosts($value);

                if (empty($hosts) && $this->enableClientMetadataDocuments->getValue()) {
                    throw new BadRequestException(Piwik::translate('OAuth2_ClientMetadataDocumentHostsRequired'));
                }

                if (count($hosts) > self::MAX_CLIENT_METADATA_DOCUMENT_HOSTS) {
                    throw new BadRequestException(Piwik::translate(
                        'OAuth2_ClientMetadataDocumentHostsTooMany',
                        [self::MAX_CLIENT_METADATA_DOCUMENT_HOSTS]
                    ));
                }

                foreach ($hosts as $host) {
                    if (!self::isHostName($host)) {
                        throw new BadRequestException(Piwik::translate('OAuth2_ClientMetadataDocumentHostInvalid'));
                    }
                }
            };
            $field->transform = function ($value) {
                return self::normalizeHosts($value);
            };
        });
    }

    public static function normalizeHosts($value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $hosts = array_map(static function ($host) {
            return is_scalar($host) ? strtolower(trim((string) $host)) : '';
        }, $value);

        return array_values(array_unique(array_filter($hosts, static function (string $host): bool {
            return $host !== '';
        })));
    }

    public static function isHostName(string $host): bool
    {
        return strlen($host) <= 253
            && preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $host) === 1;
    }
}
