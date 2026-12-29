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

use Poweradmin\Application\Controller\BaseController;
use Poweradmin\Application\Service\User\GroupMembershipService;
use Poweradmin\Application\Service\Auth\UserAuthenticationService;
use Poweradmin\Application\Service\User\PasswordChangeService;
use Poweradmin\Application\Service\User\PasswordPolicyService;
use Poweradmin\Application\Service\User\UserCommandFactory;
use Poweradmin\Application\Service\User\UserFormMessages;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Service\Auth\SelfEditFieldGuard;
use Poweradmin\Domain\Service\Auth\PermissionTemplateAssignmentGuard;
use Poweradmin\Application\Service\Web\AuditService;
use Poweradmin\Application\Service\Zone\ZoneLimitMessages;
use Poweradmin\Application\Service\Zone\ZoneLimitInput;
use Poweradmin\Domain\Repository\PermissionTemplateRepositoryInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Poweradmin\Domain\Enum\AuthMethod;

/**
 * Handles the edit-user form: updates the profile, password, template and group memberships of a user.
 */
class EditUserController extends BaseController
{
    private ?PasswordPolicyService $policyService = null;
    private ?PermissionTemplateRepositoryInterface $permissionTemplateRepository = null;
    private ?AuditService $auditService = null;
    private ?PasswordChangeService $passwordChangeService = null;

    private function policyService(): PasswordPolicyService
    {
        return $this->policyService ??= $this->services()->passwordPolicyService();
    }

    private function permissionTemplateRepository(): PermissionTemplateRepositoryInterface
    {
        return $this->permissionTemplateRepository ??= $this->services()->permissionTemplateRepository();
    }

    private function passwordChangeService(): PasswordChangeService
    {
        return $this->passwordChangeService ??= new PasswordChangeService(
            $this->services()->userRepository(),
            UserAuthenticationService::fromConfig($this->config),
            $this->getUserContextService(),
            $this->services()->loginAttemptService(),
            $this->services()->clientContext()->ip
        );
    }

    private function auditService(): AuditService
    {
        return $this->auditService ??= $this->services()->auditService();
    }

    public function run(): void
    {
        $editId = $this->requireNumericParam('id');

        $this->checkEditPermissions($editId);

        // Set the current page for navigation highlighting
        $this->setCurrentPage('edit_user');
        $this->setPageTitle(_('Edit User'));

        $policyConfig = $this->policyService()->getPolicyConfig();

        if ($this->isPost()) {
            // Check if this is a group addition request
            $action = $this->httpRequest->getPostParam('action');
            if ($action === 'add_groups') {
                $this->handleAddToGroups($editId);
            } else {
                $this->updateUser($editId, $policyConfig);
            }
        } else {
            $this->showUserEditForm($editId, $policyConfig);
        }
    }

    private function updateUser(int $editId, array $policyConfig): void
    {
        $stored = $this->getUserDetails($editId);
        // A form opened before another editor saved would put back what they changed
        if (!hash_equals($this->editFormState($editId, $stored), $this->httpRequest->getPostString('form_state'))) {
            $this->setMessage('edit_user', 'error', _('This user was changed by someone else after you opened the form. Review the current values and save again.'));
            $this->showUserEditForm($editId, $policyConfig);
            return;
        }
        if (!$this->validateInput($editId, $stored)) {
            $this->showUserEditForm($editId, $policyConfig);
            return;
        }

        $callerId = (int)$this->getCurrentUserId();
        $input = $this->prepareUserData($editId, $stored, $callerId);

        // A new username or email is a way into the account, so it needs the same right as its password
        if (SelfEditFieldGuard::changesSignInIdentity($stored, $input) && !$this->mayChangeSignInMethod($editId)) {
            $this->setMessage('edit_user', 'error', _('Authentication settings can only be changed by an administrator'));
            $this->showUserEditForm($editId, $policyConfig);
            return;
        }

        // A borrowed session must not redirect the account's mail, rename it or move its sign-in
        // method without the password; an account that is not local cannot do any of that itself
        $identityChange = SelfEditFieldGuard::changesSignInIdentity($stored, $input);
        $methodChange = $this->changesOwnSignInMethod($editId, $stored, $input);
        if ($editId === $callerId && ($identityChange || $methodChange)) {
            $method = AuthMethod::fromDb($stored['auth_type'] ?? null);
            $error = null;
            if (($identityChange && ($method === AuthMethod::LDAP || $method === AuthMethod::REMOTE_USER)) || ($methodChange && !$method->allowsLocalPassword())) {
                $error = _('Authentication settings can only be changed by an administrator');
            } elseif ($method->allowsLocalPassword()) {
                [$confirmed, $message] = $this->passwordChangeService()->confirmCurrentPassword((string)$this->httpRequest->getPostParam('current_password', ''));
                $error = $confirmed ? null : $message;
            }
            if ($error !== null) {
                $this->setMessage('edit_user', 'error', $error);
                $this->showUserEditForm($editId, $policyConfig);
                return;
            }
        }

        // Only a superuser's form carries the field; anyone else's post of it is ignored
        $zoneLimits = $this->services()->zoneOwnershipLimit();
        $zoneLimit = null;
        if ($zoneLimits->maySetLimits($callerId) && $this->httpRequest->getPostParam('max_zones') !== null) {
            $zoneLimit = ZoneLimitInput::fromForm($this->httpRequest->getPostParam('max_zones'));
            if (!$zoneLimit['valid']) {
                $this->setMessage('edit_user', 'error', _('Enter a zone limit of 0 or more, or leave it empty.'));
                $this->showUserEditForm($editId, $policyConfig);
                return;
            }
        }

        // Same gate as the API: a chosen template must stay within the caller's own authority.
        if (array_key_exists('perm_templ', $input)) {
            $templateError = PermissionTemplateAssignmentGuard::apply($this->services()->permissionService(), null, $callerId, $input, $editId);
            if ($templateError !== null) {
                $this->setMessage('edit_user', 'error', UserFormMessages::templateAssignmentError($templateError));
                $this->showUserEditForm($editId, $policyConfig);
                return;
            }
        }

        $updated = UserCommandFactory::update(
            $input,
            $this->remoteUserControlEditable($editId) ? $this->useRemoteUserAfterEdit($editId, $stored) : null
        );
        if (!is_array($updated)) {
            $updated = $this->services()->userManagementService()->updateUser($editId, $updated, $callerId);
        }
        if ($updated['success']) {
            $username = (string)($input['username'] ?? $stored['username']);
            $oldPermTempl = (int)$stored['tpl_id'];
            $newPermTempl = (int)($input['perm_templ'] ?? $oldPermTempl);
            $this->auditService()->logUserEdit($username, $newPermTempl, match (true) {
                $this->useLdapAfterEdit($editId, $stored) => 'ldap',
                $this->useRemoteUserAfterEdit($editId, $stored) => 'remote_user',
                default => 'sql',
            });

            if (!empty($updated['mfa_reset'])) {
                $this->auditService()->logMfaResetByEmailChange($username);
            }

            if ($oldPermTempl !== $newPermTempl) {
                $this->auditService()->logPermTemplateChange($username, $oldPermTempl, $newPermTempl);
            }

            $limitWarning = null;
            if ($zoneLimit !== null && $zoneLimit['limit'] !== $this->services()->userRepository()->findZoneLimit($editId)) {
                $zoneLimits->setUserLimit($callerId, $editId, $zoneLimit['limit']);
                $limitWarning = ZoneLimitMessages::belowUsage($username, $zoneLimits->userZoneCount($editId), $zoneLimits->userLimit($editId));
            }

            $isOwnProfile = $editId === $this->getUserContextService()->getLoggedInUserId();
            $canViewAllUsers = $this->hasPermission(Permission::PERM_USER_VIEW_OTHERS);
            $canEditAllUsers = $this->hasPermission(Permission::PERM_USER_EDIT_OTHERS);

            if ($isOwnProfile && !$canViewAllUsers && !$canEditAllUsers) {
                // Limited user edited their own profile - redirect to home
                $this->setMessage('index', 'success', _('Your profile has been updated successfully.'));
                $this->redirect('/');
            } else {
                // User with admin permissions - redirect to users list
                $this->setMessage('users', 'success', _('The user has been updated successfully.'));
                if ($limitWarning !== null) {
                    $this->setMessage('users', 'warning', $limitWarning);
                }
                $this->redirect('/users');
            }
        } else {
            $this->setMessage('edit_user', 'error', UserFormMessages::errorMessage($updated, $this->policyService()));
            $this->showUserEditForm($editId, $policyConfig);
        }
    }

    /**
     * @param array<string, mixed> $stored The user's row as getUserDetails() returns it
     */
    private function validateInput(int $editId, array $stored): bool
    {
        $constraints = [
            'username' => [
                new Assert\NotBlank()
            ]
        ];

        // External-auth users have an IdP-managed (read-only, possibly empty) email,
        // so don't enforce the email constraint here - the submitted value is ignored
        // anyway and requiring it would block all edits when the IdP supplied none.
        // A user being converted to a local account (LDAP unchecked) is no longer
        // managed, so the email requirement applies again.
        // The same goes for your own LDAP or web server row: its email input is read-only and
        // a change is refused, so validating it would only reject the stored (maybe empty) value.
        $method = AuthMethod::fromDb($stored['auth_type'] ?? null);
        $ownExternal = $editId === (int)$this->getCurrentUserId() && ($method === AuthMethod::LDAP || $method === AuthMethod::REMOTE_USER);
        if (!$ownExternal && !self::isIdpManaged($stored['auth_type'] ?? null, $this->identitySyncedAfterEdit($editId, $stored))) {
            $constraints['email'] = [
                new Assert\NotBlank(),
                new Assert\Email()
            ];
        }

        $this->setValidationConstraints($constraints);
        $data = $this->httpRequest->getPostParams();

        if (!$this->doValidateRequest($data)) {
            $this->setMessage('edit_user', 'error', _('Please fill in all required fields correctly.'));
            return false;
        }

        return true;
    }

    private function checkEditPermissions(int $editId): void
    {
        $isOwnProfile = $editId === $this->getUserContextService()->getLoggedInUserId();
        $canEditOwn = $this->hasPermission(Permission::PERM_USER_EDIT_OWN);
        $canEditOthers = $this->hasPermission(Permission::PERM_USER_EDIT_OTHERS);

        if ((!$isOwnProfile || !$canEditOwn) && ($isOwnProfile || !$canEditOthers)) {
            $this->showError(_('You do not have the permission to edit this user.'));
        }

        // Prevent non-superusers from editing superuser accounts (privilege escalation protection)
        $targetIsSuperuser = $this->services()->permissionService()->isAdmin($editId);
        $currentIsSuperuser = $this->hasPermission(Permission::PERM_USER_IS_UEBERUSER);

        if ($targetIsSuperuser && !$currentIsSuperuser) {
            $this->showError(_('You do not have permission to edit a superuser account.'));
        }
    }

    /**
     * Whether this edit is a limited user maintaining their own account, in
     * which case auth-critical fields (username, LDAP flag) are not editable.
     */
    private function isRestrictedSelfEdit(int $editId): bool
    {
        return $editId === $this->getUserContextService()->getLoggedInUserId()
            && !$this->hasPermission(Permission::PERM_USER_EDIT_OTHERS);
    }

    /**
     * Whether the form offered the LDAP checkbox for this edit: it is hidden while
     * LDAP is off or on a superuser's own profile, and disabled on a restricted
     * self-edit (#1327). An unchecked box and a missing one post the same nothing,
     * so only a shown, enabled box counts as the user's answer.
     */
    private function ldapControlEditable(int $editId): bool
    {
        $isOwnProfile = $editId === $this->getUserContextService()->getLoggedInUserId();

        return $this->config->get('ldap', 'enabled', false)
            && !($isOwnProfile && $this->hasPermission(Permission::PERM_USER_IS_UEBERUSER))
            && !$this->isRestrictedSelfEdit($editId)
            && $this->mayChangeSignInMethod($editId);
    }

    /**
     * Pointing an account at LDAP or the web server hands its sign-in to whoever
     * holds that name there, so it needs the same right as setting its password.
     */
    private function mayChangeSignInMethod(int $editId): bool
    {
        $callerId = (int)$this->getUserContextService()->getLoggedInUserId();

        return $this->services()->apiPermissionService()->canEditUserPassword($callerId, $editId);
    }

    /**
     * Whether the form offered the web server checkbox, under the same rules as
     * the LDAP one.
     */
    private function remoteUserControlEditable(int $editId): bool
    {
        $isOwnProfile = $editId === $this->getUserContextService()->getLoggedInUserId();

        return $this->config->get('remote_user', 'enabled', false)
            && !($isOwnProfile && $this->hasPermission(Permission::PERM_USER_IS_UEBERUSER))
            && !$this->isRestrictedSelfEdit($editId)
            && $this->mayChangeSignInMethod($editId);
    }

    /**
     * Whether the web server signs the account in after this edit: the stored
     * method unless the form offered the choice.
     *
     * @param array<string, mixed> $stored
     */
    private function useRemoteUserAfterEdit(int $editId, array $stored): bool
    {
        if ($this->remoteUserControlEditable($editId)) {
            return $this->httpRequest->getPostParam('use_remote_user') === '1';
        }

        return ($stored['auth_type'] ?? '') === AuthMethod::REMOTE_USER->value;
    }

    /**
     * Whether the edit moves the account to another sign-in method, judged by the
     * command the service applies. An unparseable use_ldap counts as a change.
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $input
     */
    private function changesOwnSignInMethod(int $editId, array $stored, array $input): bool
    {
        $command = UserCommandFactory::update(
            array_intersect_key($input, ['use_ldap' => true]),
            $this->remoteUserControlEditable($editId) ? $this->useRemoteUserAfterEdit($editId, $stored) : null
        );
        if (is_array($command)) {
            return true;
        }

        $current = AuthMethod::fromDb($stored['auth_type'] ?? null);
        $after = $command->authMethodAfter($current);

        return $after !== null && $after !== $current;
    }

    /**
     * Whether the account's provider will still overwrite fullname and email after
     * this edit; switching the method off in the same edit hands them back.
     *
     * @param array<string, mixed> $stored
     */
    private function identitySyncedAfterEdit(int $editId, array $stored): bool
    {
        // Judged by the method the account has after the edit, so a conversion follows the new owner
        return match (true) {
            $this->useRemoteUserAfterEdit($editId, $stored) => $this->isRemoteUserSyncEnabled(),
            $this->useLdapAfterEdit($editId, $stored) => $this->isLdapSyncEnabled(),
            default => false,
        };
    }

    /**
     * The LDAP flag the account will carry after this edit: the stored one unless
     * the form offered the choice.
     *
     * @param array<string, mixed> $stored
     */
    private function useLdapAfterEdit(int $editId, array $stored): bool
    {
        if ($this->ldapControlEditable($editId)) {
            return $this->httpRequest->getPostParam('use_ldap') === '1';
        }

        // With LDAP switched off the row is loaded without use_ldap; auth_type still says
        return (bool)($stored['use_ldap'] ?? (($stored['auth_type'] ?? '') === 'ldap'));
    }

    /**
     * The fields this edit may write, from the form and the caller's rights.
     * Fields the caller may not change are left out so the stored values stay.
     *
     * @param array<string, mixed> $stored The user's row as getUserDetails() returns it
     * @return array<string, mixed>
     */
    private function prepareUserData(int $editId, array $stored, int $callerId): array
    {
        $isOwnProfile = $editId === $this->getUserContextService()->getLoggedInUserId();
        $canEditOthers = $this->hasPermission(Permission::PERM_USER_EDIT_OTHERS);
        $restrictedSelfEdit = $isOwnProfile && !$canEditOthers;
        $useLdap = $this->useLdapAfterEdit($editId, $stored);
        $useRemoteUser = $this->useRemoteUserAfterEdit($editId, $stored);

        // OIDC/SAML users have their identity fields owned by the IdP
        // (overwritten on the next sync), so ignore any submitted changes to them.
        $identity = self::resolveIdentityFields(
            $stored,
            (string)$this->httpRequest->getPostParam('fullname'),
            (string)$this->httpRequest->getPostParam('email'),
            $this->identitySyncedAfterEdit($editId, $stored)
        );

        $input = [
            'fullname' => $identity['fullname'],
            'email' => $identity['email'],
            'description' => (string)$this->httpRequest->getPostParam('description'),
        ];

        // Username and the LDAP flag are auth-critical, not self-service (#1327)
        if (!$restrictedSelfEdit) {
            $input['username'] = (string)$this->httpRequest->getPostParam('username');
        }
        if ($this->ldapControlEditable($editId)) {
            $input['use_ldap'] = $useLdap;
        }

        // Nobody deactivates themselves from their own profile
        if (!$isOwnProfile) {
            $input['active'] = $this->httpRequest->getPostParam('active') === '1' ? 1 : 0;
        }

        // Changing another user's password needs user_passwd_edit_others; without it
        // the posted password is ignored and the other fields still save. An LDAP
        // or web server account has no local password to set. Your own goes through
        // the change password page, which asks for the current one.
        $password = (string)$this->httpRequest->getPostParam('password', '');
        if ($password !== '' && !$isOwnProfile && !$useLdap && !$useRemoteUser && $this->services()->apiPermissionService()->canEditUserPassword($callerId, $editId)) {
            $input['password'] = $password;
        }

        // The template is written only by callers who may pick one, and never on a
        // limited self-edit or while the picker is hidden.
        $permTempl = $this->httpRequest->getPostParam('perm_templ');
        $mayPickTemplate = $this->hasPermission(Permission::PERM_USER_EDIT_TEMPL_PERM)
            && $this->config->get('permissions', 'show_user_access_templates', true)
            && !($isOwnProfile && !$canEditOthers);
        if ($mayPickTemplate && $permTempl !== null && $permTempl !== '') {
            $input['perm_templ'] = $permTempl;
        }

        return $input;
    }

    /**
     * Whether a user's identity fields (fullname/email) are owned by an external
     * identity provider, and so must stay read-only.
     *
     * OIDC/SAML sync fullname/email on login and would revert local edits.
     * LDAP and web server accounts are IdP-managed only while the method stays
     * on for the user AND its sync is configured; callers pass that combined state.
     */
    public static function isIdpManaged(?string $currentAuthMethod, bool $synced = false): bool
    {
        return AuthMethod::fromDb($currentAuthMethod)->isIdpManaged($synced);
    }

    private function isLdapSyncEnabled(): bool
    {
        return (bool)$this->config->get('ldap', 'sync_user_info', false);
    }

    /**
     * The form locks fullname and email together, so they are the web server's only
     * when it sends both; with one attribute both stay editable and sign-in still
     * refreshes the one it sends.
     */
    private function isRemoteUserSyncEnabled(): bool
    {
        return (bool)$this->config->get('remote_user', 'sync_user_info', true)
            && $this->config->get('remote_user', 'email_attribute', '') !== ''
            && $this->config->get('remote_user', 'name_attribute', '') !== '';
    }

    /**
     * Resolve the fullname/email to persist for a user edit.
     *
     * When the account is IdP-managed, the identity provider owns these fields
     * (overwritten on the next sync), so the stored values are kept and
     * submitted changes discarded. Otherwise the submitted values are used.
     *
     * @param array $userData The persisted user record (expects auth_type, fullname, email)
     * @param string $submittedFullname Fullname from the form
     * @param string $submittedEmail Email from the form
     * @return array{fullname: string, email: string}
     */
    public static function resolveIdentityFields(array $userData, string $submittedFullname, string $submittedEmail, bool $synced = false): array
    {
        if (self::isIdpManaged($userData['auth_type'] ?? null, $synced)) {
            return [
                'fullname' => (string)($userData['fullname'] ?? ''),
                'email' => (string)($userData['email'] ?? ''),
            ];
        }

        return [
            'fullname' => $submittedFullname,
            'email' => $submittedEmail,
        ];
    }

    public function showUserEditForm(int $editId, array $policyConfig): void
    {
        $user = $this->getUserDetails($editId);
        $permissions = $this->getUserPermissions($editId);

        // Check if password changes should be disabled for external auth users
        $isExternalAuth = AuthMethod::fromDb($user['auth_type'] ?? null)->isExternal();

        // Fetch user's group memberships
        $groupMemberRepo = $this->services()->userGroupMemberRepository();
        $userGroupRepo = $this->services()->userGroupRepository();

        $memberships = $groupMemberRepo->findByUserId($editId);
        $isAdmin = $this->hasPermission(Permission::PERM_USER_IS_UEBERUSER);
        $currentUserId = $this->getUserContextService()->getLoggedInUserId();
        $allGroups = $isAdmin ? $userGroupRepo->findAll() : $userGroupRepo->findByUserId($currentUserId);

        // Get list of group IDs user is already a member of
        $memberGroupIds = array_map(function ($membership) {
            return $membership->getGroupId();
        }, $memberships);

        $userGroups = array_map(function ($membership) use ($allGroups) {
            $groupId = $membership->getGroupId();
            foreach ($allGroups as $group) {
                if ($group->getId() === $groupId) {
                    return [
                        'id' => $group->getId(),
                        'name' => $group->getName(),
                        'description' => $group->getDescription()
                    ];
                }
            }
            return null;
        }, $memberships);
        $userGroups = array_filter($userGroups); // Remove nulls

        // Get available groups (groups user is NOT a member of)
        $availableGroups = array_filter($allGroups, function ($group) use ($memberGroupIds) {
            return !in_array($group->getId(), $memberGroupIds);
        });

        $availableGroupsArray = array_map(function ($group) {
            return [
                'id' => $group->getId(),
                'name' => $group->getName(),
                'description' => $group->getDescription()
            ];
        }, $availableGroups);

        $this->render('edit_user.html', [
            'edit_id' => $editId,
            'form_state' => $this->editFormState($editId, $user),
            'name' => $user['fullname'] ?: $user['username'],
            'user' => $user,
            'session_user_id' => $this->getUserContextService()->getLoggedInUserId(),
            'check' => $user['active'] == "1" ? " CHECKED" : "",
            'edit_templ_perm' => $permissions['edit_templ_perm'],
            'edit_own_perm' => $permissions['edit_own'],
            'perm_passwd_edit_others' => $permissions['passwd_edit_others'],
            'permission_templates' => $this->permissionTemplateRepository()->listPermissionTemplates('user'),
            'user_permissions' => $this->permissionTemplateRepository()->getPermissionsByTemplateId((int)$user['tpl_id']),
            'ldap_use' => $this->config->get('ldap', 'enabled', false) && !$permissions['is_admin'],
            'use_ldap_checked' => $user['use_ldap'] ? "checked" : "",
            'is_external_auth' => $isExternalAuth,
            'remote_user_use' => $this->config->get('remote_user', 'enabled', false) && !$permissions['is_admin'],
            'use_remote_user_checked' => ($user['auth_type'] ?? '') === AuthMethod::REMOTE_USER->value ? 'checked' : '',
            'is_identity_readonly' => self::isIdpManaged($user['auth_type'] ?? 'sql', match (AuthMethod::fromDb($user['auth_type'] ?? null)) {
                AuthMethod::LDAP => $this->isLdapSyncEnabled(),
                AuthMethod::REMOTE_USER => $this->isRemoteUserSyncEnabled(),
                default => false,
            }),
            'restricted_self_edit' => $this->isRestrictedSelfEdit($editId),
            'zone_limit' => $this->zoneLimitView($editId),
            'sign_in_method_locked' => $this->isRestrictedSelfEdit($editId) || !$this->mayChangeSignInMethod($editId),
            'password_policy' => $policyConfig,
            'user_groups' => $userGroups,
            'available_groups' => $availableGroupsArray,
            'perm_is_godlike' => $this->hasPermission(Permission::PERM_USER_IS_UEBERUSER),
            'can_manage_users' => $this->services()->permissionService()->canManageUsers((int)$this->getUserContextService()->getLoggedInUserId()),
            'show_user_access_templates' => $this->config->get('permissions', 'show_user_access_templates', true),
            'show_group_access_templates' => $this->config->get('permissions', 'show_group_access_templates', true),
        ]);
    }

    /**
     * The zone limit field, for superusers only; null hides it.
     *
     * @return array{value: ?int, owned: int, default: ?int, superuser: bool}|null
     */
    private function zoneLimitView(int $editId): ?array
    {
        $limits = $this->services()->zoneOwnershipLimit();
        if (!$limits->maySetLimits((int)$this->getCurrentUserId())) {
            return null;
        }

        $default = $this->config->get('dns', 'default_max_zones_per_user');

        return [
            'value' => $this->services()->userRepository()->findZoneLimit($editId),
            'owned' => $limits->userZoneCount($editId),
            'default' => is_numeric($default) ? (int)$default : null,
            'superuser' => $this->services()->permissionService()->isAdmin($editId),
        ];
    }

    private function getUserPermissions(int $editId): array
    {
        $isCurrentUser = $this->getUserContextService()->getLoggedInUserId() == $editId;

        return [
            'edit_templ_perm' => $this->hasPermission(Permission::PERM_USER_EDIT_TEMPL_PERM),
            'passwd_edit_others' => $this->hasPermission(Permission::PERM_USER_PASSWD_EDIT_OTHERS),
            'edit_own' => $this->hasPermission(Permission::PERM_USER_EDIT_OWN),
            'is_admin' => $this->hasPermission(Permission::PERM_USER_IS_UEBERUSER)
                && $isCurrentUser
        ];
    }

    private function handleAddToGroups(int $userId): void
    {
        // Only admins can manage group memberships
        if (!$this->hasPermission(Permission::PERM_USER_IS_UEBERUSER)) {
            $this->setMessage('edit_user', 'error', _('You do not have permission to manage group memberships.'));
            $this->showUserEditForm($userId, $this->policyService()->getPolicyConfig());
            return;
        }

        $groupIds = $this->httpRequest->getPostParam('add_to_groups', []);

        if (!is_array($groupIds) || empty($groupIds)) {
            $this->setMessage('edit_user', 'warning', _('Please select at least one group.'));
            $this->showUserEditForm($userId, $this->policyService()->getPolicyConfig());
            return;
        }

        // Convert to integers
        $groupIds = array_map('intval', $groupIds);

        $groupRepository = $this->services()->userGroupRepository();
        $memberRepository = $this->services()->userGroupMemberRepository();
        $membershipService = new GroupMembershipService($memberRepository, $groupRepository, $this->services()->lastSuperAdminGuard());

        // Get target user details for logging
        $targetUser = $this->getUserDetails($userId);
        $targetUsername = $targetUser['username'];

        $successCount = 0;
        $failedCount = 0;
        $successfulGroups = [];

        foreach ($groupIds as $groupId) {
            try {
                $membershipService->addUserToGroup($groupId, $userId);
                $successCount++;

                // Store both ID and name for accurate logging
                $group = $groupRepository->findById($groupId);
                if ($group) {
                    $successfulGroups[] = [
                        'id' => $groupId,
                        'name' => $group->getName()
                    ];
                }
            } catch (\Exception $e) {
                $failedCount++;
            }
        }

        if ($successCount > 0) {
            $message = sprintf(
                ngettext(
                    'User added to %d group successfully.',
                    'User added to %d groups successfully.',
                    $successCount
                ),
                $successCount
            );
            $this->setMessage('edit_user', 'success', $message);

            foreach ($successfulGroups as $groupInfo) {
                $this->auditService()->logGroupMembersAdd($groupInfo['id'], $groupInfo['name'], [(string)$targetUsername]);
            }
        }

        if ($failedCount > 0) {
            $message = sprintf(
                ngettext(
                    'Failed to add user to %d group (already a member or group not found).',
                    'Failed to add user to %d groups (already a member or groups not found).',
                    $failedCount
                ),
                $failedCount
            );
            $this->setMessage('edit_user', 'warning', $message);
        }

        // Redirect back to edit page to show updated memberships
        $this->redirect("/users/$userId/edit");
    }

    /**
     * A stamp of the stored values the edit form writes, so a save can tell it started from them.
     *
     * @param array<string, mixed> $user Row from getUserDetails()
     */
    public static function formState(array $user): string
    {
        $fields = ['username', 'fullname', 'email', 'descr', 'active', 'auth_type', 'use_ldap', 'tpl_id', 'max_zones'];
        $state = array_map(fn(string $field): string => (string)($user[$field] ?? ''), $fields);

        return hash('sha256', (string)json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * The edit form's stamp, which also covers the zone limit for callers whose form writes it.
     *
     * @param array<string, mixed> $user Row from getUserDetails()
     */
    private function editFormState(int $editId, array $user): string
    {
        if ($this->services()->zoneOwnershipLimit()->maySetLimits((int)$this->getCurrentUserId())) {
            $user += ['max_zones' => $this->services()->userRepository()->findZoneLimit($editId)];
        }

        return self::formState($user);
    }

    private function getUserDetails(int $editId): array
    {
        $users = $this->services()->userRepository()->getUserDetailList($this->config->get('ldap', 'enabled', false), null, $editId);

        if (empty($users)) {
            $this->showError(_('User does not exist.'));
        }

        return $users[0];
    }
}
