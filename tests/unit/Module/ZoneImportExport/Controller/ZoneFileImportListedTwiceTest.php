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

namespace Poweradmin\Tests\Unit\Module\ZoneImportExport\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Module\ZoneImportExport\Controller\ZoneFileImportController;
use ReflectionMethod;

final class ZoneFileImportListedTwiceTest extends TestCase
{
    /**
     * @param list<string|array{content: string, priority: int}> $written Bare content is written at priority 0
     */
    private static function listedTwice(string $type, string $content, array $written, bool $apiBackend, int $priority = 0): bool
    {
        $method = new ReflectionMethod(ZoneFileImportController::class, 'listedTwice');
        $written = array_map(static fn($w): array => is_array($w) ? $w : ['content' => $w, 'priority' => 0], $written);

        return $method->invoke(null, (object)['type' => $type, 'content' => $content, 'priority' => $priority], $written, $apiBackend);
    }

    public static function twins(): array
    {
        return [
            'SVCB target dotted and not' => ['SVCB', '1 svc.example.com alpn=h2', ['1 svc.example.com. alpn=h2']],
            'HTTPS target dotted and not' => ['HTTPS', '1 svc.example.com.', ['1 svc.example.com']],
            'SRV target dotted and not' => ['SRV', '5 5060 sip.example.com.', ['5 5060 sip.example.com']],
        ];
    }

    #[DataProvider('twins')]
    public function testTheApiBackendTreatsBothSpellingsAsOneRecord(string $type, string $content, array $written): void
    {
        $this->assertTrue(self::listedTwice($type, $content, $written, true));
    }

    #[DataProvider('twins')]
    public function testSqlModeStillWritesBothSpellings(string $type, string $content, array $written): void
    {
        $this->assertFalse(self::listedTwice($type, $content, $written, false));
    }

    public function testAnMxTargetAtAnotherPriorityIsAnotherRecordInEitherMode(): void
    {
        foreach ([true, false] as $apiBackend) {
            $this->assertFalse(self::listedTwice('MX', 'mx.example.com', [['content' => 'mx.example.com', 'priority' => 20]], $apiBackend, 10));
            $this->assertTrue(self::listedTwice('MX', 'mx.example.com', [['content' => 'mx.example.com', 'priority' => 10]], $apiBackend, 10));
        }
    }

    public function testDifferentTargetsAreNotTwinsOnTheApiBackend(): void
    {
        $this->assertFalse(self::listedTwice('SVCB', '1 a.example.com', ['1 b.example.com.'], true));
    }

    public function testAnEchValueQuotedAndNotIsOneRecordInEitherOrderAndMode(): void
    {
        foreach ([true, false] as $apiBackend) {
            $this->assertTrue(self::listedTwice('HTTPS', '1 . ech=AEX+', ['1 . ech="AEX+"'], $apiBackend));
            $this->assertTrue(self::listedTwice('HTTPS', '1 . ech="AEX+"', ['1 . ech=AEX+'], $apiBackend));
        }
    }
}
