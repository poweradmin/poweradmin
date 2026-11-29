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

namespace Poweradmin\Tests\Unit\Application\Presenter;

use PHPUnit\Framework\TestCase;

/**
 * The zone edit tables give Priority and TTL a fixed width, so on wide screens the
 * spare room goes to Content instead of to short numbers (#1903).
 */
class EditRecordColumnWidthTest extends TestCase
{
    private const TEMPLATE = __DIR__ . '/../../../../templates/default/edit.html';

    private string $source;

    protected function setUp(): void
    {
        $this->source = (string)file_get_contents(self::TEMPLATE);
    }

    public function testEveryPriorityAndTtlHeaderHasAFixedWidth(): void
    {
        // The add forms (top and bottom) and the record list each have one header per column.
        // min-width keeps the column from shrinking when other cells carry percentage widths.
        $priority = preg_match_all('/<th style="width: 6rem; min-width: 6rem;">\s*(?:<a [^>]*record_sort_by=prio[^>]*>\s*)?\{% trans %\}Priority\{% endtrans %\}/', $this->source);
        $ttl = preg_match_all('/<th style="width: 7rem; min-width: 7rem;">\s*(?:<a [^>]*record_sort_by=ttl[^>]*>\s*)?\{% trans %\}TTL\{% endtrans %\}/', $this->source);

        $this->assertSame(3, $priority);
        $this->assertSame(3, $ttl);
        $this->assertSame(0, preg_match_all('/<th>\s*(?:<a [^>]*>\s*)?\{% trans %\}(?:Priority|TTL)\{% endtrans %\}/', $this->source));
    }

    public function testPriorityAndTtlCellsDoNotUseAPercentageWidth(): void
    {
        // A col-sm-1 cell is a twelfth of the table, which overrides the header width on wide screens
        $this->assertSame(0, preg_match('/<td class="[^"]*\bcol-(?:sm|md|lg)-\d+[^"]*">\s*<input[^>]*(?:priorityField|priority_field_|ttl-input|\[ttl\]|\[prio\])/', $this->source));
        $this->assertSame(0, preg_match('/<td class="[^"]*\bcol-(?:sm|md|lg)-\d+[^"]*">\{\{ r\[\'ttl\'\] \}\}/', $this->source));
    }

    public function testEveryRecordTableScrollsInsteadOfOverflowing(): void
    {
        // Fixed Priority and TTL widths raise the tables' minimum width, so narrow screens scroll them
        $this->assertSame(3, preg_match_all('/<div class="table-responsive">\s*<table class="table table-striped table-hover table-sm add-record-form">/', $this->source));
    }
}
