<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2027 Poweradmin Development Team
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

namespace Poweradmin\Domain\Service\Dns;

use Poweradmin\Domain\Port\TransactionInterface;
use Throwable;

/**
 * Keep the local DNS write and its event in one unit. Remote writes pass null,
 * and bulk operations retain ownership of their existing transaction.
 */
final class LocalChangeTransaction
{
    /**
     * @template T of bool|RecordWriteResult
     * @param callable(): T $write
     * @return T
     */
    public static function run(?TransactionInterface $transaction, callable $write): bool|RecordWriteResult
    {
        if ($transaction === null || $transaction->inTransaction()) {
            return $write();
        }

        $transaction->begin();
        try {
            $result = $write();
            if ($result instanceof RecordWriteResult ? $result->success : $result) {
                $transaction->commit();
            } else {
                $transaction->rollBack();
            }
            return $result;
        } catch (Throwable $e) {
            if ($transaction->inTransaction()) {
                $transaction->rollBack();
            }
            throw $e;
        }
    }
}
