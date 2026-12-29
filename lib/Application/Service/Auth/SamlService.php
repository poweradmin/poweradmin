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

namespace Poweradmin\Application\Service\Auth;

use OneLogin\Saml2\Auth;
use OneLogin\Saml2\Settings;
use OneLogin\Saml2\Utils;
use Poweradmin\Application\Http\Request;
use Poweradmin\Domain\Enum\AuthMethod;
use Poweradmin\Domain\Enum\LoginFailureReason;
use Poweradmin\Domain\Utility\TokenFingerprint;
use Poweradmin\Infrastructure\Session\FlashMessage;
use Poweradmin\Domain\Service\Auth\MfaService;
use Poweradmin\Domain\Service\Auth\PasswordEncryptionService;
use Poweradmin\Infrastructure\Session\MfaSessionManager;
use Poweradmin\Domain\ValueObject\SamlUserInfo;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Infrastructure\Logger\ClassContextLogger;
use Psr\Log\LoggerInterface;
use Poweradmin\Application\Service\Web\AuditService;
use Poweradmin\Domain\Port\SessionInterface;
use Poweradmin\Domain\Repository\SamlAssertionStoreInterface;

/**
 * Runs the SAML login flow: builds the IdP redirect, consumes the assertion and handles single logout.
 */
final class SamlService
{
    // Carries the AuthnRequest ID across the IdP's cross-site POST to the ACS, which the
    // SameSite=Lax session cookie does not survive; __Host- stops a sibling host planting one
    private const FLOW_COOKIE_NAME = '__Host-saml_flow';
    // Longer than OIDC's 300 s: an IdP sign-in with its own second factor often takes a while
    private const FLOW_COOKIE_TTL = 600;
    private const FLOW_COOKIE_CLOCK_SKEW = 30;
    // Used when the assertion carries no NotOnOrAfter; php-saml accepts a response up to 180 s late,
    // so the remembered ID outlives the assertion by a margin
    private const ASSERTION_FALLBACK_TTL = 600;
    private const ASSERTION_CLOCK_MARGIN = 300;

    private LoggerInterface $logger;
    private ConfigurationInterface $configManager;
    private AuthenticationService $authenticationService;
    private SamlConfigurationService $samlConfigurationService;
    private UserProvisioningService $userProvisioningService;
    private Request $request;
    private CsrfTokenService $csrfTokenService;
    private MfaService $mfaService;
    private SessionInterface $session;
    private AuditService $auditService;
    /** The OneLogin Auth to use instead of one built from the provider config, for tests */
    private ?Auth $auth;

    public function __construct(
        ConfigurationInterface $configManager,
        SamlConfigurationService $samlConfigurationService,
        UserProvisioningService $userProvisioningService,
        LoggerInterface $logger,
        AuthenticationService $authenticationService,
        AuditService $auditService,
        MfaService $mfaService,
        SessionInterface $session,
        ?Request $request = null,
        ?Auth $auth = null,
        private readonly ?SamlAssertionStoreInterface $assertionStore = null
    ) {
        $this->logger = ClassContextLogger::for($logger, self::class);

        $this->configManager = $configManager;
        $this->samlConfigurationService = $samlConfigurationService;
        $this->userProvisioningService = $userProvisioningService;
        $this->request = $request ?: new Request();

        $this->authenticationService = $authenticationService;
        $this->session = $session;
        $this->csrfTokenService = new CsrfTokenService($session);
        $this->auditService = $auditService;
        $this->mfaService = $mfaService;
        $this->auth = $auth;
    }


    public function isEnabled(): bool
    {
        return $this->configManager->get('saml', 'enabled', false);
    }

    public function getAvailableProviders(): array
    {
        if (!$this->isEnabled()) {
            return [];
        }

        // Validate SAML configuration first
        $configErrors = $this->samlConfigurationService->validatePermissionTemplateMapping();
        if (!empty($configErrors)) {
            $this->logger->error('Configuration validation failed: {errors}', ['errors' => implode(', ', $configErrors)]);
            return [];
        }

        $providers = $this->configManager->get('saml', 'providers', []);
        $availableProviders = [];

        foreach ($providers as $providerId => $config) {
            if (!$this->isProviderEnabled($providerId, $config)) {
                continue;
            }

            // Apply the same validation initiateAuthFlow() applies later, so
            // a button is never rendered for a provider whose click would
            // immediately fail (closes #1218).
            $configError = $this->samlConfigurationService->describeProviderConfigError($providerId);
            if ($configError !== null) {
                $this->logger->warning('Hiding SAML provider {provider}: {error}', [
                    'provider' => $providerId,
                    'error' => $configError,
                ]);
                continue;
            }

            $availableProviders[$providerId] = [
                'id' => $providerId,
                'name' => $config['name'] ?? ucfirst($providerId),
                'display_name' => $config['display_name'] ?? $config['name'] ?? ucfirst($providerId),
            ];
        }

        return $availableProviders;
    }

    public function initiateAuthFlow(string $providerId): string
    {
        try {
            $this->logger->info('Initiating SAML auth flow for provider: {provider}', ['provider' => $providerId]);

            // Validate configuration before starting flow
            $configErrors = $this->samlConfigurationService->validatePermissionTemplateMapping();
            if (!empty($configErrors)) {
                $this->logger->error('Cannot initiate SAML flow - configuration errors: {errors}', [
                    'errors' => implode(', ', $configErrors)
                ]);
                throw new \RuntimeException('Configuration validation failed: ' . implode(', ', $configErrors));
            }

            $auth = $this->createAuth($providerId);
            if (!$auth) {
                $configError = $this->samlConfigurationService->describeProviderConfigError($providerId);
                $reason = $configError ?? 'provider could not be initialised';
                $this->logger->error('Failed to create SAML auth for {provider}: {reason}', [
                    'provider' => $providerId,
                    'reason' => $reason,
                ]);
                throw new \RuntimeException(sprintf(
                    "SAML provider '%s' is not usable: %s",
                    $providerId,
                    $reason
                ));
            }

            // Store provider ID for callback processing
            $this->setSessionValue('saml_provider', $providerId);
            $this->logger->info('Stored provider ID in session: {provider_id}, Session: {session_fingerprint}', [
                'provider_id' => $providerId,
                'session_fingerprint' => TokenFingerprint::of($this->session->id())
            ]);

            // Initiate SSO and get the redirect URL (stay=true prevents immediate redirect and returns URL)
            $redirectUrl = $auth->login(self::relayStateFor($providerId), [], false, false, true);
            $this->setFlowCookie((string) $auth->getLastRequestID(), $providerId);

            $this->logger->info('Generated SAML SSO URL: {url}', ['url' => $redirectUrl]);

            return $redirectUrl;
        } catch (\Exception $e) {
            $this->logger->error('Error initiating SAML auth flow for {provider}: {error}', [
                'provider' => $providerId,
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }

    /**
     * The RelayState sent with login and logout requests: the provider id, which
     * handleAssertion() reads back when the session no longer holds it.
     */
    public static function relayStateFor(string $providerId): string
    {
        return base64_encode(json_encode(['provider' => $providerId]));
    }

    /**
     * Consumes the posted assertion and finishes the login. Returns the application
     * path the caller must redirect to when a second factor is still owed, null otherwise.
     */
    public function handleAssertion(): ?string
    {
        $this->logger->info('Processing SAML assertion');

        // The flow cookie is a stateless blob a captured request carries again; consumeAssertion() is what makes a response single-use
        $flow = $this->takeFlowCookie();
        $providerId = $flow['provider'] ?? $this->getSessionValue('saml_provider', '');

        // If provider ID not in session, try to get it from RelayState
        $relayStateParam = $this->request->getPostParam('RelayState');
        if (empty($providerId) && !empty($relayStateParam)) {
            try {
                $relayState = json_decode(base64_decode($relayStateParam), true);
                if (isset($relayState['provider'])) {
                    $providerId = $relayState['provider'];
                    $this->logger->info('Retrieved provider ID from RelayState: {provider}', ['provider' => $providerId]);
                }
            } catch (\Exception $e) {
                $this->logger->warning('Failed to decode RelayState: {error}', ['error' => $e->getMessage()]);
            }
        }

        if (empty($providerId)) {
            $this->logger->warning('No provider ID in session or RelayState during SAML assertion. Session: {session_fingerprint}', [
                'session_fingerprint' => TokenFingerprint::of($this->session->id())
            ]);
            $sessionEntity = new FlashMessage(_('Authentication failed: Invalid session'), 'danger');
            $this->authenticationService->auth($sessionEntity);
            return null;
        }

        $providers = $this->configManager->get('saml', 'providers', []);
        if (!is_string($providerId) || !isset($providers[$providerId]) || !$this->isProviderEnabled($providerId, $providers[$providerId])) {
            $this->logger->warning('SAML assertion refused: provider {provider} is unknown or disabled', ['provider' => is_string($providerId) ? $providerId : '']);
            $this->authenticationService->auth(new FlashMessage(_('Authentication failed!'), 'danger'));
            $this->unsetSessionValue('saml_provider');
            return null;
        }

        try {
            return $this->withProxyServerVars(fn(): ?string => $this->processAssertion($providerId, $flow['request_id'] ?? null), $this->getAcsUrl());
        } catch (\Exception $e) {
            $this->logger->error('SAML authentication error: {error}', ['error' => $e->getMessage()]);
            $sessionEntity = new FlashMessage(_('Authentication failed!'), 'danger');
            $this->authenticationService->auth($sessionEntity);

            // Clean up session data on exception
            $this->unsetSessionValue('saml_provider');
        }

        return null;
    }

    /**
     * Records the assertion ID, so the same response cannot sign in twice. False when the ID
     * was seen before, is missing, or cannot be stored. Without a store nothing is checked.
     */
    private function consumeAssertion(Auth $auth): bool
    {
        if ($this->assertionStore === null) {
            return true;
        }

        $assertionId = (string)$auth->getLastAssertionId();
        if ($assertionId === '') {
            $this->logger->warning('SAML response refused: the assertion has no ID');
            return false;
        }

        $notOnOrAfter = (int)$auth->getLastAssertionNotOnOrAfter() ?: $this->conditionsNotOnOrAfter($auth);
        $expiresAt = ($notOnOrAfter > 0 ? $notOnOrAfter : time() + self::ASSERTION_FALLBACK_TTL) + self::ASSERTION_CLOCK_MARGIN;

        try {
            if ($this->assertionStore->consume($assertionId, $expiresAt)) {
                return true;
            }
        } catch (\Throwable $e) {
            $this->logger->error('SAML assertion ID could not be recorded: {error}', ['error' => $e->getMessage()]);
            return false;
        }

        $this->logger->warning('SAML response refused: assertion {assertion} was already used', ['assertion' => $assertionId]);
        return false;
    }

    /**
     * Conditions/@NotOnOrAfter of the processed response, which php-saml enforces when the
     * subject confirmation carries none. 0 when absent.
     */
    private function conditionsNotOnOrAfter(Auth $auth): int
    {
        $xml = $auth->getLastResponseXML();
        if (!is_string($xml) || $xml === '') {
            return 0;
        }

        $document = new \DOMDocument();
        if (!@$document->loadXML($xml, LIBXML_NONET)) {
            return 0;
        }
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('saml', 'urn:oasis:names:tc:SAML:2.0:assertion');
        $node = $xpath->query('//saml:Assertion/saml:Conditions/@NotOnOrAfter')->item(0);

        return $node instanceof \DOMAttr ? (int)Utils::parseSAML2Time($node->value) : 0;
    }

    /**
     * Processes the posted SAML response for $providerId: validates it, provisions the
     * user and finishes the login. Runs with the proxy server variables in place.
     * $requestId is the AuthnRequest this browser started; the response must answer it
     * unless the provider allows IdP-initiated sign-in.
     * Returns the path to redirect to when MFA is owed, null otherwise.
     */
    private function processAssertion(string $providerId, ?string $requestId): ?string
    {
        $auth = $this->createAuth($providerId);
        if (!$auth) {
            throw new \RuntimeException("Provider {$providerId} not found");
        }

        $allowIdpInitiated = !empty($this->samlConfigurationService->getProviderConfig($providerId)['allow_idp_initiated']);
        if ($requestId === null && !$allowIdpInitiated) {
            $this->logger->warning('SAML response for {provider} refused: no sign-in was started from this browser, or it expired', [
                'provider' => $providerId,
            ]);
            $sessionEntity = new FlashMessage(_('Authentication failed: the sign-in was not started from this browser or took too long. Please try again.'), 'danger');
            $this->authenticationService->auth($sessionEntity);
            return null;
        }

        // Debug SAML response
        $this->logger->info('Processing SAML response. POST data keys: {keys}', ['keys' => array_keys($this->request->getPostParams())]);
        $this->logger->info('SAML Response length: {length}', ['length' => strlen((string) $this->request->getPostParam('SAMLResponse', ''))]);

        // Process the SAML response; with a request ID php-saml rejects a missing or different InResponseTo
        $this->withPublicRequestUri(fn() => $auth->processResponse($allowIdpInitiated ? null : $requestId), $this->getAcsUrl());

        $errors = $auth->getErrors();
        if (!empty($errors)) {
            $errorMsg = implode(', ', $errors);
            $this->logger->error('SAML assertion processing errors: {errors}', ['errors' => $errorMsg]);
            $this->logger->error('Last error reason: {reason}', ['reason' => $auth->getLastErrorReason()]);

            // Get more detailed error information
            $lastErrorException = $auth->getLastErrorException();
            if ($lastErrorException) {
                $this->logger->error('SAML error exception: {exception}', ['exception' => $lastErrorException->getMessage()]);
            }

            $sessionEntity = new FlashMessage(_('Authentication failed!'), 'danger');
            $this->authenticationService->auth($sessionEntity);
            return null;
        }

        if (!$auth->isAuthenticated()) {
            $this->logger->warning('SAML authentication failed - not authenticated');
            $sessionEntity = new FlashMessage(_('Authentication failed: Invalid SAML response'), 'danger');
            $this->authenticationService->auth($sessionEntity);
            return null;
        }

        if (!$this->consumeAssertion($auth)) {
            $this->authenticationService->auth(new FlashMessage(_('Authentication failed!'), 'danger'));
            return null;
        }

        // Get user information from SAML attributes
        $userInfo = $this->getUserInfoFromAssertion($auth, $providerId);

        // Log user info details
        $this->logger->info('SAML User Info received: {userinfo}', [
            'userinfo' => [
                'username' => $userInfo->getUsername(),
                'email' => $userInfo->getEmail(),
                'display_name' => $userInfo->getDisplayName(),
                'name_id' => $userInfo->getNameId(),
                'groups' => $userInfo->getGroups(),
                'provider' => $userInfo->getProviderId(),
                'is_valid' => $userInfo->isValid()
            ]
        ]);

        // Provision or update user (reuse OIDC provisioning service)
        $userId = $this->userProvisioningService->provisionUser($userInfo, $providerId);

        if ($userId && !$this->userProvisioningService->isActiveUser($userId)) {
            $this->logger->warning('SAML login refused, account {userId} is disabled', ['userId' => $userId]);
            $this->setSessionValue('userlogin', $userInfo->getUsername());
            $this->auditService->logLoginFailed(AuthMethod::SAML, LoginFailureReason::ACCOUNT_DISABLED);
            $this->authenticationService->auth(new FlashMessage(_('The user account is disabled.'), 'danger'));
            return null;
        }

        if ($userId) {
            $this->logger->info('Successfully authenticated SAML user: {username}', ['username' => $userInfo->getUsername()]);

            // Get the actual database username
            $databaseUsername = $this->userProvisioningService->getDatabaseUsername($userId);
            if (!$databaseUsername) {
                $this->logger->error('Could not get database username for user ID: {userId}', ['userId' => $userId]);
                $databaseUsername = $userInfo->getUsername();
            }

            $this->logger->info('Using database username for session: {username}', ['username' => $databaseUsername]);

            // A new sign-in starts from an empty session, so nothing of an earlier login carries over:
            // a pending identity layered on another user's session would be promoted by the MFA step
            $this->session->regenerateId(true);
            $this->session->clear();
            $this->logger->info('Session ID regenerated for SAML user {username}', ['username' => $databaseUsername]);

            // Set userlogin for MFA verification page
            $this->setSessionValue('userlogin', $databaseUsername);

            // Log successful authentication to database
            $this->auditService->logLoginSuccess(AuthMethod::SAML);

            // Ensure a CSRF token exists for subsequent requests
            $this->csrfTokenService->ensureTokenExists();
            $this->logger->info('CSRF token ensured for SAML session.');

            // Check if MFA is globally enabled
            $mfaGloballyEnabled = $this->configManager->get('security', 'mfa.enabled', false);

            // Check if MFA is enabled for this user
            $mfaRequired = $mfaGloballyEnabled && $this->mfaService->isMfaEnabled($userId);

            if ($mfaRequired) {
                $this->logger->info('MFA is required for SAML user {username}', ['username' => $databaseUsername]);

                // Store user details temporarily for MFA verification - DO NOT set userid yet!
                // This prevents API requests from bypassing MFA by checking isAuthenticated()
                $this->setSessionValue('pending_userid', $userId);
                $this->setSessionValue('pending_name', $userInfo->getDisplayName());
                $this->setSessionValue('pending_email', $userInfo->getEmail());
                $this->setSessionValue('pending_auth_used', UserProvisioningService::AUTH_METHOD_SAML);
                $this->setSessionValue('pending_auth_method_used', UserProvisioningService::AUTH_METHOD_SAML);
                $this->setSessionValue('sso_instance', ExternalSessionGuard::instanceFingerprint($this->configManager));

                // Store SAML-specific data as pending
                $this->setSessionValue('pending_saml_provider', $providerId);
                $this->setSessionValue('pending_saml_name_id', $userInfo->getNameId());
                $this->setSessionValue('pending_saml_session_index', $userInfo->getSessionIndex());

                // Use our centralized MFA session manager to set MFA required
                (new MfaSessionManager($this->session, $this->logger))->setMfaRequired($userId, $this->mfaService->sessionBinding($userId));

                return '/mfa/verify';
            } else {
                // No MFA required, proceed with full authentication
                // NOW it's safe to set userid since MFA is not required
                $this->setSessionValue('userid', $userId);
                $this->setSessionValue('name', $userInfo->getDisplayName());
                $this->setSessionValue('userfullname', $userInfo->getDisplayName());
                $this->setSessionValue('email', $userInfo->getEmail());
                $this->setSessionValue('useremail', $userInfo->getEmail());
                $this->setSessionValue('auth_used', UserProvisioningService::AUTH_METHOD_SAML);
                $this->setSessionValue('auth_method_used', UserProvisioningService::AUTH_METHOD_SAML);
                $this->setSessionValue('sso_instance', ExternalSessionGuard::instanceFingerprint($this->configManager));
                $this->setSessionValue('authenticated', true);
                // Clears any stale pending state from an abandoned MFA login,
                // which would otherwise bounce this session back to /mfa/verify.
                (new MfaSessionManager($this->session, $this->logger))->setMfaNotRequired();

                // Set SAML-specific session variables for logout detection
                $this->setSessionValue('saml_authenticated', true);
                $this->setSessionValue('saml_provider', $providerId);
                $this->setSessionValue('saml_name_id', $userInfo->getNameId());
                $this->setSessionValue('saml_session_index', $userInfo->getSessionIndex());

                $this->authenticationService->redirectToIndex();
            }
        } else {
            $this->logger->warning('Failed to provision SAML user: {username}', ['username' => $userInfo->getUsername()]);
            $this->setSessionValue('userlogin', $userInfo->getUsername());
            $this->auditService->logLoginFailed(AuthMethod::SAML);
            $sessionEntity = new FlashMessage(_('Authentication failed: Unable to create or update user account'), 'danger');
            $this->authenticationService->auth($sessionEntity);

            // Clean up session data on provisioning failure
            $this->unsetSessionValue('saml_provider');
        }

        return null;
    }

    /**
     * Runs $fn with OneLogin's idea of the current URL set to $endpointUrl, the endpoint we
     * advertised for this message (or, without one, HTTPS and SERVER_PORT forced as behind a
     * reverse proxy), and restores both when $fn returns or throws.
     */
    private function withProxyServerVars(callable $fn, string $endpointUrl = ''): mixed
    {
        $originalHttps = $_SERVER['HTTPS'] ?? null;
        $originalPort = $_SERVER['SERVER_PORT'] ?? null;

        if ($this->isReverseProxyEnvironment()) {
            $_SERVER['HTTPS'] = 'on';
            $_SERVER['SERVER_PORT'] = '443';
        }
        $pinned = $this->pinSelfUrl($endpointUrl);

        try {
            return $fn();
        } finally {
            if ($pinned) {
                // Static state; php-saml's own redirect exits before this runs
                Utils::setBaseURL('');
            }
            if ($originalHttps !== null) {
                $_SERVER['HTTPS'] = $originalHttps;
            } else {
                unset($_SERVER['HTTPS']);
            }
            if ($originalPort !== null) {
                $_SERVER['SERVER_PORT'] = $originalPort;
            } else {
                unset($_SERVER['SERVER_PORT']);
            }
        }
    }

    public function initiateSingleLogout(string $providerId): ?string
    {
        try {
            $this->logger->info('Initiating SAML single logout for provider: {provider}', ['provider' => $providerId]);

            $auth = $this->createAuth($providerId);
            if (!$auth) {
                $this->logger->error('Failed to create SAML auth for logout: {provider}', ['provider' => $providerId]);
                return null;
            }

            $nameId = $this->getSessionValue('saml_name_id');
            $sessionIndex = $this->getSessionValue('saml_session_index');

            if ($nameId) {
                // A null returnTo makes php-saml build RelayState from the request Host header.
                return $auth->logout(self::relayStateFor($providerId), [], $nameId, $sessionIndex, true);
            }

            return null;
        } catch (\Exception $e) {
            $this->logger->error('Error initiating SAML logout for {provider}: {error}', [
                'provider' => $providerId,
                'error' => $e->getMessage()
            ]);
            return null;
        }
    }

    public function handleSingleLogout(): void
    {
        $this->logger->info('Handling SAML single logout');

        $providerId = $this->getSessionValue('saml_provider', '');
        if (empty($providerId)) {
            $this->logger->warning('No provider ID in session during SAML logout');
            return;
        }

        try {
            $auth = $this->createAuth($providerId);
            if ($auth) {
                $sloUrl = $this->getSloUrl();
                $this->withProxyServerVars(fn() => $this->withPublicRequestUri(fn() => $auth->processSLO(), $sloUrl), $sloUrl);

                $errors = $auth->getErrors();
                if (!empty($errors)) {
                    $this->logger->error('SAML logout errors: {errors}', ['errors' => implode(', ', $errors)]);
                }
            }
        } catch (\Exception $e) {
            $this->logger->error('SAML logout error: {error}', ['error' => $e->getMessage()]);
        }

        // Clear SAML session data
        $this->unsetSessionValue('saml_authenticated');
        $this->unsetSessionValue('saml_provider');
        $this->unsetSessionValue('saml_name_id');
        $this->unsetSessionValue('saml_session_index');

        // If SLO was pending, destroy the entire session now
        if ($this->getSessionValue('saml_slo_pending', false)) {
            $this->unsetSessionValue('saml_slo_pending');
            $this->session->destroy();
        }
    }

    public function generateMetadata(string $providerId): string
    {
        try {
            $settings = new Settings($this->samlConfigurationService->generateOneLoginSettings($providerId));
            $metadata = $settings->getSPMetadata();

            $errors = $settings->validateMetadata($metadata);
            if (!empty($errors)) {
                $this->logger->error('SAML metadata validation errors: {errors}', ['errors' => implode(', ', $errors)]);
                throw new \RuntimeException('Invalid metadata generated: ' . implode(', ', $errors));
            }

            return $metadata;
        } catch (\Exception $e) {
            $this->logger->error('Error generating SAML metadata for {provider}: {error}', [
                'provider' => $providerId,
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }

    private function createAuth(string $providerId): ?Auth
    {
        if ($this->auth !== null) {
            return $this->auth;
        }

        try {
            $settings = $this->samlConfigurationService->generateOneLoginSettings($providerId);
            return new Auth($settings);
        } catch (\Exception $e) {
            $this->logger->error('Failed to create SAML Auth: {error}', ['error' => $e->getMessage()]);
            return null;
        }
    }

    private function getUserInfoFromAssertion(Auth $auth, string $providerId): SamlUserInfo
    {
        $attributes = $auth->getAttributes();
        $nameId = $auth->getNameId();
        $sessionIndex = $auth->getSessionIndex();

        $config = $this->samlConfigurationService->getProviderConfig($providerId);
        $mapping = $config['user_mapping'] ?? [];

        // Extract user information from SAML attributes using configured mapping
        $username = $this->getAttributeValue($attributes, $mapping['username'] ?? 'username') ?: $nameId;
        $email = $this->getAttributeValue($attributes, $mapping['email'] ?? 'email');
        $firstName = $this->getAttributeValue($attributes, $mapping['first_name'] ?? 'firstName');
        $lastName = $this->getAttributeValue($attributes, $mapping['last_name'] ?? 'lastName');
        $displayName = $this->getAttributeValue($attributes, $mapping['display_name'] ?? 'displayName');
        $groups = $this->getAttributeValue($attributes, $mapping['groups'] ?? 'groups', [], true);

        return new SamlUserInfo(
            username: $username,
            email: $email,
            firstName: $firstName,
            lastName: $lastName,
            displayName: $displayName,
            groups: $groups,
            providerId: $providerId,
            nameId: $nameId,
            sessionIndex: $sessionIndex,
            rawAttributes: $attributes
        );
    }

    private function getAttributeValue(array $attributes, string $attributeName, $default = '', bool $multiValue = false)
    {
        if (!isset($attributes[$attributeName])) {
            return $default;
        }

        $value = $attributes[$attributeName];

        // For multi-valued attributes (like groups), return the full array
        if ($multiValue) {
            if (is_array($value)) {
                return $value;
            }
            // Single value should still be returned as array for consistency
            return $value ? [$value] : $default;
        }

        // For single-valued attributes, get the first value
        if (is_array($value)) {
            return $value[0] ?? $default;
        }

        return $value;
    }

    private function isProviderEnabled(string $providerId, array $config): bool
    {
        // Respect the enabled flag - if explicitly set to false, provider is disabled
        if (isset($config['enabled']) && !$config['enabled']) {
            return false;
        }

        // For display purposes, only require basic URL configuration
        // Certificate validation will happen during actual authentication
        return !empty($config['entity_id']) && !empty($config['sso_url']);
    }

    private function setFlowCookie(string $requestId, string $providerId): void
    {
        $acsUrl = $this->getAcsUrl();
        if (parse_url($acsUrl, PHP_URL_SCHEME) !== 'https' && !in_array(parse_url($acsUrl, PHP_URL_HOST), ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
            $this->logger->warning(
                'SAML ACS URL {url} is not HTTPS, so the browser drops the sign-in cookie and the response will be refused; serve Poweradmin over HTTPS or set allow_idp_initiated for provider {provider}',
                ['url' => $acsUrl, 'provider' => $providerId]
            );
        }

        $payload = json_encode(['provider' => $providerId, 'request_id' => $requestId, 'iat' => time()], JSON_THROW_ON_ERROR);
        $this->writeFlowCookie($this->flowEncryptionService()->encrypt($payload), time() + self::FLOW_COOKIE_TTL);
    }

    /**
     * Reads and clears the flow cookie. Returns its provider and request ID, or null
     * when there is none or it cannot be decrypted.
     *
     * @return array{provider: string, request_id: string}|null
     */
    private function takeFlowCookie(): ?array
    {
        $rawCookie = $_COOKIE[self::FLOW_COOKIE_NAME] ?? '';
        if (!is_string($rawCookie) || $rawCookie === '') {
            return null;
        }

        $this->writeFlowCookie('', time() - 3600);

        try {
            $payload = json_decode($this->flowEncryptionService()->decrypt($rawCookie), true);
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to decrypt SAML flow cookie: {error}', ['error' => $e->getMessage()]);
            return null;
        }

        $provider = is_array($payload) ? ($payload['provider'] ?? null) : null;
        $requestId = is_array($payload) ? ($payload['request_id'] ?? null) : null;
        if (!is_string($provider) || $provider === '' || !is_string($requestId) || $requestId === '') {
            $this->logger->warning('SAML flow cookie has an invalid payload');
            return null;
        }

        // The cookie expiry is only advice to the browser, so the age is enforced here
        $issuedAt = $payload['iat'] ?? null;
        $age = is_int($issuedAt) ? time() - $issuedAt : null;
        if ($age === null || $age > self::FLOW_COOKIE_TTL || $age < -self::FLOW_COOKIE_CLOCK_SKEW) {
            $this->logger->warning('SAML flow cookie is expired or has no valid issue time');
            return null;
        }

        return ['provider' => $provider, 'request_id' => $requestId];
    }

    private function writeFlowCookie(string $value, int $expires): void
    {
        setcookie(self::FLOW_COOKIE_NAME, $value, [
            'expires' => $expires,
            'path' => '/',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'None',
        ]);
    }

    /**
     * OneLogin rebuilds the URL a message was sent to from SERVER_PORT and the Host header,
     * which a port mapping in front of PHP changes; the IdP sends to the endpoint we
     * advertised (ACS or SLS, which an operator may host apart), so check against that.
     */
    private function pinSelfUrl(string $endpointUrl): bool
    {
        $parts = parse_url($endpointUrl);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);
        Utils::setSelfProtocol($scheme);
        Utils::setSelfHost($parts['host']);
        Utils::setSelfPort((string)($parts['port'] ?? ($scheme === 'https' ? 443 : 80)));

        return true;
    }

    /**
     * Runs a php-saml check with REQUEST_URI carrying the path prefix that a proxy serving
     * Poweradmin under a sub-path stripped, so the rebuilt URL matches $endpointUrl.
     * php-saml's own base path setting cannot do this: it also deletes the prefix from the
     * middle of the request path (a /saml prefix turned /saml/acs into acs).
     */
    private function withPublicRequestUri(callable $fn, string $endpointUrl): mixed
    {
        $originalUri = $_SERVER['REQUEST_URI'] ?? null;
        $prefix = self::strippedPathPrefix((string)parse_url($endpointUrl, PHP_URL_PATH), explode('?', (string)$originalUri, 2)[0]);
        if ($prefix === '') {
            return $fn();
        }

        $_SERVER['REQUEST_URI'] = $prefix . $originalUri;
        try {
            return $fn();
        } finally {
            $_SERVER['REQUEST_URI'] = $originalUri;
        }
    }

    /**
     * The leading part of $endpointPath that $requestPath lacks, or '' when the request
     * path is the whole endpoint path or not its tail.
     */
    private static function strippedPathPrefix(string $endpointPath, string $requestPath): string
    {
        $endpointPath = rtrim($endpointPath, '/');
        $requestPath = rtrim($requestPath, '/');
        if (!str_starts_with($requestPath, '/') || $requestPath === $endpointPath || !str_ends_with($endpointPath, $requestPath)) {
            return '';
        }

        return substr($endpointPath, 0, -strlen($requestPath));
    }

    private function getSloUrl(): string
    {
        try {
            $sloUrl = $this->samlConfigurationService->getServiceProviderConfig()['single_logout_service_url'] ?? '';
        } catch (\RuntimeException) {
            return '';
        }

        return is_string($sloUrl) ? $sloUrl : '';
    }

    private function getAcsUrl(): string
    {
        try {
            $acsUrl = $this->samlConfigurationService->getServiceProviderConfig()['assertion_consumer_service_url'] ?? '';
        } catch (\RuntimeException) {
            return '';
        }

        return is_string($acsUrl) ? $acsUrl : '';
    }

    private function flowEncryptionService(): PasswordEncryptionService
    {
        return new PasswordEncryptionService((string) $this->configManager->get('security', 'session_key', ''));
    }

    /**
     * Session management methods following existing patterns
     */
    private function setSessionValue(string $key, $value): void
    {
        $this->session->set($key, $value);
    }

    private function getSessionValue(string $key, $default = null)
    {
        return $this->session->get($key, $default);
    }

    private function unsetSessionValue(string $key): void
    {
        if ($this->session->has($key)) {
            $this->session->remove($key);
        }
    }

    /**
     * Detect if we're running behind a reverse proxy that terminates SSL
     * Uses standard proxy detection methods without hardcoded service names
     */
    private function isReverseProxyEnvironment(): bool
    {
        // Check for standard reverse proxy headers
        $proxyHeaders = [
            'HTTP_X_FORWARDED_PROTO',
            'HTTP_X_FORWARDED_SSL',
            'HTTP_X_FORWARDED_HOST',
            'HTTP_X_REAL_IP',
            'HTTP_X_FORWARDED_FOR',
            'HTTP_CF_VISITOR',
            'HTTP_X_FORWARDED_SCHEME',
            'HTTP_FORWARDED'
        ];

        foreach ($proxyHeaders as $header) {
            if (isset($_SERVER[$header])) {
                return true;
            }
        }

        // Check if HTTPS is expected in configuration but not detected in environment
        $spConfig = $this->configManager->get('saml', 'sp', []);
        $configuredAcsUrl = $spConfig['assertion_consumer_service_url'] ?? '';
        if (str_starts_with($configuredAcsUrl, 'https://') && empty($_SERVER['HTTPS'])) {
            return true;
        }

        // Check for protocol mismatch in X-Forwarded-Proto
        $forwardedProto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '';
        if ($forwardedProto === 'https' && empty($_SERVER['HTTPS'])) {
            return true;
        }

        return false;
    }
}
