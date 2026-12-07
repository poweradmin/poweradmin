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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Presenter\PaginationPresenter;
use Poweradmin\Application\Presenter\ZoneStartingLettersPresenter;
use Poweradmin\Domain\Model\Pagination;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/** The Twig partials must render the exact markup that theme forks rely on. */
class PresenterPartialRenderTest extends TestCase
{
    private Environment $twig;

    protected function setUp(): void
    {
        $loader = new FilesystemLoader(dirname(__DIR__, 4) . '/templates/default');
        $this->twig = new Environment($loader, ['strict_variables' => true]);
        $this->twig->addExtension(new TranslationExtension(new Translator('en')));
    }

    private function pagination(int $totalItems, int $currentPage, string $pattern = '/users/{PageNumber}', ?int $rowsPerPage = null): PaginationPresenter
    {
        return new PaginationPresenter(new Pagination($totalItems, 10, $currentPage), $pattern, $rowsPerPage);
    }

    #[DataProvider('paginationPages')]
    public function testPaginationPartialRendersTheExpectedMarkup(int $total, int $page, string $expected): void
    {
        $rendered = $this->twig->render('_partials/pagination.html', ['items' => $this->pagination($total, $page)->items()]);

        $this->assertSame($expected, $rendered);
    }

    public static function paginationPages(): array
    {
        return [
        'first page of three' => [25, 1,
            '<nav aria-label="Pagination"><ul class="pagination pagination-sm d-flex flex-wrap"><li class="page-item active"><a class="page-link" href="/users/1">1</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/2">2</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/3">3</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/2">Next</a></li>' .
            '</ul></nav>'],
        'middle page' => [300, 15,
            '<nav aria-label="Pagination"><ul class="pagination pagination-sm d-flex flex-wrap"><li class="page-item"><a class="page-link" href="/users/14">Previous</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/1">1</a></li>' .
            '<li class="page-item disabled"><span class="page-link">..</span></li>' .
            '<li class="page-item"><a class="page-link" href="/users/11">11</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/12">12</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/13">13</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/14">14</a></li>' .
            '<li class="page-item active"><a class="page-link" href="/users/15">15</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/16">16</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/17">17</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/18">18</a></li>' .
            '<li class="page-item disabled"><span class="page-link">..</span></li>' .
            '<li class="page-item"><a class="page-link" href="/users/30">30</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/16">Next</a></li>' .
            '</ul></nav>'],
        'last page' => [300, 30,
            '<nav aria-label="Pagination"><ul class="pagination pagination-sm d-flex flex-wrap"><li class="page-item"><a class="page-link" href="/users/29">Previous</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/1">1</a></li>' .
            '<li class="page-item disabled"><span class="page-link">..</span></li>' .
            '<li class="page-item"><a class="page-link" href="/users/26">26</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/27">27</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/28">28</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/29">29</a></li>' .
            '<li class="page-item active"><a class="page-link" href="/users/30">30</a></li>' .
            '</ul></nav>'],
        'window adjacent to both ends' => [100, 6,
            '<nav aria-label="Pagination"><ul class="pagination pagination-sm d-flex flex-wrap"><li class="page-item"><a class="page-link" href="/users/5">Previous</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/1">1</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/2">2</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/3">3</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/4">4</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/5">5</a></li>' .
            '<li class="page-item active"><a class="page-link" href="/users/6">6</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/7">7</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/8">8</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/9">9</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/10">10</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/7">Next</a></li>' .
            '</ul></nav>'],
        'near the start' => [100, 2,
            '<nav aria-label="Pagination"><ul class="pagination pagination-sm d-flex flex-wrap"><li class="page-item"><a class="page-link" href="/users/1">Previous</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/1">1</a></li>' .
            '<li class="page-item active"><a class="page-link" href="/users/2">2</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/3">3</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/4">4</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/5">5</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/6">6</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/7">7</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/8">8</a></li>' .
            '<li class="page-item disabled"><span class="page-link">..</span></li>' .
            '<li class="page-item"><a class="page-link" href="/users/10">10</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/3">Next</a></li>' .
            '</ul></nav>'],
        'near the end' => [100, 9,
            '<nav aria-label="Pagination"><ul class="pagination pagination-sm d-flex flex-wrap"><li class="page-item"><a class="page-link" href="/users/8">Previous</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/1">1</a></li>' .
            '<li class="page-item disabled"><span class="page-link">..</span></li>' .
            '<li class="page-item"><a class="page-link" href="/users/5">5</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/6">6</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/7">7</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/8">8</a></li>' .
            '<li class="page-item active"><a class="page-link" href="/users/9">9</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/10">10</a></li>' .
            '<li class="page-item"><a class="page-link" href="/users/10">Next</a></li>' .
            '</ul></nav>'],
        ];
    }

    public function testPaginationPartialRendersNothingForASinglePage(): void
    {
        $this->assertSame('', $this->twig->render('_partials/pagination.html', ['items' => $this->pagination(10, 1)->items()]));
    }

    public function testPaginationPartialEscapesTheQuerySeparatorThatPresentLeavesRaw(): void
    {
        $presenter = $this->pagination(25, 2, '/zones/forward?start={PageNumber}', 50);
        $rendered = $this->twig->render('_partials/pagination.html', ['items' => $presenter->items()]);

        $this->assertStringContainsString('<li class="page-item"><a class="page-link" href="/zones/forward?start=1&amp;rows_per_page=50">Previous</a></li>', $rendered);
        $this->assertStringContainsString('<li class="page-item"><a class="page-link" href="/zones/forward?start=3&amp;rows_per_page=50">Next</a></li>', $rendered);
        $this->assertSame(
            '<nav aria-label="Pagination"><ul class="pagination pagination-sm d-flex flex-wrap">' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=1&amp;rows_per_page=50">Previous</a></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=1&amp;rows_per_page=50">1</a></li>' .
            '<li class="page-item active"><a class="page-link" href="/zones/forward?start=2&amp;rows_per_page=50">2</a></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=3&amp;rows_per_page=50">3</a></li>' .
            '<li class="page-item"><a class="page-link" href="/zones/forward?start=3&amp;rows_per_page=50">Next</a></li>' .
            '</ul></nav>',
            $rendered
        );
    }

    public function testPaginationPartialLinksThroughTheJsHandlerWhenAsked(): void
    {
        $presenter = $this->pagination(300, 15, '');
        $rendered = $this->twig->render('_partials/pagination.html', ['items' => $presenter->items(), 'js_handler' => 'do_search_with_zones_page']);

        $this->assertStringContainsString('<li class="page-item"><a class="page-link" href="javascript:do_search_with_zones_page(14)">Previous</a></li>', $rendered);
        $this->assertStringContainsString('<li class="page-item active"><a class="page-link" href="javascript:do_search_with_zones_page(15)">15</a></li>', $rendered);
        $this->assertStringContainsString('<li class="page-item disabled"><span class="page-link">..</span></li><li class="page-item"><a class="page-link" href="javascript:do_search_with_zones_page(30)">30</a></li>', $rendered);
        $this->assertStringNotContainsString('href=""', $rendered);
    }

    #[DataProvider('letterCases')]
    public function testLettersPartialRendersTheExpectedMarkup(array $chars, bool $digits, string $start, string $prefix, string $expectedFragment, string $expectedTail): void
    {
        $rendered = $this->twig->render('_partials/letters.html', ['items' => (new ZoneStartingLettersPresenter())->items($chars, $digits, $start, $prefix)]);

        $head = '<span class="text-secondary">Show zones beginning with</span><br><nav aria-label="Show zones beginning with"><ul class="pagination pagination-sm d-flex flex-wrap">';
        $this->assertStringStartsWith($head, $rendered);
        $this->assertStringContainsString($expectedFragment, $rendered);
        $this->assertStringEndsWith($expectedTail . '</ul></nav>', $rendered);
        $this->assertSame(28, substr_count($rendered, '<li '));
    }

    public static function letterCases(): array
    {
        $showAll = '<li class="page-item"><a class="page-link" href="/zones/forward?letter=all">Show all</a></li>';

        return [
            'digits and letters, a selected' => [
                ['1', 'a', 'c'], true, 'a', '',
                '<li class="page-item"><a class="page-link" href="/zones/forward?letter=1">0-9</a></li>' .
                '<li class="page-item active"><span class="page-link" tabindex="-1">a</span></li>' .
                '<li class="page-item disabled"><span class="page-link" tabindex="-1">b</span></li>' .
                '<li class="page-item"><a class="page-link" href="/zones/forward?letter=c">c</a></li>' .
                '<li class="page-item disabled"><span class="page-link" tabindex="-1">d</span></li>',
                $showAll,
            ],
            'show all selected with a prefix' => [
                ['a'], false, 'all', '/pa',
                '<li class="page-item disabled"><span class="page-link" tabindex="-1">0-9</span></li>' .
                '<li class="page-item"><a class="page-link" href="/pa/zones/forward?letter=a">a</a></li>' .
                '<li class="page-item disabled"><span class="page-link" tabindex="-1">b</span></li>',
                '<li class="page-item active"><span class="page-link" href="#">Show all</span></li>',
            ],
            'digit bucket selected' => [
                ['1'], true, '1', '',
                '<li class="page-item active"><span class="page-link" tabindex="-1">0-9</span></li><li class="page-item disabled"><span class="page-link" tabindex="-1">a</span></li>',
                $showAll,
            ],
            'non-ascii and markup characters are ignored' => [
                ['a', 'ä', '<'], false, 'ä', '',
                '<li class="page-item disabled"><span class="page-link" tabindex="-1">0-9</span></li>' .
                '<li class="page-item"><a class="page-link" href="/zones/forward?letter=a">a</a></li>' .
                '<li class="page-item disabled"><span class="page-link" tabindex="-1">b</span></li>',
                $showAll,
            ],
        ];
    }

    public function testLettersPartialEscapesTheQuerySeparatorThatPresentLeavesRaw(): void
    {
        $presenter = new ZoneStartingLettersPresenter();
        $rendered = $this->twig->render('_partials/letters.html', ['items' => $presenter->items(['b'], false, 'all', '', 25)]);

        $this->assertStringContainsString('<li class="page-item"><a class="page-link" href="/zones/forward?letter=b&amp;rows_per_page=25">b</a></li>', $rendered);
        $this->assertSame(1, substr_count($rendered, 'rows_per_page=25'), 'only the one real letter is a link');
        $this->assertSame(0, substr_count($rendered, 'rows_per_page=25&'));
    }
}
