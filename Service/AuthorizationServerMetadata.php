<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\OAuth2\Service;

use Piwik\Piwik;
use Piwik\Plugins\OAuth2\Repositories\ScopeRepository;
use Piwik\Plugins\OAuth2\SystemSettings;
use Piwik\Url;

/**
 * Builds the OAuth 2.0 Authorization Server Metadata document served at
 * /.well-known/oauth-authorization-server as defined by RFC 8414.
 *
 * @link https://datatracker.ietf.org/doc/html/rfc8414
 */
class AuthorizationServerMetadata
{
    /**
     * Discovery path (RFC 8414). On root installs it is served from the static copy written by
     * DiscoveryFile; otherwise a web server rule forwards it to the metadata controller action,
     * see the plugin README.
     */
    public const WELL_KNOWN_PATH = '/.well-known/oauth-authorization-server';

    private const CLEAN_ROUTE_PATTERN = '~/oauth2/(authorize|token)/?$~';

    public function __construct(
        private SystemSettings $settings,
        private ScopeRepository $scopeRepository
    ) {
    }

    /**
     * @param string|null $issuer Issuer to describe, without trailing slash. Resolved from the
     *                            current request when not given.
     * @return array<string, mixed> JSON-serializable metadata document.
     */
    public function build(?string $issuer = null): array
    {
        $issuer = $issuer ?? $this->getIssuer();
        $baseUrl = $issuer . '/';

        $authorizationCodeEnabled = (bool) $this->settings->enableAuthorizationCode->getValue();
        $clientCredentialsEnabled = (bool) $this->settings->enableClientCredentials->getValue();
        $refreshTokensEnabled = (bool) $this->settings->enableRefreshTokens->getValue();

        $grantTypes = [];
        if ($authorizationCodeEnabled) {
            $grantTypes[] = 'authorization_code';
        }
        if ($clientCredentialsEnabled) {
            $grantTypes[] = 'client_credentials';
        }
        if ($refreshTokensEnabled) {
            $grantTypes[] = 'refresh_token';
        }

        $metadata = ['issuer' => $issuer];

        if ($authorizationCodeEnabled) {
            $metadata['authorization_endpoint'] = $baseUrl . 'index.php?module=OAuth2&action=authorize';
        }

        $metadata['token_endpoint'] = $baseUrl . 'index.php?module=OAuth2&action=token';
        $metadata['scopes_supported'] = $this->scopeRepository->getAllowedScopeIds();

        if ($authorizationCodeEnabled) {
            $metadata['response_types_supported'] = ['code'];
            $metadata['code_challenge_methods_supported'] = ['S256', 'plain'];
        }

        $metadata['grant_types_supported'] = $grantTypes;
        $metadata['token_endpoint_auth_methods_supported'] = ['client_secret_basic', 'client_secret_post'];

        if ($authorizationCodeEnabled || $refreshTokensEnabled) {
            $metadata['token_endpoint_auth_methods_supported'][] = 'none';
        }

        if ($authorizationCodeEnabled) {
            $metadata['authorization_response_iss_parameter_supported'] = true;

            if (
                $this->settings->enableClientMetadataDocuments->getValue()
                && !empty(SystemSettings::normalizeHosts($this->settings->clientMetadataDocumentHosts->getValue()))
            ) {
                $metadata['client_id_metadata_document_supported'] = true;
            }
        }

        /**
         * Triggered after the OAuth 2.0 Authorization Server Metadata document (RFC 8414) is built.
         *
         * The document is served at `/.well-known/oauth-authorization-server`, and is also written to
         * a static file outside of any request (by a console command, an update, a scheduled task or
         * a plugin activation). Listeners must therefore not build values from the current request,
         * but from the `issuer` in the document or from Matomo's settings.
         *
         * Other plugins (e.g. an MCP or AI integration) can use this to add or override fields,
         * such as `registration_endpoint`, `introspection_endpoint`, `revocation_endpoint`,
         * `jwks_uri`, or any custom discovery metadata. Listeners must not change `issuer`: the
         * `iss` parameter of authorization responses always uses the issuer of the Matomo URL.
         *
         * @param array &$metadata The JSON-serializable metadata document.
         */
        Piwik::postEvent('OAuth2.authorizationServerMetadata', [&$metadata]);

        return $metadata;
    }

    /**
     * Returns the issuer for the current request, also sent as `iss` in authorization responses.
     */
    public function getIssuer(): string
    {
        $currentUrl = Url::getCurrentUrlWithoutQueryString();

        // The issuer is the current request URL with the well-known segment removed.
        // RFC 8414 (section 3.1) inserts that segment between the host and the issuer's path
        // component (e.g. https://host/.well-known/oauth-authorization-server/sub => issuer
        // https://host/sub), while the appended form (https://host/sub/.well-known/...) is also
        // seen in practice. Removing the segment wherever it appears yields the issuer for both,
        // and resolves the host and any subdirectory automatically.
        if (strpos($currentUrl, self::WELL_KNOWN_PATH) !== false) {
            return rtrim(str_replace(self::WELL_KNOWN_PATH, '', $currentUrl), '/');
        }

        // Requested through one of the optional clean routes, by a rewrite that keeps the original path.
        if (preg_match(self::CLEAN_ROUTE_PATTERN, $currentUrl) === 1) {
            return (string) preg_replace(self::CLEAN_ROUTE_PATTERN, '', $currentUrl);
        }

        // Requested as index.php?module=OAuth2&action=metadata, either directly or through a
        // rewrite that doesn't keep the original path, so the issuer is the Matomo base URL.
        return rtrim(Url::getCurrentUrlWithoutFileName(), '/');
    }
}
