<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2026 Poweradmin Development Team
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU General Public License as published by
 *  the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU General Public License for more details.
 *
 *  You should have received a copy of the GNU General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * Public API controller for external endpoints
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2026 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller\Api;

use Poweradmin\Application\Service\DatabaseService;
use Poweradmin\Application\Service\DnssecProviderFactory;
use Poweradmin\Application\Service\LoginAttemptService;
use Poweradmin\Application\Service\PasswordChangeService;
use Poweradmin\Application\Service\UserAuthenticationService;
use Poweradmin\Domain\Service\ApiKeyService;
use Poweradmin\Domain\Service\DatabaseCredentialMapper;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use Poweradmin\Infrastructure\Database\PDODatabaseConnection;
use Poweradmin\Infrastructure\Logger\Logger;
use Poweradmin\Infrastructure\Logger\LoggerHandlerFactory;
use Poweradmin\Infrastructure\Repository\DbApiKeyRepository;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use Poweradmin\Infrastructure\Service\ApiKeyAuthenticationMiddleware;
use Poweradmin\Infrastructure\Service\BasicAuthenticationMiddleware;
use Poweradmin\Infrastructure\Service\MessageService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

abstract class PublicApiController extends AbstractApiController
{
    /**
     * RFC 8594 sunset date for API v1. V1 is superseded by v2 and scheduled
     * for removal in Poweradmin 4.4.0. Clients should migrate before this date.
     */
    private const V1_SUNSET_DATE = 'Tue, 01 Sep 2026 00:00:00 GMT';

    protected const MAX_PAGE_SIZE = 10000;

    protected array $pathParameters;
    protected int $authenticatedUserId = 0;
    protected bool $authenticatedByApiKey = false;
    protected ?PasswordChangeService $passwordChangeService = null;
    protected LoggerInterface $logger;

    /**
     * PublicApiController constructor
     *
     * @param array $requestParams The request parameters
     * @param array $pathParameters Optional path parameters for RESTful routes
     */
    public function __construct(array $requestParams, array $pathParameters = [])
    {
        // Call parent constructor with authentication disabled
        // We will handle authentication ourselves in this controller
        parent::__construct($requestParams, false);

        // Store path parameters for use by child classes
        $this->pathParameters = $pathParameters;

        // Initialize PSR-3 logger
        $config = $this->getConfig();
        $logHandler = LoggerHandlerFactory::create($config->getAll());
        $logLevel = $config->get('logging', 'level', 'info');
        $this->logger = new Logger($logHandler, $logLevel);

        // Authenticate the API request using API key or HTTP Basic auth
        $this->authenticateApiRequest();

        // Log deprecation warning for V1 API requests
        if (!$this->isV2Controller()) {
            $this->logger->warning('Deprecated API v1 request: {method} {path} from {ip}', [
                'method' => $this->request->getMethod(),
                'path' => $this->request->getPathInfo(),
                'ip' => $this->request->getClientIp(),
            ]);
        }
    }

    /**
     * Authenticate the API request using API key or HTTP Basic auth
     *
     * @return void
     */
    protected function authenticateApiRequest(): void
    {
        // Skip authentication if it's not required for this endpoint
        if (!$this->requiresAuthentication()) {
            return;
        }

        // Create database connection with proper credentials
        $config = $this->getConfig();
        $credentials = DatabaseCredentialMapper::mapCredentials($config);

        // Create the database connection
        $databaseConnection = new PDODatabaseConnection();
        $databaseService = new DatabaseService($databaseConnection);
        $db = $databaseService->connect($credentials);

        // Try authentication methods in order:
        // 1. API Key auth
        // 2. HTTP Basic auth
        $authenticated = false;

        // Always try API key authentication when API is enabled
        $apiKeyMiddleware = new ApiKeyAuthenticationMiddleware($db, $config);
        $authenticated = $apiKeyMiddleware->process($this->request);

        // Get authenticated user ID in a stateless way
        if ($authenticated) {
            $this->authenticatedUserId = $apiKeyMiddleware->getAuthenticatedUserId($this->request);
            $this->authenticatedByApiKey = true;
        }

        // Try Basic auth if API key auth failed and it's enabled
        if (!$authenticated && $config->get('api', 'basic_auth_enabled', true)) {
            $basicAuthMiddleware = new BasicAuthenticationMiddleware($db, $config);
            $this->authenticatedUserId = $basicAuthMiddleware->getAuthenticatedUserId($this->request);
            $authenticated = ($this->authenticatedUserId > 0);
        }

        // If all authentication methods failed, return 401 Unauthorized
        if (!$authenticated) {
            // Use V2 response format for V2 controllers, V1 format for V1 controllers
            if ($this->isV2Controller()) {
                $response = $this->returnApiError('Unauthorized: Invalid credentials', 401);
            } else {
                $response = $this->returnErrorResponse('Unauthorized: Invalid credentials', 401);
            }
            $response->send();
            exit;
        }
    }

    /**
     * True when the request authenticated with an API key rather than Basic credentials.
     */
    protected function authenticatedByApiKey(): bool
    {
        return $this->authenticatedByApiKey;
    }

    /**
     * An API key holder changing their own password, email, username or sign-in method must prove the
     * current password, as the web form does. Basic auth already carried it.
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $input
     */
    protected function requireOwnCredentialProof(int $callerId, int $targetUserId, array $stored, array $input): ?JsonResponse
    {
        if ($callerId !== $targetUserId || !$this->authenticatedByApiKey()) {
            return null;
        }

        $identityChange = false;
        foreach (['username', 'email'] as $field) {
            if (array_key_exists($field, $input) && (string)$input[$field] !== (string)($stored[$field] ?? '')) {
                $identityChange = true;
            }
        }

        $method = (string)($stored['auth_method'] ?? 'sql');
        $methodChange = self::changesSignInMethod($stored, $input);
        if (($identityChange && ($method === 'ldap' || !empty($stored['use_ldap']))) || ($methodChange && $method !== 'sql')) {
            return $this->returnApiError('Authentication settings can only be changed by an administrator', 403);
        }
        if ($method === 'oidc' || $method === 'saml') {
            return null;
        }

        if (!$identityChange && !$methodChange && !self::passwordGiven($input)) {
            return null;
        }

        $current = $input['current_password'] ?? null;
        if (!is_string($current) || $current === '') {
            return $this->returnApiError('current_password is required to change your own password, email or username', 403);
        }

        [$confirmed, $message] = $this->passwordChangeService()->confirmPasswordOfUser($callerId, $current);

        return $confirmed ? null : $this->returnApiError($message, 403);
    }

    /**
     * Whether the request moves the account to another sign-in method, judged by what
     * the repository persists: use_ldap cast to int, for the method and the stored flag. A null or non-scalar value counts as a change.
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $input
     */
    private static function changesSignInMethod(array $stored, array $input): bool
    {
        if (!array_key_exists('use_ldap', $input)) {
            return false;
        }

        $value = $input['use_ldap'];
        if (!is_scalar($value)) {
            return true;
        }

        $current = (string)($stored['auth_method'] ?? 'sql');
        if (!empty($stored['use_ldap'])) {
            $current = 'ldap';
        }
        $after = (int)$value === 1
            ? 'ldap'
            : (in_array($current, ['oidc', 'saml'], true) ? $current : 'sql');

        return $after !== $current || (int)$value !== (int)($stored['use_ldap'] ?? 0);
    }

    /**
     * Mirrors what the repository writes: any present non-null value that is not an empty string.
     *
     * @param array<string, mixed> $input
     */
    private static function passwordGiven(array $input): bool
    {
        return array_key_exists('password', $input)
            && $input['password'] !== null
            && (!is_scalar($input['password']) || (string)$input['password'] !== '');
    }

    private function passwordChangeService(): PasswordChangeService
    {
        return $this->passwordChangeService ??= new PasswordChangeService(
            new DbUserRepository($this->db, $this->config),
            new UserAuthenticationService(
                $this->config->get('security', 'password_encryption', 'bcrypt'),
                (int)$this->config->get('security', 'password_cost', 12)
            ),
            new UserContextService(),
            new LoginAttemptService($this->db, $this->config),
            (new IpAddressRetriever($_SERVER))->getClientIp() ?: '0.0.0.0'
        );
    }

    /**
     * Get API key from request headers
     *
     * @return string|null The API key or null if not found
     */
    protected function getApiKeyFromRequest(): ?string
    {
        // Try to get API key from Authorization header (Bearer token)
        $authHeader = $this->request->headers->get('Authorization');
        if ($authHeader && strpos($authHeader, 'Bearer ') === 0) {
            return substr($authHeader, 7);
        }

        // Try to get API key from X-API-Key header
        return $this->request->headers->get('X-API-Key');
    }

    /**
     * Validate the API key
     *
     * @param string|null $apiKey The API key to validate
     * @return bool True if the API key is valid, false otherwise
     */
    protected function validateApiKey(?string $apiKey): bool
    {
        if ($apiKey === null) {
            return false;
        }

        // Create API key service to validate the key against the database
        $config = $this->getConfig();
        $apiKeyRepository = new DbApiKeyRepository($this->db, $config);
        $messageService = new MessageService();
        $apiKeyService = new ApiKeyService($apiKeyRepository, $this->db, $config, $messageService);

        // Authenticate using the API key service
        return $apiKeyService->authenticate($apiKey);
    }

    /**
     * Check if this controller is a V2 API controller
     *
     * @return bool True if V2 controller, false if V1
     */
    /**
     * Rebuilds ordername/auth after a record write so signed zones keep answering.
     * Call after the transaction commits: the rectifier reads committed rows.
     */
    protected function rectifyZoneAfterWrite(int $zoneId): void
    {
        $config = $this->getConfig();
        if (!$config->get('dnssec', 'enabled', false)) {
            return;
        }

        // Best effort: the record is already committed, so nothing here may fail the request.
        try {
            $zoneName = $this->getRepositoryFactory()->createDomainRepository()->getDomainNameById($zoneId);
            if ($zoneName === null) {
                return;
            }
            if (!DnssecProviderFactory::rectifyWrittenZone(DnssecProviderFactory::create($this->db, $config), $config, $zoneName)) {
                $this->logger->warning('Failed to rectify zone {zone}', ['zone' => $zoneName]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to rectify zone {zone_id}: {message}', ['zone_id' => $zoneId, 'message' => $e->getMessage()]);
        }
    }

    protected function isV2Controller(): bool
    {
        return str_contains(get_class($this), '\\V2\\');
    }

    /**
     * Check if the current API endpoint requires authentication
     * Can be overridden in child classes for public endpoints
     *
     * @return bool True if authentication is required, false otherwise
     */
    protected function requiresAuthentication(): bool
    {
        return true;
    }

    /**
     * Return API response with standard format
     *
     * @param mixed $data The data to return
     * @param bool $success Whether the request was successful
     * @param string|null $message Optional message
     * @param int $status HTTP status code
     * @param array $additionalFields Additional response fields (pagination, meta, etc.)
     * @return JsonResponse The JSON response object
     */
    protected function returnApiResponse($data, bool $success = true, ?string $message = null, int $status = 200, array $additionalFields = []): JsonResponse
    {
        $response = [
            'success' => $success,
            'data' => $data
        ];

        if ($message !== null) {
            $response['message'] = $message;
        }

        // Merge additional fields (pagination, meta, etc.) into response
        $response = array_merge($response, $additionalFields);

        return $this->returnJsonResponse($response, $status);
    }

    /**
     * Return API error response
     *
     * @param string $message Error message
     * @param int $status HTTP status code
     * @param mixed $data Additional error data
     * @param array $headers Additional headers
     * @return JsonResponse The JSON response object
     */
    protected function returnApiError(string $message, int $status = 400, $data = null, array $headers = []): JsonResponse
    {
        return $this->returnApiResponse($data, false, $message, $status, $headers);
    }

    /**
     * Get the authenticated user ID (stateless)
     *
     * @return int The authenticated user ID or 0 if not authenticated
     */
    protected function getAuthenticatedUserId(): int
    {
        return $this->authenticatedUserId;
    }

    protected function getAuthenticatedUsername(): string
    {
        $stmt = $this->db->prepare("SELECT username FROM users WHERE id = :id");
        $stmt->execute([':id' => $this->authenticatedUserId]);
        return $stmt->fetchColumn() ?: 'user_id:' . $this->authenticatedUserId;
    }

    /**
     * Override to inject deprecation headers for V1 API responses
     *
     * @param mixed $data The data to return
     * @param int $status HTTP status code
     * @param array $headers Additional headers to include
     * @return JsonResponse
     */
    protected function returnJsonResponse($data, int $status = 200, array $headers = []): JsonResponse
    {
        if (!$this->isV2Controller()) {
            $headers['Deprecation'] = 'true';
            $headers['Sunset'] = self::V1_SUNSET_DATE;
            $headers['Link'] = '</api/v2/>; rel="successor-version"';
        }

        return parent::returnJsonResponse($data, $status, $headers);
    }

    /**
     * Handle exception and return JSON error response
     *
     * Catches all throwables (Exception, TypeError, Error, etc.) and returns a proper JSON
     * error response instead of letting PHP display HTML errors. Logs detailed error
     * information for debugging.
     *
     * @param \Throwable $e The exception/error to handle
     * @param string $context Context description (e.g., method name)
     * @param string $userMessage User-friendly error message
     * @param int $statusCode HTTP status code
     * @return JsonResponse JSON error response
     */
    protected function handleException(\Throwable $e, string $context, string $userMessage = 'An error occurred', int $statusCode = 500): JsonResponse
    {
        // Log detailed error information for debugging
        $this->logger->error('[API Error] {context} - {class}: {message} in {file}:{line}', [
            'context' => $context,
            'class' => get_class($e),
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);

        // Return clean JSON error response to client
        return $this->returnApiError($userMessage . ': ' . $e->getMessage(), $statusCode);
    }
}
