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

namespace Poweradmin\Tests\Unit\Domain\Service;

use Closure;
use DateTime;
use Poweradmin\Domain\Model\UserMfa;
use Poweradmin\Domain\Repository\UserMfaRepositoryInterface;

class InMemoryMfaRepository implements UserMfaRepositoryInterface
{
    /** @var array<string, mixed> */
    public array $row;
    public ?Closure $beforeClaim = null;

    public function __construct(string $secret, string $recoveryCode)
    {
        $this->row = [
            'id' => 1,
            'user_id' => 1,
            'enabled' => true,
            'secret' => $secret,
            'recovery_codes' => json_encode([$recoveryCode]),
            'type' => UserMfa::TYPE_APP,
            'verification_data' => null,
        ];
    }

    public function findByUserId(int $userId): ?UserMfa
    {
        return $this->findById(1);
    }

    public function findById(int $id): ?UserMfa
    {
        return new UserMfa(
            1,
            1,
            $this->row['enabled'],
            $this->row['secret'],
            $this->row['recovery_codes'],
            $this->row['type'],
            null,
            new DateTime(),
            null,
            $this->row['verification_data']
        );
    }

    public function save(UserMfa $userMfa): UserMfa
    {
        $this->row['secret'] = $userMfa->getSecret();
        $this->row['recovery_codes'] = $userMfa->getRecoveryCodes();
        $this->row['type'] = $userMfa->getType();
        $this->row['verification_data'] = $userMfa->getVerificationData();

        return $userMfa;
    }

    public function delete(UserMfa $userMfa): bool
    {
        return true;
    }

    public function reserveVerificationAttempt(int $userId, int $maxAttempts, int $lockSeconds): bool
    {
        return true;
    }

    public function clearVerificationFailures(int $userId): void
    {
        $data = json_decode((string) $this->row['verification_data'], true) ?: [];
        unset($data['failed_attempts'], $data['locked_until']);
        $this->row['verification_data'] = json_encode($data);
    }

    public function claimAppVerificationData(int $id, ?string $expected, string $new): bool
    {
        if ($this->beforeClaim !== null) {
            ($this->beforeClaim)();
        }

        if ($this->row['type'] !== UserMfa::TYPE_APP || $this->row['verification_data'] !== $expected) {
            return false;
        }

        $this->row['verification_data'] = $new;

        return true;
    }

    public function findAllEnabled(): array
    {
        return [];
    }
}
