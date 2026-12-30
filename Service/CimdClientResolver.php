<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\OAuth2\Service;

use Matomo\Cache\Lazy;
use Piwik\Date;
use Piwik\Log\LoggerInterface;
use Piwik\Piwik;
use Piwik\Plugins\OAuth2\Entities\ClientEntity;
use Piwik\Plugins\OAuth2\Model\AccessTokenModel;
use Piwik\Plugins\OAuth2\Model\AuthCodeModel;
use Piwik\Plugins\OAuth2\Model\ClientModel;
use Piwik\Plugins\OAuth2\Model\RefreshTokenModel;
use Piwik\Plugins\OAuth2\SystemSettings;

/**
 * Resolves OAuth clients that identify themselves by the URL of a Client ID Metadata Document
 * (draft-ietf-oauth-client-id-metadata-document-03).
 */
class CimdClientResolver
{
    public const MAX_CLIENT_ID_LENGTH = 80;
    public const MAX_DOCUMENT_BYTES = 5120;
    public const MIN_CACHE_SECONDS = 300;
    public const MAX_CACHE_SECONDS = 86400;
    public const DEFAULT_CACHE_SECONDS = 3600;
    public const RETRY_AFTER_FAILURE_SECONDS = 60;
    public const MAX_CLIENTS = 1000;
    public const MAX_LOG_DETAIL_LENGTH = 255;

    /**
     * The scope a client from a metadata document can get at most. The superuser scope is never
     * granted to it, whatever the system settings allow.
     */
    public const CLIENT_SCOPES = ['matomo:admin'];

    private const SUPPORTED_GRANT_TYPES = ['authorization_code', 'refresh_token'];
    private const SHARED_SECRET_AUTH_METHODS = ['client_secret_basic', 'client_secret_post', 'client_secret_jwt'];
    private const LOOPBACK_HOSTS = ['127.0.0.1', '[::1]', 'localhost'];

    /**
     * Clients fetched in this request that are not stored yet, by client ID.
     *
     * @var array<string, array>
     */
    private array $unregisteredClients = [];

    public function __construct(
        private SystemSettings $settings,
        private ClientModel $clientModel,
        private CimdDocumentFetcher $fetcher,
        private RefreshTokenModel $refreshTokenModel,
        private AccessTokenModel $accessTokenModel,
        private AuthCodeModel $authCodeModel,
        private AuthorizationServerMetadata $metadata,
        private LoggerInterface $logger,
        private Lazy $cache
    ) {
    }

    public static function isUrlClientId(string $clientId): bool
    {
        return preg_match('~^[a-z][a-z0-9+.-]*://~i', $clientId) === 1;
    }

    /**
     * Whether the policy (system settings and the URL rules) currently allows this client. Does not
     * fetch the document.
     */
    public function isAllowed(string $clientId): bool
    {
        try {
            $this->checkPolicy($clientId);
        } catch (CimdClientException $e) {
            return false;
        }

        return true;
    }

    /**
     * Returns the client of a client ID URL. A client that is not stored yet is fetched only when
     * $allowUnregistered is true, and is kept for this request until register() stores it.
     */
    public function resolve(string $clientId, bool $allowUnregistered): ClientEntity
    {
        $this->checkPolicy($clientId);

        if (isset($this->unregisteredClients[$clientId])) {
            return $this->makeEntity($this->unregisteredClients[$clientId]);
        }

        $row = $this->clientModel->find($clientId);
        if ($row !== null) {
            // the column compares without case or accents, while a client ID must match exactly
            if ($row['client_id'] !== $clientId) {
                throw new CimdClientException(CimdClientException::NOT_ALLOWED);
            }

            return $this->resolveStoredClient($row);
        }

        if (!$allowUnregistered) {
            throw new CimdClientException(CimdClientException::NOT_REGISTERED);
        }

        if ($this->clientModel->countByType(ClientModel::TYPE_METADATA_DOCUMENT) >= self::MAX_CLIENTS) {
            $this->logRejection($clientId, CimdClientException::NOT_ALLOWED, 'too many clients');
            throw new CimdClientException(CimdClientException::NOT_ALLOWED);
        }

        if (!$this->clientModel->hasMetadataColumns()) {
            $this->logRejection($clientId, CimdClientException::UNAVAILABLE, 'the database update of this plugin is pending');
            throw new CimdClientException(CimdClientException::UNAVAILABLE);
        }

        $client = $this->loadClient($clientId);
        $this->unregisteredClients[$clientId] = $client;

        return $this->makeEntity($client);
    }

    /**
     * Stores a client that resolve() fetched in this request. Does nothing for a stored client.
     */
    public function register(string $clientId): void
    {
        if (!isset($this->unregisteredClients[$clientId])) {
            return;
        }

        $client = $this->unregisteredClients[$clientId];
        $isAdded = $this->clientModel->addMetadataDocumentClient(
            $client['client_id'],
            $client['name'],
            $client['redirect_uris'],
            $client['grant_types'],
            self::CLIENT_SCOPES,
            $client['fetched_at'],
            $client['expires_at']
        );
        unset($this->unregisteredClients[$clientId]);

        if (!$isAdded) {
            return;
        }

        $this->revokeCredentials($client['client_id']);

        /**
         * Triggered after an OAuth client that identifies itself by the URL of its client metadata
         * document was added, when a user allowed its first authorization request.
         *
         * Used by the plugin itself to record the new client in the activity log.
         *
         * **Example**
         *
         *     Piwik::addAction('OAuth2.addCimdClient.end', function (array $activityData) {
         *         $clientId = $activityData['client']['client_id'];
         *     });
         *
         * @param array $activityData Details of the client:
         *
         *                            - `version`: the payload version, currently `v1`.
         *                            - `client`: the client, with `client_id` (the document URL),
         *                              `name` (from the document), `type` (`cimd`) and `active`.
         */
        Piwik::postEvent('OAuth2.addCimdClient.end', [
            [
                'version' => 'v1',
                'client' => [
                    'client_id' => $client['client_id'],
                    'name' => $client['name'],
                    'type' => ClientModel::TYPE_METADATA_DOCUMENT,
                    'active' => true,
                ],
            ],
        ]);
    }

    private function checkPolicy(string $clientId): void
    {
        if (!$this->settings->enableClientMetadataDocuments->getValue()) {
            throw new CimdClientException(CimdClientException::NOT_ALLOWED);
        }

        if (!$this->isValidClientIdUrl($clientId)) {
            $this->logRejection($clientId, CimdClientException::INVALID, 'client ID URL');
            throw new CimdClientException(CimdClientException::INVALID);
        }

        $allowedHosts = SystemSettings::normalizeHosts($this->settings->clientMetadataDocumentHosts->getValue());
        $host = strtolower((string) parse_url($clientId, PHP_URL_HOST));

        if (!in_array($host, $allowedHosts, true)) {
            throw new CimdClientException(CimdClientException::NOT_ALLOWED);
        }
    }

    public static function isLoopbackHost(string $host): bool
    {
        return in_array(strtolower($host), self::LOOPBACK_HOSTS, true);
    }

    private function isValidClientIdUrl(string $clientId): bool
    {
        if (
            strlen($clientId) > self::MAX_CLIENT_ID_LENGTH
            || strpos($clientId, 'https://') !== 0
            || preg_match('/[\s\x00-\x1F\x7F\\\\?#&\'"<>]/', $clientId) === 1
        ) {
            return false;
        }

        $parts = parse_url($clientId);
        if (
            $parts === false
            || empty($parts['host'])
            || preg_match('/[A-Z\x80-\xFF]|\.$/', $parts['host']) === 1
            || isset($parts['user'])
            || isset($parts['pass'])
            || !isset($parts['path'])
            || $parts['path'] === '/'
        ) {
            return false;
        }

        foreach (explode('/', $parts['path']) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return false;
            }
        }

        $issuer = $this->metadata->getIssuer();

        return $clientId !== $issuer && $clientId !== $issuer . '/';
    }

    private function resolveStoredClient(array $row): ClientEntity
    {
        if (($row['type'] ?? '') !== ClientModel::TYPE_METADATA_DOCUMENT || empty($row['active'])) {
            throw new CimdClientException(CimdClientException::NOT_ALLOWED);
        }

        if ($this->toTimestamp($row['metadata_expires_at'] ?? null) > Date::now()->getTimestamp()) {
            return $this->makeEntity($row);
        }

        try {
            $client = $this->loadClient($row['client_id'], $this->toTimestamp($row['metadata_fetched_at'] ?? null));
        } catch (CimdClientException $e) {
            if ($e->getReason() === CimdClientException::CLIENT_ID_MISMATCH) {
                $this->revokeCredentials($row['client_id']);
            }

            // without a document there is nothing that says the client is no longer valid
            if ($e->getReason() === CimdClientException::NO_DOCUMENT) {
                throw new CimdClientException(CimdClientException::UNAVAILABLE, $e);
            }

            throw $e;
        }

        $this->clientModel->updateMetadataDocumentClient(
            $client['client_id'],
            $client['name'],
            $client['redirect_uris'],
            $client['grant_types'],
            $client['fetched_at'],
            $client['expires_at']
        );

        return $this->makeEntity($client);
    }

    private function revokeCredentials(string $clientId): void
    {
        $this->refreshTokenModel->revokeByClient($clientId);
        $this->accessTokenModel->revokeByClient($clientId);
        $this->authCodeModel->revokeByClient($clientId);
    }

    /**
     * Returns the validated document of a client ID from the cache, or fetches it. A failure is
     * kept for RETRY_AFTER_FAILURE_SECONDS, so the same reason is reported until then. A cached
     * document that was fetched before $minFetchedAt is not used.
     *
     * Client IDs share 256 cache entries, so users cannot fill the cache with new URLs.
     */
    private function loadClient(string $clientId, int $minFetchedAt = 0): array
    {
        $cacheId = 'OAuth2-cimd-' . substr(hash('sha256', $clientId), 0, 2);
        $cached = $this->cache->fetch($cacheId);
        if (!is_array($cached) || ($cached['client_id'] ?? null) !== $clientId) {
            $cached = [];
        }

        if (
            isset($cached['client'])
            && is_array($cached['client'])
            && $this->toTimestamp($cached['client']['fetched_at'] ?? null) >= $minFetchedAt
        ) {
            return $cached['client'];
        }

        if (isset($cached['reason']) && is_string($cached['reason'])) {
            throw new CimdClientException($cached['reason']);
        }

        try {
            $client = $this->fetchClient($clientId);
        } catch (CimdClientException $e) {
            $this->cache->save($cacheId, ['client_id' => $clientId, 'reason' => $e->getReason()], self::RETRY_AFTER_FAILURE_SECONDS);
            throw $e;
        }

        $lifetime = $this->toTimestamp($client['expires_at']) - Date::now()->getTimestamp();
        if ($lifetime > 0) {
            $this->cache->save($cacheId, ['client_id' => $clientId, 'client' => $client], $lifetime);
        }

        return $client;
    }

    private function fetchClient(string $clientId): array
    {
        try {
            $response = $this->fetcher->fetch($clientId);
        } catch (\Throwable $e) {
            $this->logRejection($clientId, CimdClientException::UNAVAILABLE, $e->getMessage());
            throw new CimdClientException(CimdClientException::UNAVAILABLE, $e);
        }

        if (!empty($response['redirected'])) {
            $this->reject($clientId, 'redirected', CimdClientException::NO_DOCUMENT);
        }

        $status = $response['status'];
        if ($status === 429 || $status >= 500) {
            $this->logRejection($clientId, CimdClientException::UNAVAILABLE, 'HTTP ' . $status);
            throw new CimdClientException(CimdClientException::UNAVAILABLE);
        }

        if ($status !== 200) {
            $this->reject($clientId, 'HTTP ' . $status, CimdClientException::NO_DOCUMENT);
        }

        if ($response['effectiveUrl'] !== $clientId) {
            $this->reject($clientId, 'final URL differs');
        }

        if (strlen($response['data']) > self::MAX_DOCUMENT_BYTES) {
            $this->reject($clientId, 'document too large');
        }

        $document = json_decode($response['data'], true, 8);
        if (!is_array($document) || array_is_list($document)) {
            $this->reject($clientId, 'not a JSON object', CimdClientException::NO_DOCUMENT);
        }

        $client = $this->validateDocument($clientId, $document);
        $now = Date::now()->getTimestamp();
        $client['fetched_at'] = Date::factory($now)->getDatetime();
        $client['expires_at'] = Date::factory($now + $this->getCacheSeconds($response['headers']))->getDatetime();

        return $client;
    }

    private function validateDocument(string $clientId, array $document): array
    {
        if (!isset($document['client_id']) || !is_string($document['client_id'])) {
            $this->reject($clientId, 'client_id');
        }

        if ($document['client_id'] !== $clientId) {
            $this->logRejection($clientId, CimdClientException::CLIENT_ID_MISMATCH, 'client_id');
            throw new CimdClientException(CimdClientException::CLIENT_ID_MISMATCH);
        }

        if (array_key_exists('client_secret', $document) || array_key_exists('client_secret_expires_at', $document)) {
            $this->reject($clientId, 'client secret');
        }

        if (array_key_exists('jwks', $document) && array_key_exists('jwks_uri', $document)) {
            $this->reject($clientId, 'jwks and jwks_uri');
        }

        // the plural property of the draft is read first, the singular one of RFC 7591 only without it
        if (array_key_exists('token_endpoint_auth_methods_supported', $document)) {
            $authMethods = $document['token_endpoint_auth_methods_supported'];
        } elseif (array_key_exists('token_endpoint_auth_method', $document)) {
            $authMethods = [$document['token_endpoint_auth_method']];
        } else {
            $authMethods = ['none'];
        }

        if (
            !$this->isListOfStrings($authMethods)
            || !in_array('none', $authMethods, true)
            || !empty(array_intersect($authMethods, self::SHARED_SECRET_AUTH_METHODS))
        ) {
            $this->reject($clientId, 'token endpoint auth method');
        }

        $grantTypes = $document['grant_types'] ?? ['authorization_code'];
        if (!$this->isListOfStrings($grantTypes) || !in_array('authorization_code', $grantTypes, true)) {
            $this->reject($clientId, 'grant_types');
        }

        $responseTypes = $document['response_types'] ?? ['code'];
        if (!$this->isListOfStrings($responseTypes) || !in_array('code', $responseTypes, true)) {
            $this->reject($clientId, 'response_types');
        }

        $redirectUris = $document['redirect_uris'] ?? null;
        if (!$this->isListOfStrings($redirectUris) || empty($redirectUris)) {
            $this->reject($clientId, 'redirect_uris');
        }

        foreach ($redirectUris as $redirectUri) {
            if (!$this->isValidRedirectUri($redirectUri)) {
                $this->reject($clientId, 'redirect_uris');
            }
        }

        $name = $document['client_name'] ?? '';
        if (!is_string($name) || preg_match('/[\p{Cc}\p{Cf}]/u', $name) !== 0 || mb_strlen($name) > 255) {
            $this->reject($clientId, 'client_name');
        }

        $name = trim($name);

        return [
            'client_id' => $clientId,
            'name' => $name !== '' ? $name : strtolower((string) parse_url($clientId, PHP_URL_HOST)),
            'redirect_uris' => array_values(array_unique($redirectUris)),
            'grant_types' => array_values(array_intersect(self::SUPPORTED_GRANT_TYPES, $grantTypes)),
            'active' => true,
        ];
    }

    private function isValidRedirectUri(string $redirectUri): bool
    {
        if (preg_match('/[\s\x00-\x1F\x7F\\\\#]/', $redirectUri) === 1) {
            return false;
        }

        $parts = parse_url($redirectUri);
        if ($parts === false || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $scheme = $parts['scheme'] ?? '';
        if ($scheme === 'https') {
            return true;
        }

        return $scheme === 'http' && self::isLoopbackHost($parts['host']);
    }

    private function isListOfStrings($value): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }

        foreach ($value as $item) {
            if (!is_string($item)) {
                return false;
            }
        }

        return true;
    }

    private function getCacheSeconds(array $headers): int
    {
        $cacheControl = '';
        foreach ($headers as $name => $value) {
            if (is_string($name) && strtolower($name) === 'cache-control') {
                $cacheControl = strtolower((string) $value);
                break;
            }
        }

        if ($cacheControl === '') {
            return self::DEFAULT_CACHE_SECONDS;
        }

        if (preg_match('/(^|[\s,])(no-store|no-cache)([\s,=]|$)/', $cacheControl) === 1) {
            return self::MIN_CACHE_SECONDS;
        }

        if (preg_match('/(^|[\s,])max-age\s*=\s*"?(\d{1,10})/', $cacheControl, $matches) === 1) {
            return max(self::MIN_CACHE_SECONDS, min(self::MAX_CACHE_SECONDS, (int) $matches[2]));
        }

        return self::DEFAULT_CACHE_SECONDS;
    }

    private function makeEntity(array $client): ClientEntity
    {
        $entity = new ClientEntity();
        $entity->setIdentifier($client['client_id']);
        $entity->setName((string) $client['name']);
        $entity->setRedirectUris($client['redirect_uris']);
        $entity->setConfidential(false);
        $entity->type = ClientModel::TYPE_METADATA_DOCUMENT;
        $entity->allowedGrantTypes = $client['grant_types'];
        $entity->allowedScopes = self::CLIENT_SCOPES;
        $entity->active = true;
        $entity->ownerLogin = null;

        return $entity;
    }

    private function toTimestamp($datetime): int
    {
        if (!is_string($datetime) || $datetime === '') {
            return 0;
        }

        return Date::factory($datetime)->getTimestamp();
    }

    private function reject(string $clientId, string $detail, string $reason = CimdClientException::INVALID): never
    {
        $this->logRejection($clientId, $reason, $detail);
        throw new CimdClientException($reason);
    }

    private function logRejection(string $clientId, string $reason, string $detail): void
    {
        $this->logger->warning('OAuth2: The client metadata document {clientId} was rejected: {reason} ({detail})', [
            'clientId' => substr((string) preg_replace('/[\x00-\x1F\x7F]/', '', $clientId), 0, 2 * self::MAX_CLIENT_ID_LENGTH),
            'reason' => $reason,
            'detail' => substr((string) preg_replace('/[\x00-\x1F\x7F]/', ' ', $detail), 0, self::MAX_LOG_DETAIL_LENGTH),
        ]);
    }
}
