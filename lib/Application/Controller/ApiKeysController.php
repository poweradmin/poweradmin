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

namespace Poweradmin\Application\Controller;

use DateTime;
use Exception;
use Poweradmin\BaseController;
use Poweradmin\Domain\Model\ApiKey;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Repository\ApiKeyRepositoryInterface;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Service\ApiKeyService;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Repository\DbApiKeyRepository;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use Poweradmin\Domain\Service\SessionKeys;

/**
 * Controller for managing API keys
 *
 * @package Poweradmin\Application\Controller
 */
class ApiKeysController extends BaseController
{
    private const REVEAL_TTL_SECONDS = 300;

    private ApiKeyService $apiKeyService;
    private ApiKeyRepositoryInterface $apiKeyRepository;
    private ZoneRepositoryInterface $zoneRepository;
    private LegacyLogger $auditLogger;
    private IpAddressRetriever $ipAddressRetriever;

    /**
     * Matched route name, captured before setCurrentPage() overwrites the 'page' key.
     * The router sets it from the real match after merging GET and POST, so it cannot
     * be spoofed by a query parameter and each action keeps the verbs its route allows.
     */
    private string $routeName;

    /**
     * Constructor
     *
     * @param array $request Request parameters
     */
    public function __construct(array $request)
    {
        parent::__construct($request);

        $this->routeName = (string)($request['page'] ?? '');
        $this->apiKeyRepository = DbApiKeyRepository::withCanonicalZoneScopes($this->db, $this->config);
        $this->apiKeyService = new ApiKeyService(
            $this->apiKeyRepository,
            $this->db,
            $this->config,
            $this->messageService
        );
        $this->zoneRepository = $this->createZoneRepository();
        $this->auditLogger = new LegacyLogger($this->db);
        $this->ipAddressRetriever = new IpAddressRetriever($_SERVER);
    }

    /**
     * Run the controller
     */
    public function run(): void
    {
        // Check if API is enabled in the config
        if (!$this->config->get('api', 'enabled', false)) {
            $this->showError(_('The API feature is disabled in the system configuration.'));
            return;
        }

        // Allow ueberuser or users with api_manage_keys permission to manage API keys
        if (
            !$this->hasPermission('user_is_ueberuser') &&
            !$this->hasPermission('api_manage_keys')
        ) {
            $this->showError(_('You do not have permission to manage API keys.'));
            return;
        }

        // Set the current page for navigation highlighting
        $this->setCurrentPage('api_keys');
        $this->setPageTitle(_('API Keys'));

        $action = $this->getActionFromRoute($this->routeName) ?? 'list';

        switch ($action) {
            case 'list':
                $this->listApiKeys();
                break;
            case 'add':
                $this->addApiKey();
                break;
            case 'edit':
                $this->editApiKey();
                break;
            case 'delete':
                $this->deleteApiKey();
                break;
            case 'regenerate':
                $this->regenerateSecretKey();
                break;
            case 'created':
                $this->showRevealedKey('api_key_created.html', 'created');
                break;
            case 'regenerated':
                $this->showRevealedKey('api_key_regenerated.html', 'regenerated');
                break;
            case 'toggle':
                $this->toggleApiKey();
                break;
            default:
                $this->listApiKeys();
                break;
        }
    }

    /**
     * Map route name to action
     */
    private function getActionFromRoute(?string $routeName): ?string
    {
        return match ($routeName) {
            'api_keys_list' => 'list',
            'api_keys_add' => 'add',
            'api_keys_edit' => 'edit',
            'api_keys_delete' => 'delete',
            'api_keys_regenerate' => 'regenerate',
            'api_keys_created' => 'created',
            'api_keys_regenerated' => 'regenerated',
            'api_keys_toggle' => 'toggle',
            default => null,
        };
    }

    /**
     * Show the list of API keys
     */
    private function listApiKeys(): void
    {
        $this->forgetExpiredReveals();
        $apiKeys = $this->apiKeyService->getAllApiKeys();

        $this->render('api_keys.html', [
            'api_keys' => $apiKeys,
            'max_keys_per_user' => $this->config->get('api', 'max_keys_per_user', 5),
            'current_keys_count' => $this->apiKeyRepository->countByUser($_SESSION[SessionKeys::USERID]),
            'can_add_more' => $this->hasPermission('user_is_ueberuser') ||
                $this->apiKeyRepository->countByUser($_SESSION[SessionKeys::USERID]) < $this->config->get('api', 'max_keys_per_user', 5)
        ]);
    }

    /**
     * Add a new API key
     */
    private function addApiKey(): void
    {
        // Handle form submission
        if ($this->isPost()) {
            $this->validateCsrfToken();

            // Process form data
            // Stored raw: Twig escapes on output, so a pre-escaped name would show entities and grow on every save
            $name = $this->getRawNameInput();
            $expiresAt = $this->getSafeRequestValue('expires_at');
            $scope = $this->getScopeInputFromRequest();

            // Validate form data
            // Invalid UTF-8 would be stored and then break the list page's escaper
            if (empty($name) || !mb_check_encoding($name, 'UTF-8')) {
                $this->showError(_('API key name is required.'));
                return;
            }

            // Parse expiration date if provided
            $expiresAtDate = null;
            if (!empty($expiresAt)) {
                try {
                    $expiresAtDate = new DateTime($expiresAt);
                } catch (Exception $e) {
                    $this->showError(_('Invalid expiration date format.'));
                    return;
                }
            }

            $zones = $this->assignableZoneIds($scope['zones']);
            if ($zones === null) {
                $this->showError(_('You do not have permission to access this zone.'));
                return;
            }

            // Create the API key
            $apiKey = $this->apiKeyService->createApiKey(
                $name,
                $expiresAtDate,
                $scope['is_readonly'],
                $scope['operations'],
                $zones
            );

            if ($apiKey !== null) {
                $this->auditLogger->logApiInfo(sprintf(
                    'client_ip:%s user:%s operation:api_key_create key_id:%d key_name:%s',
                    $this->ipAddressRetriever->getClientIp(),
                    $this->getUserContextService()->getLoggedInUsername(),
                    $apiKey->getId(),
                    $apiKey->getName()
                ));

                $this->revealOnce($apiKey, 'created');
                return;
            }

            // Error occurred, it was already added to the message service by the API key service
        }

        // Show the add form
        $this->render('api_key_add.html', [
            'available_zones' => $this->getAssignableZones(),
            'zone_scopes_ready' => $this->apiKeyService->zoneScopesReady(),
            'available_operations' => ApiKeyScope::OPERATIONS,
        ]);
    }

    /**
     * Edit an existing API key
     */
    private function editApiKey(): void
    {
        $id = (int)$this->getSafeRequestValue('id');

        // Get the API key
        $apiKey = $this->apiKeyService->getApiKey($id);

        if ($apiKey === null) {
            $this->showError(_('API key not found or you do not have permission to edit it.'));
            return;
        }

        // Handle form submission
        if ($this->isPost()) {
            $this->validateCsrfToken();

            // Process form data
            // Stored raw: Twig escapes on output, so a pre-escaped name would show entities and grow on every save
            $name = $this->getRawNameInput();
            $expiresAt = $this->getSafeRequestValue('expires_at');
            $disabled = $this->getSafeRequestValue('disabled') === 'on';
            $scope = $this->getScopeInputFromRequest();

            // Validate form data
            // Invalid UTF-8 would be stored and then break the list page's escaper
            if (empty($name) || !mb_check_encoding($name, 'UTF-8')) {
                $this->showError(_('API key name is required.'));
                return;
            }

            // Parse expiration date if provided
            $expiresAtDate = null;
            if (!empty($expiresAt)) {
                try {
                    $expiresAtDate = new DateTime($expiresAt);
                } catch (Exception $e) {
                    $this->showError(_('Invalid expiration date format.'));
                    return;
                }
            }

            $zones = $this->assignableZoneIds($scope['zones']);
            if ($zones === null) {
                $this->showError(_('You do not have permission to access this zone.'));
                return;
            }
            $zones = $this->keepHiddenScope($zones, $apiKey->getZoneIds() ?? []);

            // Kept apart from $apiKey, so a refused edit re-renders the stored key
            $updated = $this->apiKeyService->updateApiKey(
                $id,
                $name,
                $expiresAtDate,
                $disabled,
                $scope['is_readonly'],
                $scope['operations'],
                $zones
            );

            if ($updated !== null) {
                $this->auditLogger->logApiInfo(sprintf(
                    'client_ip:%s user:%s operation:api_key_edit key_id:%d key_name:%s',
                    $this->ipAddressRetriever->getClientIp(),
                    $this->getUserContextService()->getLoggedInUsername(),
                    $id,
                    $updated->getName()
                ));

                $this->messageService->addMessage('api_keys', 'success', _('API key updated successfully.'));
                $this->redirect('/settings/api-keys');
                return;
            }

            // Error occurred, it was already added to the message service by the API key service
        }

        // Show the edit form
        $this->render('api_key_edit.html', [
            'api_key' => $apiKey,
            'available_zones' => $this->getAssignableZones(),
            'available_operations' => ApiKeyScope::OPERATIONS,
            'selected_zones' => $apiKey->getZoneIds() ?? [],
            'selected_operations' => $apiKey->getAllowedOperations() ?? [],
            'zone_scopes_ready' => $this->apiKeyService->zoneScopesReady(),
            'zone_scope_unmapped' => ApiKeyService::hasUnmappedZoneScope($apiKey),
        ]);
    }

    /**
     * Delete an API key
     */
    private function deleteApiKey(): void
    {
        $id = (int)$this->getSafeRequestValue('id');

        // Handle form submission for confirmation
        if ($this->isPost()) {
            $this->validateCsrfToken();

            // Get key name before deletion for logging
            $apiKeyForLog = $this->apiKeyService->getApiKey($id);
            $keyName = $apiKeyForLog !== null ? $apiKeyForLog->getName() : 'unknown';

            // Delete the API key
            $success = $this->apiKeyService->deleteApiKey($id);

            if ($success) {
                $this->auditLogger->logApiInfo(sprintf(
                    'client_ip:%s user:%s operation:api_key_delete key_id:%d key_name:%s',
                    $this->ipAddressRetriever->getClientIp(),
                    $this->getUserContextService()->getLoggedInUsername(),
                    $id,
                    $keyName
                ));

                $this->messageService->addMessage('api_keys', 'success', _('API key deleted successfully.'));
            }

            $this->redirect('/settings/api-keys');
            return;
        }

        // Get the API key
        $apiKey = $this->apiKeyService->getApiKey($id);

        if ($apiKey === null) {
            $this->showError(_('API key not found or you do not have permission to delete it.'));
            return;
        }

        // Show the delete confirmation
        $this->render('api_key_delete.html', [
            'api_key' => $apiKey
        ]);
    }

    /**
     * Regenerate the secret key for an API key
     */
    private function regenerateSecretKey(): void
    {
        $id = (int)$this->getSafeRequestValue('id');

        // Handle form submission for confirmation
        if ($this->isPost()) {
            $this->validateCsrfToken();

            // Regenerate the secret key
            $apiKey = $this->apiKeyService->regenerateSecretKey($id);

            if ($apiKey !== null) {
                $this->auditLogger->logApiInfo(sprintf(
                    'client_ip:%s user:%s operation:api_key_regenerate key_id:%d key_name:%s',
                    $this->ipAddressRetriever->getClientIp(),
                    $this->getUserContextService()->getLoggedInUsername(),
                    $id,
                    $apiKey->getName()
                ));

                $this->revealOnce($apiKey, 'regenerated');
                return;
            }

            // Error occurred, it was already added to the message service by the API key service
        }

        // Get the API key
        $apiKey = $this->apiKeyService->getApiKey($id);

        if ($apiKey === null) {
            $this->showError(_('API key not found or you do not have permission to edit it.'));
            return;
        }

        // Show the regenerate confirmation
        $this->render('api_key_regenerate.html', [
            'api_key' => $apiKey
        ]);
    }

    /**
     * Parks the plain secret in the session and redirects, so reloading the
     * page that shows it cannot repeat the POST that made it.
     */
    private function revealOnce(ApiKey $apiKey, string $kind): void
    {
        $parked = $this->pendingReveals();
        $parked[(int)$apiKey->getId()] = ['secret' => $apiKey->getSecretKey(), 'kind' => $kind, 'at' => time()];
        $this->getUserContextService()->setSessionData(SessionKeys::API_KEY_REVEAL, $parked);
        $this->redirect('/settings/api-keys/' . (int)$apiKey->getId() . '/' . $kind);
    }

    /**
     * Parked secrets still waiting for their page, keyed by key id; entries
     * whose redirect never arrived expire so the plain secret does not linger.
     *
     * @return array<int, array{secret: string, kind: string, at: int}>
     */
    private function pendingReveals(): array
    {
        $parked = $this->getUserContextService()->getSessionData(SessionKeys::API_KEY_REVEAL);
        if (!is_array($parked)) {
            return [];
        }
        return array_filter($parked, static fn($entry): bool => is_array($entry) && isset($entry['secret'], $entry['kind'], $entry['at'])
            && time() - (int)$entry['at'] <= self::REVEAL_TTL_SECONDS);
    }

    /**
     * Rewrites the parked secrets without expired entries, so an abandoned one leaves the session.
     */
    private function forgetExpiredReveals(): void
    {
        $context = $this->getUserContextService();
        if ($context->getSessionData(SessionKeys::API_KEY_REVEAL) === null) {
            return;
        }
        $parked = $this->pendingReveals();
        if ($parked === []) {
            $context->unsetSessionData(SessionKeys::API_KEY_REVEAL);
        } else {
            $context->setSessionData(SessionKeys::API_KEY_REVEAL, $parked);
        }
    }

    /**
     * Shows the parked secret once; without it (a reload, another key) the list opens instead.
     */
    private function showRevealedKey(string $template, string $kind): void
    {
        $context = $this->getUserContextService();
        $parked = $this->pendingReveals();
        $id = (int)$this->getSafeRequestValue('id');
        $entry = $parked[$id] ?? null;
        unset($parked[$id]);
        if ($parked === []) {
            $context->unsetSessionData(SessionKeys::API_KEY_REVEAL);
        } else {
            $context->setSessionData(SessionKeys::API_KEY_REVEAL, $parked);
        }

        $stored = $entry !== null && $entry['kind'] === $kind ? $this->apiKeyService->getApiKey($id) : null;
        if ($stored === null) {
            $this->redirect('/settings/api-keys');
            return;
        }

        $shown = new ApiKey(
            $stored->getName(),
            (string)$entry['secret'],
            $stored->getCreatedBy(),
            $stored->getCreatedAt(),
            null,
            $stored->isDisabled(),
            $stored->getExpiresAt(),
            $id
        );

        $this->render($template, ['api_key' => $shown]);
    }

    /**
     * Toggle the disabled status of an API key
     */
    private function toggleApiKey(): void
    {
        $this->validateCsrfToken();

        $id = (int)$this->getSafeRequestValue('id');
        $disable = $this->getSafeRequestValue('disable') === '1';

        // Toggle the API key status
        $apiKey = $this->apiKeyService->toggleApiKey($id, $disable);

        if ($apiKey !== null) {
            $status = $disable ? 'disabled' : 'enabled';

            $this->auditLogger->logApiInfo(sprintf(
                'client_ip:%s user:%s operation:api_key_toggle key_id:%d key_name:%s status:%s',
                $this->ipAddressRetriever->getClientIp(),
                $this->getUserContextService()->getLoggedInUsername(),
                $id,
                $apiKey->getName(),
                $status
            ));

            $translatedStatus = $disable ? _('disabled') : _('enabled');
            $this->messageService->addMessage('api_keys', 'success', sprintf(_('API key %s successfully.'), $translatedStatus));
        }

        $this->redirect('/settings/api-keys');
    }

    /**
     * The submitted key name, trimmed and not HTML-escaped.
     */
    private function getRawNameInput(): string
    {
        $value = $this->requestData['name'] ?? '';

        return is_scalar($value) ? trim((string)$value) : '';
    }

    /**
     * Read the optional scope fields (read-only, operations, zones) from the form.
     *
     * @return array{is_readonly: bool, operations: array<mixed>|null, zones: int[]}
     */
    private function getScopeInputFromRequest(): array
    {
        // Only extract raw form values here; ApiKeyService sanitizes the operation
        // list and the model/repository normalize the zone IDs on persistence.
        $operations = $this->requestData['operations'] ?? null;
        $zones = $this->requestData['zones'] ?? [];

        return [
            'is_readonly' => $this->getSafeRequestValue('is_readonly') === 'on',
            // A single value is wrapped so the service can refuse it instead of reading "all"
            'operations' => is_array($operations) || $operations === null ? $operations : [$operations],
            'zones' => is_array($zones) ? $zones : [],
        ];
    }

    /**
     * Submitted zone ids as integers, or null when one is outside the zones the editor may assign.
     *
     * @param array<mixed> $submitted
     * @return int[]|null
     */
    private function assignableZoneIds(array $submitted): ?array
    {
        $assignable = array_column($this->getAssignableZones(), 'id');
        $ids = [];
        foreach ($submitted as $id) {
            $id = is_scalar($id) ? (int)$id : 0;
            if (!in_array($id, $assignable, true)) {
                return null;
            }
            $ids[] = $id;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Adds back the stored zone ids the form cannot show (deleted zones, zones the editor
     * cannot see), so an edit that never rendered them does not drop the restriction.
     *
     * @param int[] $zones
     * @param int[] $stored
     * @return int[]
     */
    private function keepHiddenScope(array $zones, array $stored): array
    {
        $assignable = array_column($this->getAssignableZones(), 'id');
        $hidden = array_filter(
            array_map('intval', $stored),
            static fn(int $id): bool => $id > 0 && !in_array($id, $assignable, true)
        );

        return array_values(array_unique([...$zones, ...$hidden]));
    }

    /**
     * Zones the current user may scope a key to: their own zones, or all zones
     * for an administrator. Returned as lightweight id/name pairs for the picker.
     *
     * @return array<int, array{id: int, name: string, utf8_name: string}>
     */
    private function getAssignableZones(): array
    {
        $userId = $this->getUserContextService()->getLoggedInUserId();
        $viewOthers = $this->hasPermission('user_is_ueberuser');

        $zones = $this->zoneRepository->listZones($userId, $viewOthers, [], 0, 100000);

        return array_map(static fn(array $zone): array => [
            'id' => (int) $zone['id'],
            'name' => $zone['name'],
            'utf8_name' => $zone['utf8_name'],
        ], $zones);
    }
}
