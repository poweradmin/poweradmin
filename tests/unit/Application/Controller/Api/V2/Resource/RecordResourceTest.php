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

namespace Poweradmin\Tests\Unit\Application\Controller\Api\V2\Resource;

use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\Api\V2\Resource\RecordResource;
use Poweradmin\Domain\Utility\RecordIdHelper;

class RecordResourceTest extends TestCase
{
    /** @var array<string, mixed> */
    private const ROW = [
        'id' => '7',
        'domain_id' => 81,
        'name' => 'www.example.com',
        'type' => 'TXT',
        'content' => '"hello"',
        'ttl' => '300',
        'prio' => '5',
        'disabled' => 1,
        'auth' => 0,
    ];

    public function testAnItemCarriesTheRelativeNameWithTheZoneIdSecond(): void
    {
        $this->assertSame([
            'id' => 7,
            'zone_id' => 81,
            'name' => 'www',
            'type' => 'TXT',
            'content' => 'hello',
            'ttl' => 300,
            'priority' => 5,
            'disabled' => true,
            'auth' => false,
            'comment' => null,
        ], RecordResource::item(self::ROW, 81, 'example.com', RecordIdHelper::normalizeId(...)));
    }

    public function testAListItemKeepsTheFullyQualifiedNameAndHasNoZoneId(): void
    {
        $this->assertSame([
            'id' => 7,
            'name' => 'www.example.com',
            'type' => 'TXT',
            'content' => 'hello',
            'ttl' => 300,
            'priority' => 5,
            'disabled' => true,
            'auth' => false,
            'comment' => null,
        ], RecordResource::listItem(self::ROW, RecordIdHelper::normalizeId(...)));
    }

    public function testTheApexReadsAsAtAndMissingFlagsTakeTheirDefaults(): void
    {
        $item = RecordResource::item(
            ['id' => 3, 'name' => 'example.com', 'type' => 'A', 'content' => '192.0.2.1', 'ttl' => 60],
            81,
            'example.com',
            RecordIdHelper::normalizeId(...)
        );

        $this->assertSame('@', $item['name']);
        $this->assertSame(0, $item['priority']);
        $this->assertFalse($item['disabled']);
        $this->assertTrue($item['auth']);
    }

    public function testARowWithoutAnIdReportsNull(): void
    {
        $item = RecordResource::item(
            ['name' => 'www.example.com', 'type' => 'A', 'content' => '192.0.2.1', 'ttl' => 60],
            81,
            'example.com',
            RecordIdHelper::normalizeId(...)
        );

        $this->assertNull($item['id']);
    }

    public function testTheCommentIsReportedAsAStringOrNull(): void
    {
        $withComment = RecordResource::listItem(self::ROW + ['comment' => 'web server'], RecordIdHelper::normalizeId(...));
        $empty = RecordResource::listItem(['comment' => ''] + self::ROW, RecordIdHelper::normalizeId(...));

        $this->assertSame('web server', $withComment['comment']);
        $this->assertNull($empty['comment']);
        $this->assertSame('web server', RecordResource::item(self::ROW + ['comment' => 'web server'], 81, 'example.com', RecordIdHelper::normalizeId(...))['comment']);
    }

    public function testTheIdFormatterDecidesTheIdType(): void
    {
        $item = RecordResource::listItem(['id' => 'pdns:abc', 'name' => 'a', 'type' => 'A', 'content' => '', 'ttl' => 1], fn($id) => 'x-' . $id);

        $this->assertSame('x-pdns:abc', $item['id']);
    }

    public function testAnRRSetMemberHasContentPriorityAndDisabledOnly(): void
    {
        $this->assertSame(
            ['content' => 'hello', 'priority' => 5, 'disabled' => true],
            RecordResource::rrsetMember(self::ROW)
        );
        $this->assertSame(
            ['content' => '', 'priority' => 0, 'disabled' => false],
            RecordResource::rrsetMember([])
        );
    }

    public function testOnlySingleStringTxtContentIsUnquoted(): void
    {
        $this->assertSame('hello', RecordResource::stripTxtQuotes(' "hello" ', 'TXT'));
        $this->assertSame('"part1" "part2"', RecordResource::stripTxtQuotes('"part1" "part2"', 'TXT'));
        $this->assertSame('"', RecordResource::stripTxtQuotes('"', 'TXT'));
        $this->assertSame('"quoted"', RecordResource::stripTxtQuotes('"quoted"', 'A'));
    }

    public function testTheTagIgnoresOrderIdsAndDriverTypesButCoversEveryMember(): void
    {
        $other = ['content' => '"second"'] + self::ROW;
        $tag = RecordResource::rrsetEtag(81, [self::ROW, $other]);
        $this->assertNotNull($tag);
        $this->assertSame($tag, RecordResource::rrsetEtag(81, [$other, ['id' => 999, 'ttl' => 300, 'disabled' => true] + self::ROW]));
        $this->assertNotSame($tag, RecordResource::rrsetEtag(82, [self::ROW, $other]));
        $this->assertNotSame($tag, RecordResource::rrsetEtag(81, [self::ROW]));
        foreach (['name' => 'x.example.com', 'type' => 'A', 'content' => 'changed', 'prio' => 7, 'ttl' => 60, 'disabled' => 0] as $key => $value) {
            $this->assertNotSame($tag, RecordResource::rrsetEtag(81, [self::ROW, [$key => $value] + $other]), $key);
        }
    }

    public function testIfMatchRequiresAnExistingSetAndAStrongMatch(): void
    {
        $this->assertNull(RecordResource::rrsetEtag(81, []));
        $this->assertFalse(RecordResource::matchesIfMatch('*', null));
        $this->assertTrue(RecordResource::matchesIfMatch('*', '"v1"'));
        $this->assertTrue(RecordResource::matchesIfMatch('W/"x,y", "v1"', '"v1"'));
        $this->assertTrue(RecordResource::matchesIfMatch('"v1-gzip"', '"v1"'));
        $this->assertTrue(RecordResource::matchesIfMatch('"v2-gzip", "v1-zstd"', '"v1"'));
        foreach (['', '"v2"', 'W/"v1"', 'v1', '"v1", junk', '*, "v1"', '"v2-gzip"', 'W/"v1-gzip"', '"v1-other"'] as $header) {
            $this->assertFalse(RecordResource::matchesIfMatch($header, '"v1"'), $header);
        }
    }
}
