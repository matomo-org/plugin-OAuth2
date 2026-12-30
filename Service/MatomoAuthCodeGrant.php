<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\OAuth2\Service;

use DateInterval;
use Matomo\Dependencies\OAuth2\League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use Matomo\Dependencies\OAuth2\League\OAuth2\Server\Entities\ClientEntityInterface;
use Matomo\Dependencies\OAuth2\League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use Matomo\Dependencies\OAuth2\League\OAuth2\Server\Grant\AuthCodeGrant;
use Matomo\Dependencies\OAuth2\League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use Matomo\Dependencies\OAuth2\League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use Matomo\Dependencies\OAuth2\Psr\Http\Message\ServerRequestInterface;
use Piwik\Plugins\OAuth2\Entities\ClientEntity;
use Piwik\Plugins\OAuth2\Model\ClientModel;

class MatomoAuthCodeGrant extends AuthCodeGrant
{
    public function __construct(
        AuthCodeRepositoryInterface $authCodeRepository,
        RefreshTokenRepositoryInterface $refreshTokenRepository,
        DateInterval $authCodeTTL,
        private bool $refreshTokensEnabled,
        private string $issuer
    ) {
        parent::__construct($authCodeRepository, $refreshTokenRepository, $authCodeTTL);
    }

    /**
     * Adds the issuer to every authorization response, successful or not (RFC 9207).
     */
    public function makeRedirectUri(string $uri, array $params = [], string $queryDelimiter = '?'): string
    {
        return parent::makeRedirectUri($uri, $params + ['iss' => $this->issuer], $queryDelimiter);
    }

    /**
     * Accepts any port of `http://localhost` for a client from a metadata document, as the library
     * does for loopback IP addresses. Such a client cannot register the port it listens on.
     */
    protected function validateRedirectUri(string $redirectUri, ClientEntityInterface $client, ServerRequestInterface $request): void
    {
        if (
            $client instanceof ClientEntity
            && $client->type === ClientModel::TYPE_METADATA_DOCUMENT
            && $this->matchesLocalhostUri($redirectUri, (array) $client->getRedirectUri())
        ) {
            return;
        }

        parent::validateRedirectUri($redirectUri, $client, $request);
    }

    private function matchesLocalhostUri(string $redirectUri, array $allowedRedirectUris): bool
    {
        $target = $this->getLocalhostTarget($redirectUri);
        if ($target === null) {
            return false;
        }

        foreach ($allowedRedirectUris as $allowedRedirectUri) {
            if ($this->getLocalhostTarget($allowedRedirectUri) === $target) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the path and query of an `http://localhost` URI, or null for any other URI.
     */
    private function getLocalhostTarget(string $uri): ?string
    {
        if (
            parse_url($uri) === false
            || preg_match('~^http://localhost(?::\d{1,5})?((?:[/?][^#]*)?)\z~', $uri, $matches) !== 1
        ) {
            return null;
        }

        return $matches[1];
    }

    protected function issueRefreshToken(AccessTokenEntityInterface $accessToken): ?RefreshTokenEntityInterface
    {
        if (!$this->refreshTokensEnabled) {
            return null;
        }

        return parent::issueRefreshToken($accessToken);
    }
}
