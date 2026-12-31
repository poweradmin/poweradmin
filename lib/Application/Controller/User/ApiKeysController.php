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

namespace Poweradmin\Application\Controller\User;

use DateTime;
use Exception;
use Poweradmin\Application\Controller\BaseController;
use Poweradmin\Application\Service\ControllerEnvironment;
use Poweradmin\Domain\Model\ApiKey;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Model\ZoneSummary;
use Poweradmin\Domain\Repository\ApiKeyRepositoryInterface;
use Poweradmin\Domain\Repository\ZoneReadRepositoryInterface;
use Poweradmin\Domain\Service\Auth\ApiKeyService;
use Poweradmin\Domain\Service\Auth\SessionKeys;

/**
 * Renders the API key list page and links to the add, edit, delete and regenerate actions.
 */
class ApiKeysController extends BaseController
{
    private const REVEAL_TTL_SECONDS = 300;

    private ?ApiKeyService $apiKeyService = null;
    private ?ApiKeyRepositoryInterface $apiKeyRepository = null;
    private ?ZoneReadRepositoryInterface $zoneRepository = null;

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
    public function __construct(array $request, ?ControllerEnvironment $environment = null)
    {
        parent::__construct($request, true, $environment);
        $this->routeName = (string)($request['page'] ?? '');
    }

    private function apiKeyRepository(): ApiKeyRepositoryInterface
    {
        return $this->apiKeyRepository ??= $this->services()->apiKeyRepository();
    }

    private function apiKeyService(): ApiKeyService
    {
        return $this->apiKeyService ??= $this->services()->apiKeyService();
    }

    private function zoneRepository(): ZoneReadRepositoryInterface
    {
        return $this->zoneRepository ??= $this->services()->zoneRepository();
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
            !$this->hasPermission(Permission::PERM_USER_IS_UEBERUSER) &&
            !$this->hasPermission(Permission::PERM_API_MANAGE_KEYS)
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
        $apiKeys = $this->apiKeyService()->getAllApiKeys();

        $this->render('api_keys.html', [
            'api_keys' => $apiKeys,
            'max_keys_per_user' => $this->config->get('api', 'max_keys_per_user', 5),
            'current_keys_count' => $this->apiKeyRepository()->countByUser((int)$this->getCurrentUserId()),
            'can_add_more' => $this->hasPermission(Permission::PERM_USER_IS_UEBERUSER) ||
                $this->apiKeyRepository()->countByUser((int)$this->getCurrentUserId()) < $this->config->get('api', 'max_keys_per_user', 5)
        ]);
    }

    /**
     * Add a new API key
     */
    private function addApiKey(): void
    {
        // Handle form submission
        if ($this->isPost()) {
            // Process form data
            // Stored raw: Twig escapes on output, so a pre-escaped name would show entities and grow on every save
            $name = trim($this->httpRequest->getPostString('name'));
            $expiresAt = $this->getSafeRequestValue('expires_at');
            $scope = $this->getScopeInputFromRequest();
            $templateId = $this->templateIdFromRequest();
            if ($templateId === -1) {
                $this->showError(_('Invalid API key permission template.'));
                return;
            }

            // Validate form data
            // Invalid UTF-8 would be stored and then break the list page's escaper
            if (empty($name) || !mb_check_encoding($name, 'UTF-8')) {
                $this->showError(_('API key name is required.'));
                return;
            }

            $zones = self::mergeZoneScope($scope['zones'], null, $this->assignableZoneIds());
            if ($zones === null) {
                $this->messageService->addMessage('api_key_add', 'error', _('A selected zone is not available for this API key.'));
                $this->renderAddForm();
                return;
            }
            $scope['zones'] = $zones;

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

            // Create the API key
            $created = $this->apiKeyService()->createApiKey(
                $name,
                $expiresAtDate,
                $scope['is_readonly'],
                $scope['operations'],
                $scope['zones'],
                permissionTemplateId: $templateId === 0 ? null : $templateId
            );

            if ($created->success) {
                $apiKey = $created->key;
                $this->services()->auditService()->logApiKeyCreate((int)$apiKey->getId(), $apiKey->getName());

                $this->revealOnce($apiKey, 'created');
                return;
            }

            $this->messageService->addMessage('api_key_add', 'error', (string)$created->message);
        }

        $this->renderAddForm();
    }

    private function renderAddForm(): void
    {
        $this->render('api_key_add.html', [
            'available_zones' => $this->getAssignableZones(),
            'zone_scopes_ready' => $this->apiKeyService()->zoneScopesReady(),
            'available_operations' => ApiKeyScope::OPERATIONS,
            'permission_templates' => $this->apiKeyService()->listPermissionTemplates(),
        ]);
    }

    /**
     * Edit an existing API key
     */
    private function editApiKey(): void
    {
        $id = (int)$this->getSafeRequestValue('id');

        // Get the API key
        $apiKey = $this->apiKeyService()->getApiKey($id);

        if ($apiKey === null) {
            $this->showError(_('API key not found or you do not have permission to edit it.'));
            return;
        }

        // Handle form submission
        if ($this->isPost()) {
            // Process form data
            // Stored raw: Twig escapes on output, so a pre-escaped name would show entities and grow on every save
            $name = trim($this->httpRequest->getPostString('name'));
            $expiresAt = $this->getSafeRequestValue('expires_at');
            $disabled = $this->getSafeRequestValue('disabled') === 'on';
            $scope = $this->getScopeInputFromRequest();
            $templateId = $this->templateIdFromRequest();
            if ($templateId === -1) {
                $this->showError(_('Invalid API key permission template.'));
                return;
            }

            // Validate form data
            // Invalid UTF-8 would be stored and then break the list page's escaper
            if (empty($name) || !mb_check_encoding($name, 'UTF-8')) {
                $this->showError(_('API key name is required.'));
                return;
            }

            $zones = self::mergeZoneScope($scope['zones'], $apiKey->getZoneIds(), $this->assignableZoneIds());
            if ($zones === null) {
                $this->messageService->addMessage('api_key_edit', 'error', _('A selected zone is not available for this API key.'));
                $this->renderEditForm($apiKey);
                return;
            }
            $scope['zones'] = $zones;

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

            $scopeBefore = [
                'read_only' => $apiKey->isReadonly(),
                'operations' => $apiKey->getAllowedOperations(),
                'zones' => $apiKey->getZoneIds(),
                'permission_template_id' => $apiKey->getPermissionTemplateId(),
            ];

            // Update the API key
            $updated = $this->apiKeyService()->updateApiKey(
                $id,
                $name,
                $expiresAtDate,
                $disabled,
                $scope['is_readonly'],
                $scope['operations'],
                $scope['zones'],
                permissionTemplateId: $templateId
            );

            if ($updated->success) {
                $this->services()->auditService()->logApiKeyEdit(
                    $id,
                    $updated->key->getName(),
                    self::scopeChanges($scopeBefore, [
                        'read_only' => $updated->key->isReadonly(),
                        'operations' => $updated->key->getAllowedOperations(),
                        'zones' => $updated->key->getZoneIds(),
                        'permission_template_id' => $updated->key->getPermissionTemplateId(),
                    ])
                );

                $this->messageService->addMessage('api_keys', 'success', _('API key updated successfully.'));
                $this->redirect('/settings/api-keys');
                return;
            }

            $this->messageService->addMessage('api_key_edit', 'error', (string)$updated->message);
        }

        $this->renderEditForm($apiKey);
    }

    private function templateIdFromRequest(): ?int
    {
        $value = $this->httpRequest->getPostParam('permission_template_id');
        if ($value === null) {
            return null;
        }
        return is_string($value) && preg_match('/^(0|[1-9][0-9]{0,9})$/D', $value) === 1 && (int)$value <= 2147483647 ? (int)$value : -1;
    }

    private function renderEditForm(ApiKey $apiKey): void
    {
        $this->render('api_key_edit.html', [
            'api_key' => $apiKey,
            'available_zones' => $this->getAssignableZones(),
            'available_operations' => ApiKeyScope::OPERATIONS,
            'permission_templates' => $this->apiKeyService()->listPermissionTemplates(),
            'selected_zones' => $apiKey->getZoneIds() ?? [],
            'selected_operations' => $apiKey->getAllowedOperations() ?? [],
            'zone_scopes_ready' => $this->apiKeyService()->zoneScopesReady(),
            'zone_scope_unmapped' => ApiKeyService::hasUnmappedZoneScope($apiKey),
        ]);
    }

    /**
     * The zone list to store: the submitted ids, which must all be assignable, plus the stored
     * ids the form cannot show (deleted zones, zones the editor cannot see) so an edit keeps them.
     *
     * @param array<mixed> $submitted
     * @param int[]|null $stored
     * @param int[] $assignable
     * @return int[]|null Null when a submitted id is not assignable
     */
    public static function mergeZoneScope(array $submitted, ?array $stored, array $assignable): ?array
    {
        $submittedIds = array_values(array_unique(array_map('intval', $submitted)));
        if (array_diff($submittedIds, $assignable) !== []) {
            return null;
        }

        // The id-0 marker of an unmapped scope is never written back.
        $hidden = array_filter(array_diff(array_map('intval', $stored ?? []), $assignable), static fn(int $id): bool => $id > 0);

        return array_values(array_unique(array_merge($submittedIds, $hidden)));
    }

    /**
     * @return int[]
     */
    private function assignableZoneIds(): array
    {
        return array_map(static fn(array $zone): int => $zone['id'], $this->getAssignableZones());
    }

    /**
     * The scope fields an edit changed, for the audit line; unchanged ones are left out.
     *
     * @param array{read_only: bool, operations: ?array, zones: ?array, permission_template_id?: ?int} $before
     * @param array{read_only: bool, operations: ?array, zones: ?array, permission_template_id?: ?int} $after
     * @return array<string, string>
     */
    public static function scopeChanges(array $before, array $after): array
    {
        $changes = [];
        if ($before['read_only'] !== $after['read_only']) {
            $changes['read_only'] = ($after['read_only'] ? 'yes' : 'no');
        }
        foreach (['operations', 'zones'] as $field) {
            $old = self::scopeList($before[$field]);
            $new = self::scopeList($after[$field]);
            if ($old !== $new) {
                $changes[$field . '_before'] = $old;
                $changes[$field . '_after'] = $new;
            }
        }

        if (($before['permission_template_id'] ?? null) !== ($after['permission_template_id'] ?? null)) {
            $changes['permission_template_id_before'] = (string)($before['permission_template_id'] ?? 'inherit');
            $changes['permission_template_id_after'] = (string)($after['permission_template_id'] ?? 'inherit');
        }

        return $changes;
    }

    /** @param array<mixed>|null $values Null or empty means the key is not restricted on that axis */
    private static function scopeList(?array $values): string
    {
        if ($values === null || $values === []) {
            return 'all';
        }
        $values = array_map('strval', $values);
        sort($values);

        return implode(',', $values);
    }

    /**
     * Delete an API key
     */
    private function deleteApiKey(): void
    {
        $id = (int)$this->getSafeRequestValue('id');

        // Handle form submission for confirmation
        if ($this->isPost()) {
            $deleted = $this->apiKeyService()->deleteApiKey($id);

            if ($deleted->success) {
                $this->services()->auditService()->logApiKeyDelete($id, $deleted->key->getName());
                $this->messageService->addMessage('api_keys', 'success', _('API key deleted successfully.'));
            } else {
                $this->messageService->addMessage('api_keys', 'error', (string)$deleted->message);
            }

            $this->redirect('/settings/api-keys');
            return;
        }

        // Get the API key
        $apiKey = $this->apiKeyService()->getApiKey($id);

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

        $apiKey = $this->apiKeyService()->getApiKey($id);
        if ($apiKey === null) {
            $this->showError(_('API key not found or you do not have permission to edit it.'));
            return;
        }

        // Handle form submission for confirmation
        if ($this->isPost()) {
            $regenerated = $this->apiKeyService()->regenerateSecretKey($id);

            if ($regenerated->success) {
                $this->services()->auditService()->logApiKeyRegenerate($id, $regenerated->key->getName());

                $this->revealOnce($regenerated->key, 'regenerated');
                return;
            }

            $this->messageService->addMessage('api_key_regenerate', 'error', (string)$regenerated->message);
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

        $stored = $entry !== null && $entry['kind'] === $kind ? $this->apiKeyService()->getApiKey($id) : null;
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
        $id = (int)$this->getSafeRequestValue('id');
        $disable = $this->getSafeRequestValue('disable') === '1';

        // Toggle the API key status
        $toggled = $this->apiKeyService()->toggleApiKey($id, $disable);

        if ($toggled->success) {
            $this->services()->auditService()->logApiKeyToggle($id, $toggled->key->getName(), $disable);

            $translatedStatus = $disable ? _('disabled') : _('enabled');
            $this->messageService->addMessage('api_keys', 'success', sprintf(_('API key %s successfully.'), $translatedStatus));
        } else {
            $this->messageService->addMessage('api_keys', 'error', (string)$toggled->message);
        }

        $this->redirect('/settings/api-keys');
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
     * Zones the current user may scope a key to: their own zones, or all zones
     * for an administrator. Returned as lightweight id/name pairs for the picker.
     *
     * @return array<int, array{id: int, name: string, utf8_name: string}>
     */
    private function getAssignableZones(): array
    {
        $userId = $this->getUserContextService()->getLoggedInUserId();
        $viewOthers = $this->hasPermission(Permission::PERM_USER_IS_UEBERUSER);

        $zones = $this->zoneRepository()->listZones($userId, $viewOthers, [], 0, 100000);

        return array_map(static fn(ZoneSummary $zone): array => [
            'id' => $zone->id,
            'name' => $zone->name,
            'utf8_name' => $zone->utf8Name,
        ], $zones);
    }
}
