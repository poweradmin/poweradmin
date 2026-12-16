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

namespace Poweradmin\Application\Service;

use Poweradmin\Domain\Model\User;
use Poweradmin\Domain\Repository\UserRepository;
use Poweradmin\Domain\Service\UserContextService;

class PasswordChangeService
{
    private const ERROR_MESSAGES = [
        'user_not_found' => 'User not found',
        'ldap_user' => 'You can not change your password as LDAP user.',
        'invalid_password' => 'You did not enter the correct current password.',
        'password_changed' => 'Password has been changed, please login.',
    ];

    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly UserAuthenticationService $authService,
        private readonly UserContextService $userContextService,
        private readonly ?LoginAttemptService $loginAttempts = null,
        private readonly string $clientIp = '',
    ) {
    }

    /**
     * Proves the signed-in user knows their current password, counted like the change
     * itself; for account changes that must not ride on a borrowed session.
     *
     * @return array{0: bool, 1: string} success flag and, on failure, the message to show
     */
    public function confirmCurrentPassword(string $password): array
    {
        [$user, $error] = $this->reauthenticate($password);

        return $user === null ? [false, (string)$error] : [true, ''];
    }

    /**
     * Same proof as confirmCurrentPassword() for a named account instead of the session's,
     * for callers with no session (API keys).
     *
     * @return array{0: bool, 1: string} success flag and, on failure, the message to show
     */
    public function confirmPasswordOfUser(int $userId, string $password): array
    {
        $username = $this->userRepository->getUserById($userId)['username'] ?? null;
        $user = is_string($username) ? $this->userRepository->findByUsername($username) : null;
        if ($user === null || $user->getId() !== $userId) {
            return [false, _(self::ERROR_MESSAGES['user_not_found'])];
        }

        $error = $this->verifyAccount($user, $username, $password);

        return $error === null ? [true, ''] : [false, $error];
    }

    public function changePassword(string $oldPassword, string $newPassword): array
    {
        [$user, $error] = $this->reauthenticate($oldPassword);
        if ($user === null) {
            return [false, (string)$error];
        }

        $hashedPassword = $this->authService->hashPassword($newPassword);
        $updated = $this->userRepository->updatePassword($user->getId(), $hashedPassword);

        return $updated
            ? [true, _(self::ERROR_MESSAGES['password_changed'])]
            : [false, _('Failed to update password')];
    }

    /**
     * @return array{0: ?User, 1: ?string} the verified account, or null with the message to show
     */
    private function reauthenticate(string $password): array
    {
        // The signed-in account, not the login name: a session past the password but still
        // waiting for its second factor carries the name without a user id
        $userId = $this->userContextService->getLoggedInUserId();
        $username = $this->userContextService->getLoggedInUsername();
        $user = $userId !== null && $username !== null ? $this->userRepository->findByUsername($username) : null;

        if ($user === null || $user->getId() !== $userId) {
            return [null, _(self::ERROR_MESSAGES['user_not_found'])];
        }

        $error = $this->verifyAccount($user, $username, $password);

        return $error === null ? [$user, null] : [null, $error];
    }

    /**
     * @return ?string null when the password is right, else the message to show
     */
    private function verifyAccount(User $user, string $username, string $password): ?string
    {
        if ($user->isLdapUser()) {
            return _(self::ERROR_MESSAGES['ldap_user']);
        }

        // Counted with sign-in, so a borrowed session cannot guess the password unthrottled
        if ($this->loginAttempts?->isAccountLocked($username, $this->clientIp)) {
            return _(self::ERROR_MESSAGES['invalid_password']);
        }

        // Counted before the check so parallel guesses cannot all read an empty counter
        if ($this->loginAttempts !== null && !$this->loginAttempts->reserveAttempt($username, $this->clientIp)) {
            return _(self::ERROR_MESSAGES['invalid_password']);
        }

        if (!$this->authService->verifyPassword($password, $user->getPassword())) {
            return _(self::ERROR_MESSAGES['invalid_password']);
        }
        $this->loginAttempts?->confirmAttempt($username, $this->clientIp);

        return null;
    }
}
