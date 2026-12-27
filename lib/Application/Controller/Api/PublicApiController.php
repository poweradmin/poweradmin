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

namespace Poweradmin\Application\Controller\Api;

use Closure;
use Poweradmin\Application\Http\ListPaging;
use Poweradmin\Application\Http\ListSort;
use Poweradmin\Application\Controller\Api\V2\Resource\RecordResource;
use Poweradmin\Application\Service\Auth\ApiKeyActor;
use Poweradmin\Application\Service\Backend\PdnsVersionService;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Poweradmin\Domain\Service\Zone\ChangeApprovalPolicy;
use Poweradmin\Domain\Service\Dns\RecordWriteResult;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Service\Dns\DnsFormatter;
use Poweradmin\Domain\Utility\DnsIdnService;
use Poweradmin\Domain\Model\PdnsCapabilities;
use Poweradmin\Domain\Utility\DnsHelper;
use Symfony\Component\HttpFoundation\JsonResponse;
use Poweradmin\Domain\Service\Validation\Refusal;
use Poweradmin\Domain\Port\SessionInterface;
use Poweradmin\Infrastructure\Session\ArraySession;

/**
 * Base for /api/v2 endpoints: API key or Basic auth, key scope enforcement, request logging and wrapped responses.
 */
abstract class PublicApiController extends AbstractApiController
{
    protected const MAX_PAGE_SIZE = 10000;

    /** Refusal for a direct write when the caller's changes to the zone go through review */
    public const CHANGE_REQUEST_REQUIRED = 'Changes to this zone require approval; create a change request instead';

    /** Every change request endpoint answers this while approval.enabled is off */
    public const CHANGE_APPROVAL_DISABLED = 'Change approval is not enabled';

    protected array $pathParameters;
    protected int $authenticatedUserId = 0;

    /**
     * Permission scope of the API key used for this request. Null when the request
     * authenticated via HTTP Basic auth or no key scope could be resolved, in which
     * case {@see self::getApiKeyScope()} returns an unrestricted scope.
     */
    protected ?ApiKeyScope $apiKeyScope = null;

    /** Request-scoped stand-in for the session version cache */
    private SessionInterface $capabilityCache;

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

        $this->capabilityCache = new ArraySession();

        // Store path parameters for use by child classes
        $this->pathParameters = $pathParameters;

        // Authenticate the API request using API key or HTTP Basic auth
        $this->authenticateApiRequest();

        // Enforce the API key's read-only / operation scope before any handler runs
        $this->enforceApiKeyMethodScope();

        $this->refuseArrayQueryParameters();

        // HEAD passes the read-only scope check above; route it to the GET handler so
        // each controller answers it instead of falling through to a 405. The
        // bootstrap buffers away the GET body so the client still gets headers only.
        if (strtoupper($this->request->getMethod()) === 'HEAD') {
            $this->request->setMethod('GET');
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

        $config = $this->getConfig();

        // Try authentication methods in order:
        // 1. API Key auth
        // 2. HTTP Basic auth
        $authenticated = false;

        // Always try API key authentication when API is enabled
        $apiKeyMiddleware = $this->services()->apiKeyAuthenticationMiddleware();
        $authenticated = $apiKeyMiddleware->process($this->request);

        // Get authenticated user ID in a stateless way
        if ($authenticated) {
            $this->authenticatedUserId = $apiKeyMiddleware->getAuthenticatedUserId($this->request);
            $this->apiKeyScope = $apiKeyMiddleware->getApiKeyScope($this->request);

            // The key authenticated, so its scope must resolve. A null here means a
            // lookup error (e.g. transient DB failure); fail closed rather than fall
            // back to an unrestricted scope and grant more than the key allows.
            if ($this->apiKeyScope === null) {
                $response = $this->returnApiError('Unable to verify API key permissions', 403);
                $this->sendAndHalt($response);
            }
        }

        // Try Basic auth if API key auth failed and it's enabled
        if (!$authenticated && $config->get('api', 'basic_auth_enabled', false)) {
            $basicAuthMiddleware = $this->services()->basicAuthenticationMiddleware();
            $this->authenticatedUserId = $basicAuthMiddleware->getAuthenticatedUserId($this->request);
            $authenticated = ($this->authenticatedUserId > 0);

            // Browsers replay cached Basic credentials on a cross-site form post; scripts send no Fetch metadata.
            if ($authenticated && ($this->isCrossSiteBrowserRequest() || $this->isForeignOriginRequest())) {
                $this->sendAndHalt($this->returnApiError('Cross-site requests are not allowed with Basic authentication', 403));
            }
        }

        // If all authentication methods failed, return 401 Unauthorized
        if (!$authenticated) {
            $response = $this->returnApiError('Unauthorized: Invalid credentials', 401);
            if ($config->get('api', 'basic_auth_enabled', false)) {
                $realm = addcslashes((string)$config->get('api', 'basic_auth_realm', 'Poweradmin API'), '\\"');
                $response->headers->set('WWW-Authenticate', 'Basic realm="' . $realm . '"');
            }
            $this->sendAndHalt($response);
        }

        // The request's services act as the key owner from here on, so the change
        // log and audit lines name the API principal instead of "system".
        if ($this->authenticatedUserId > 0) {
            $this->services()->bindActor(new ApiKeyActor($this->authenticatedUserId, $this->getAuthenticatedUsername()));
        }
    }

    /**
     * True when the request authenticated with an API key rather than Basic credentials.
     */
    protected function authenticatedByApiKey(): bool
    {
        return $this->apiKeyScope !== null;
    }

    private function isCrossSiteBrowserRequest(): bool
    {
        $site = $this->request->headers->get('Sec-Fetch-Site');

        return $site !== null && !in_array(strtolower(trim($site)), ['same-origin', 'none'], true);
    }

    /**
     * True when an Origin header names a different scheme, host or port than interface.application_url.
     * Nothing is refused while application_url is unset.
     */
    private function isForeignOriginRequest(): bool
    {
        $origin = $this->request->headers->get('Origin');
        if ($origin === null) {
            return false;
        }

        $configured = $this->originOf((string)$this->getConfig()->get('interface', 'application_url', ''));
        if ($configured === null) {
            return false;
        }

        return $this->originOf($origin) !== $configured;
    }

    private function originOf(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return $scheme . '://' . $this->canonicalHost($parts['host']) . ':' . $port;
    }

    private function canonicalHost(string $host): string
    {
        $host = strtolower($host);

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $packed = @inet_pton(substr($host, 1, -1));

            return $packed === false ? $host : '[' . inet_ntop($packed) . ']';
        }

        if (function_exists('idn_to_ascii') && preg_match('/[^\x00-\x7F]/', $host) === 1) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($ascii)) {
                return strtolower($ascii);
            }
        }

        return $host;
    }

    /**
     * Answer 400 when a query parameter arrives as an array; see arrayQueryParameter().
     */
    protected function refuseArrayQueryParameters(): void
    {
        $key = $this->arrayQueryParameter();
        if ($key !== null) {
            $this->sendAndHalt($this->returnApiError(sprintf("Query parameter '%s' must be a single value", $key), 400));
        }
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
     * Pick the right "cannot edit this zone's records" message: read-only zones
     * (Secondary, Consumer) replicate from a primary and are rejected for a
     * different reason than a missing edit permission. Keeps the public error
     * contract accurate for both cases.
     *
     * @param string|null $zoneType Zone kind (MASTER, SLAVE, NATIVE, CONSUMER) when known
     * @return string Error message describing why record edits are not allowed
     */
    protected function zoneEditDeniedMessage(?string $zoneType): string
    {
        return ZoneType::isReadOnly($zoneType)
            ? 'Records in Secondary and Consumer zones are read-only; they replicate from a primary'
            : 'You do not have permission to edit this zone';
    }

    /**
     * The refusal for a zone-level permission failure on a zone that exists. A caller who
     * cannot view the zone gets the same 404 as for a missing zone; one who can view it
     * gets the 403 with the given message.
     */
    protected function zoneAccessDenied(ApiPermissionService $permissions, int $userId, int $zoneId, string $message): JsonResponse
    {
        if (!$permissions->canViewZone($userId, $zoneId)) {
            return $this->returnApiError('Zone not found', 404);
        }

        return $this->returnApiError($message, 403);
    }

    /**
     * The 403 a direct write gets when the caller's changes to the zone are
     * routed through change requests, or null when the write may proceed.
     */
    protected function refuseWhenChangeRequestRequired(ApiPermissionService $permissions, int $userId, int $zoneId): ?JsonResponse
    {
        if ($permissions->getChangeApprovalMode($userId, $zoneId) !== ChangeApprovalPolicy::MODE_REQUEST) {
            return null;
        }

        return $this->returnApiError(self::CHANGE_REQUEST_REQUIRED, 403);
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
        $user = $this->services()->userRepository()->getUserById($this->authenticatedUserId);

        return (string)($user['username'] ?? '') ?: 'user_id:' . $this->authenticatedUserId;
    }

    /**
     * API requests carry no session, so the PowerDNS version is fetched on first
     * use and kept for this request only. Callers ask lazily (a zone create with a
     * catalog kind), so ordinary requests never pay for the lookup.
     */
    protected function getPdnsCapabilities(): PdnsCapabilities
    {
        if ($this->capabilityCache->all() === []) {
            PdnsVersionService::refreshFromConfig($this->config, $this->logger, $this->capabilityCache);
        }

        return PdnsCapabilities::fromServerInfo(PdnsVersionService::getCachedInfo($this->capabilityCache));
    }

    /**
     * Get the permission scope of the API key for this request. Requests without a
     * key scope (Basic auth, or an unresolvable key) are treated as unrestricted.
     *
     * @return ApiKeyScope The resolved scope, never null
     */
    protected function getApiKeyScope(): ApiKeyScope
    {
        return $this->apiKeyScope ?? ApiKeyScope::unrestricted();
    }

    /**
     * Reject the request with 403 when the API key's read-only/operation scope
     * does not permit the HTTP method. This is a request-global gate.
     *
     * @return void
     */
    protected function enforceApiKeyMethodScope(): void
    {
        $scope = $this->getApiKeyScope();
        $method = strtoupper($this->request->getMethod());

        if ($scope->hasRecordRestriction() && !$this->acceptsRecordRestrictedKey()) {
            $this->sendAndHalt($this->recordScopeDenied());
        }

        if ($scope->hasZoneRestriction() && !$this->acceptsZoneRestrictedKey()) {
            $this->sendAndHalt($this->returnApiError('Forbidden: this API key is restricted to specific zones', 403));
        }

        // Read-only is always method-based and always correct: only GET/HEAD pass.
        if ($scope->isReadonly() && !in_array($method, ['GET', 'HEAD'], true)) {
            $this->sendApiKeyOperationForbidden();
        }

        // Every operation this request performs must be permitted. The default is
        // the HTTP method's operation; controllers whose method does not map to a
        // single operation (upserts, DNSSEC toggles, bulk) override the hook below.
        foreach ($this->requiredApiKeyOperations() as $operation) {
            if (!$scope->isOperationTypeAllowed($operation)) {
                $this->sendApiKeyOperationForbidden();
            }
        }
    }

    /**
     * Whether an API key restricted to specific zones may call this endpoint.
     * Endpoints not tied to any zone override this to refuse such keys.
     */
    protected function acceptsZoneRestrictedKey(): bool
    {
        return true;
    }

    /**
     * Operations the current request performs, all of which the API key must
     * permit. Defaults to the single operation implied by the HTTP method.
     * Override for endpoints where the method is not a 1:1 operation mapping:
     * return the exact set (e.g. [create, update] for an upsert), or [] to skip
     * the central check and enforce the operation scope inside the handler.
     *
     * @return string[]
     */
    protected function requiredApiKeyOperations(): array
    {
        return [ApiKeyScope::methodToOperation($this->request->getMethod())];
    }

    /**
     * Send a 403 for an operation the API key may not perform, and stop.
     */
    protected function sendApiKeyOperationForbidden(): never
    {
        $response = $this->returnApiError(
            'Forbidden: this API key is not permitted to perform this operation',
            403
        );
        $this->sendAndHalt($response);
    }

    /**
     * Guard a zone-scoped endpoint against the API key's zone restriction.
     * Returns a 403 response when the zone is out of scope, or null when allowed.
     * Callers return the response directly: `if (($r = $this->enforceApiKeyZoneScope($id)) !== null) { return $r; }`
     *
     * @param int $zoneId The zone (domain) ID the request targets
     * @return JsonResponse|null A 403 response, or null when the zone is in scope
     */
    protected function enforceApiKeyZoneScope(int $zoneId): ?JsonResponse
    {
        if ($this->getApiKeyScope()->isZoneAllowed($zoneId)) {
            return null;
        }

        return $this->returnApiError(
            'Forbidden: this API key does not have access to the requested zone',
            403
        );
    }

    /**
     * The key's zone scope as a check for a write that lands outside the requested
     * zone, such as the PTR of an A record; null for a key with no zone restriction.
     *
     * @return (Closure(int): bool)|null
     */
    protected function apiKeyZoneGate(): ?Closure
    {
        $scope = $this->getApiKeyScope();

        // Implicit companion PTR and comment writes have no approved owner.
        if ($scope->hasRecordRestriction()) {
            return static fn(int $zoneId): bool => false;
        }
        return $scope->hasZoneRestriction() ? fn(int $zoneId): bool => $scope->isZoneAllowed($zoneId) : null;
    }

    /**
     * Override to record every public API response in the audit log
     *
     * @param mixed $data The data to return
     * @param int $status HTTP status code
     * @param array $headers Additional headers to include
     * @return JsonResponse
     */
    protected function returnJsonResponse($data, int $status = 200, array $headers = []): JsonResponse
    {
        $this->logApiRequest($status);

        return parent::returnJsonResponse($data, $status, $headers);
    }

    /**
     * The opt-in paging parameters of a list request, see ListPaging.
     *
     * @return array{0: int, 1: int} [page, perPage]; perPage 0 means "return everything"
     */
    protected function pagingParameters(): array
    {
        return ListPaging::parameters(
            $this->request->query->get('page', 1),
            $this->request->query->get('per_page', 0),
            self::MAX_PAGE_SIZE
        );
    }

    /**
     * Whether the request sets any of these query parameters to a non-empty value; an
     * empty filter keeps every row, the same as an absent one.
     *
     * @param list<string> $parameters
     */
    protected function anyQueryParameter(array $parameters): bool
    {
        foreach ($parameters as $parameter) {
            if ((string)$this->request->query->get($parameter, '') !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The non-empty query parameters among these, for a repository pre-filter.
     *
     * @param list<string> $parameters
     * @return array<string, string>
     */
    protected function queryNeedles(array $parameters): array
    {
        $needles = [];
        foreach ($parameters as $parameter) {
            $value = trim((string)$this->request->query->get($parameter, ''));
            if ($value !== '') {
                $needles[$parameter] = $value;
            }
        }

        return $needles;
    }

    /**
     * Filter, sort and page a list that is already loaded. Each filter maps a query
     * parameter to the values of a row it searches as a case-insensitive substring.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, callable> $filters
     * @return array{0: list<mixed>, 1: array<string, mixed>} [rows of the page, extra response fields]
     */
    protected function filterSortAndPage(array $rows, ListSort $sort, array $filters): array
    {
        foreach ($filters as $parameter => $values) {
            $rows = ListPaging::filterContains($rows, (string)$this->request->query->get($parameter, ''), $values);
        }
        [$page, $perPage] = $this->pagingParameters();

        return ListPaging::paginate($sort->sortRows($rows), $page, $perPage);
    }

    /**
     * Record an API request in the audit log (log_api table).
     *
     * Permission violations (401/403) are always logged when database audit
     * logging is on, since they are a low-volume security signal. Successful and
     * other requests are logged only when the api_request_logging opt-in is set,
     * because per-request logging is high-volume. Logging never blocks the
     * response - any failure is swallowed.
     */
    private function logApiRequest(int $status): void
    {
        try {
            $config = $this->getConfig();
            $isViolation = $status === 401 || $status === 403;
            if (!$isViolation && !$config->get('logging', 'api_request_logging', false)) {
                return;
            }

            $operation = $isViolation ? 'api_violation' : 'api_request';
            // Resolve the API key id lazily - only now that a log row is actually
            // being written - so the default (logging off) path pays nothing.
            $keyId = '-';
            if ($this->authenticatedUserId > 0) {
                $id = $this->services()->apiKeyAuthenticationMiddleware()->getAuthenticatedApiKeyId($this->request);
                if ($id !== null) {
                    $keyId = (string)$id;
                }
            }
            $user = $this->authenticatedUserId > 0 ? $this->getAuthenticatedUsername() : '';
            // The constructor rewrites v2 HEAD to GET so handlers can serve it;
            // read the original method so the audit trail stays accurate.
            $method = $_SERVER['REQUEST_METHOD'] ?? $this->request->getMethod();
            // Cap the path so a pathological URL cannot push the event past the
            // log_api.event 2048-char column and get the whole row (incl. a
            // violation) rejected and silently dropped.
            $path = mb_substr($this->request->getPathInfo(), 0, 1500);

            $this->services()->auditService()->logApiRequest($operation, $method, $path, $status, $keyId, $user);
            $this->pruneApiLog($config);
        } catch (\Throwable $e) {
            // Audit logging must never break the API response.
        }
    }

    /**
     * Occasionally drop API log rows older than the configured retention window.
     *
     * There is no scheduler in Poweradmin, so pruning piggybacks on writes at a
     * low probability (like PHP session GC) to keep the table bounded without a
     * DELETE on every request. Retention of 0 means keep forever.
     */
    private function pruneApiLog(ConfigurationInterface $config): void
    {
        $retentionDays = (int)$config->get('logging', 'api_log_retention_days', 0);
        if ($retentionDays <= 0) {
            return;
        }
        if (random_int(1, 100) !== 1) {
            return;
        }
        $this->services()->apiLogger()->pruneOlderThan($retentionDays);
    }

    /**
     * Apply V2 record-content formatting.
     *
     * V2 always quotes single-string TXT records, even when dns.txt_auto_quote is
     * off, so records round-trip: create quotes, read strips, update must re-quote.
     * Used by create and update paths alike so stored content stays consistent.
     */
    protected function formatV2RecordContent(string $type, string $content): string
    {
        $type = strtoupper($type);
        // Stored content is punycode, as the web forms write it.
        $content = DnsIdnService::convertContentToPunycode($type, $content);
        $content = (new DnsFormatter($this->getConfig()))->formatContent($type, $content);
        if ($type === 'TXT') {
            $content = trim($content);
            if (!str_starts_with($content, '"') || !str_ends_with($content, '"')) {
                $content = '"' . $content . '"';
            }
        }
        return $content;
    }

    /**
     * The API wording for a refused record write: a duplicate and a backend fault
     * keep the contract strings, a backend verdict appends its reason to them, every other refusal carries the manager's reason.
     */
    protected function recordWriteErrorMessage(RecordWriteResult $result, string $backendFailureText): string
    {
        return match (true) {
            $result->refusal === Refusal::CONFLICT => 'A record with this hostname, type, and content already exists',
            $result->refusal === Refusal::BACKEND_FAILURE => $backendFailureText,
            $result->refusal === Refusal::BACKEND_REJECTED => $backendFailureText . ': ' . $result->reason,
            default => (string)$result->message,
        };
    }

    /**
     * Whether a record fetched by id belongs to the zone addressed in the path.
     * A zone moved from SQL to API backend mode can be addressed by its zones row
     * id while its records carry the canonical id, so the zone's own canonical id
     * (resolved by name, the way the record lookup resolves it) also matches.
     *
     * @param array<string, mixed> $record
     */
    protected function recordBelongsToZone(array $record, int $zoneId, ?string $zoneName): bool
    {
        $recordZoneId = (int)($record['domain_id'] ?? 0);
        if ($recordZoneId === $zoneId) {
            return true;
        }
        if ($recordZoneId <= 0 || $zoneName === null || $zoneName === '') {
            return false;
        }

        return $recordZoneId === $this->services()->dnsBackendProvider()->getZoneIdByName($zoneName);
    }

    protected function checkRRSetPrecondition(int $zoneId, array $records): ?JsonResponse
    {
        $headers = $this->request->headers;
        if ($headers->has('If-Match') && !RecordResource::matchesIfMatch(implode(',', $headers->all('If-Match')), RecordResource::rrsetEtag($zoneId, $records))) {
            return $this->returnApiError('RRSet no longer matches If-Match', 412);
        }
        return null;
    }

    protected function rrsetHeaders(int $zoneId, array $records): array
    {
        $etag = RecordResource::rrsetEtag($zoneId, $records);
        return $etag === null ? [] : ['ETag' => $etag];
    }

    /**
     * Record names are stored as punycode and always carry the zone suffix.
     */
    protected function normalizeV2RecordName(string $name, string $zoneName): string
    {
        return DnsHelper::restoreZoneSuffix(DnsIdnService::toPunycode(trim($name)), $zoneName);
    }

    /**
     * Strip quotes from single-string TXT records for V2 API responses
     *
     * V2 responses present single-string TXT content unquoted regardless of stored
     * form (zone records are force-quoted on write, template records only when
     * dns.txt_auto_quote is on). Multi-string TXT records (e.g., "part1" "part2")
     * are preserved as-is since they represent long values split across multiple strings.
     *
     * @param string $content The TXT record content from database
     * @param string $type The record type
     * @return string The formatted content (quotes stripped for single-string TXT records)
     */
    protected function stripTxtQuotes(string $content, string $type): string
    {
        return RecordResource::stripTxtQuotes($content, $type);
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

        // The raw exception text is already logged above; the client only gets the
        // contextual message so internal details (SQL, paths) cannot leak
        return $this->returnApiError($userMessage, $statusCode);
    }

    /** Only handlers that enforce owner restrictions may opt in. */
    protected function acceptsRecordRestrictedKey(): bool
    {
        return false;
    }

    protected function recordScopeDenied(): JsonResponse
    {
        return $this->returnApiError('Forbidden: this API key is restricted to specific records', 403);
    }
}
