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
use Poweradmin\Application\Presenter\PaginationPresenter;
use Poweradmin\Domain\Model\Pagination;

class PaginationPresenterTest extends TestCase
{
    private function presenter(int $totalItems, int $currentPage, ?int $rowsPerPage = null): PaginationPresenter
    {
        return new PaginationPresenter(new Pagination($totalItems, 10, $currentPage), '/zones/forward?start={PageNumber}', $rowsPerPage);
    }

    public function testSinglePageRendersNothing(): void
    {
        $this->assertSame('', $this->presenter(10, 1)->present());
        $this->assertSame('', $this->presenter(0, 1)->present());
    }

    public function testFirstPageOfShortListHasNoPreviousLinkAndNoEllipsis(): void
    {
        $expected =
            '<nav aria-label="Pagination"><ul class="pagination pagination-sm d-flex flex-wrap"><li class="page-item active"><a class="page-link" href="/zones/forward?start=1">1</a></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=2">2</a></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=3">3</a></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=2">Next</a></li>' .
            '</ul></nav>';

        $this->assertSame($expected, $this->presenter(25, 1)->present());
    }

    public function testMiddlePageShowsFirstAndLastWithEllipsesAroundTheWindow(): void
    {
        $expected =
            '<nav aria-label="Pagination"><ul class="pagination pagination-sm d-flex flex-wrap"><li class="page-item"><a class="page-link" href="/zones/forward?start=14">Previous</a></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=1">1</a></li>' .
            '<li class="page-item disabled"><span class="page-link">..</span></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=11">11</a></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=12">12</a></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=13">13</a></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=14">14</a></li>' .
            '<li class="page-item active"><a class="page-link" href="/zones/forward?start=15">15</a></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=16">16</a></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=17">17</a></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=18">18</a></li>' .
            '<li class="page-item disabled"><span class="page-link">..</span></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=30">30</a></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=16">Next</a></li>' .
            '</ul></nav>';

        $this->assertSame($expected, $this->presenter(300, 15)->present());
    }

    public function testLastPageHasNoNextLinkAndNoTrailingEllipsis(): void
    {
        $expected =
            '<nav aria-label="Pagination"><ul class="pagination pagination-sm d-flex flex-wrap"><li class="page-item"><a class="page-link" href="/zones/forward?start=29">Previous</a></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=1">1</a></li>' .
            '<li class="page-item disabled"><span class="page-link">..</span></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=26">26</a></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=27">27</a></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=28">28</a></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=29">29</a></li>' .
            '<li class="page-item active"><a class="page-link" href="/zones/forward?start=30">30</a></li>' .
            '</ul></nav>';

        $this->assertSame($expected, $this->presenter(300, 30)->present());
    }

    public function testEllipsisIsSkippedWhenTheWindowIsAdjacentToTheFirstOrLastPage(): void
    {
        // Page 6 of 10: window 2..9, so page 1 and page 10 are both adjacent to it
        $html = $this->presenter(100, 6)->present();

        $this->assertStringNotContainsString('<li class="page-item disabled"><span class="page-link">..</span></li>', $html);
        $this->assertStringContainsString('<li class="page-item"><a class="page-link" href="/zones/forward?start=1">1</a></li><li class="page-item"><a class="page-link" href="/zones/forward?start=2">2</a></li>', $html);
        $this->assertStringContainsString('<li class="page-item"><a class="page-link" href="/zones/forward?start=9">9</a></li><li class="page-item"><a class="page-link" href="/zones/forward?start=10">10</a></li>', $html);
    }

    public function testRowsPerPageIsAppendedToEveryUrl(): void
    {
        $html = $this->presenter(25, 2, 50)->present();

        $this->assertStringContainsString('href="/zones/forward?start=1&rows_per_page=50"', $html);
        $this->assertStringContainsString('href="/zones/forward?start=3&rows_per_page=50"', $html);
    }

    public function testRowsPerPageStartsTheQueryStringWhenThePatternHasNone(): void
    {
        $presenter = new PaginationPresenter(new Pagination(25, 10, 1), '/users/{PageNumber}', 20);

        $this->assertStringContainsString('href="/users/2?rows_per_page=20"', $presenter->present());
    }
}
