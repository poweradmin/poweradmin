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

namespace Poweradmin\Tests\Unit\Application\Service;

use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\RecordCommentService;
use Poweradmin\Domain\Model\RecordComment;
use Poweradmin\Domain\Repository\RecordCommentRepositoryInterface;
use Poweradmin\Domain\Service\DnsBackendProvider;

class RecordCommentServiceCarryTest extends TestCase
{
    public function testAnEditThatKeepsNameAndTypeLooksNothingUp(): void
    {
        $repository = $this->createMock(RecordCommentRepositoryInterface::class);
        $repository->expects($this->never())->method($this->anything());

        $this->assertNull((new RecordCommentService($repository))->commentToCarry(7, 1, 'www.example.com', 'A', 'WWW.example.com', 'A'));
    }

    public function testATypeChangeCarriesTheComment(): void
    {
        $repository = $this->createMock(RecordCommentRepositoryInterface::class);
        $repository->method('find')->with(7, 'www.example.com', 'A')->willReturn($this->comment('A'));
        $repository->expects($this->once())->method('addForRecord')
            ->with(1, $this->callback(static fn(RecordComment $c): bool => $c->getName() === 'www.example.com' && $c->getType() === 'TXT' && $c->getComment() === 'web'))
            ->willReturn($this->comment('TXT'));
        $repository->expects($this->once())->method('deleteLegacyComment')->with(7, 'www.example.com', 'A')->willReturn(true);
        $service = new RecordCommentService($repository);

        $comment = $service->commentToCarry(7, 1, 'www.example.com', 'A', 'www.example.com', 'TXT');
        $this->assertSame('web', $comment);
        $service->carryCommentOnRename($this->provider(), 7, 1, 'www.example.com', 'A', 'www.example.com', 'TXT', $comment, 'admin');
    }

    public function testTheOldCommentStaysWhenTheCopyCouldNotBeStored(): void
    {
        $repository = $this->createMock(RecordCommentRepositoryInterface::class);
        $repository->method('addForRecord')->willReturn(null);
        $repository->expects($this->never())->method('deleteLegacyComment');

        (new RecordCommentService($repository))->carryCommentOnRename($this->provider(), 7, 1, 'www.example.com', 'A', 'new.example.com', 'A', 'web');
    }

    public function testALongUsernameIsCutToTheAccountColumn(): void
    {
        $repository = $this->createMock(RecordCommentRepositoryInterface::class);
        $repository->expects($this->once())->method('addForRecord')
            ->with(1, $this->callback(static fn(RecordComment $c): bool => $c->getAccount() === str_repeat('ž', 40)))
            ->willReturn($this->comment('A'));

        (new RecordCommentService($repository))->carryCommentOnRename($this->provider(), 7, 1, 'www.example.com', 'A', 'new.example.com', 'A', 'web', str_repeat('ž', 64));
    }

    private function provider(): DnsBackendProvider
    {
        $provider = $this->createMock(DnsBackendProvider::class);
        $provider->method('getRecordsByName')->willReturn([]);
        return $provider;
    }

    private function comment(string $type): RecordComment
    {
        return new RecordComment(1, 7, 'www.example.com', $type, 1, 'admin', 'web');
    }
}
