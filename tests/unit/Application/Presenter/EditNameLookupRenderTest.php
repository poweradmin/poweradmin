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
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\Translation\Translator;
use Poweradmin\Infrastructure\Web\BadgeTwigExtension;
use Twig\Environment;
use Twig\Extra\Intl\IntlExtension;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\Source;

/**
 * The name lookup on the zone edit page, rendered from the block in edit.html with
 * strict_variables: a zone listed by name only shows a notice and a lookup form, never the filter.
 */
class EditNameLookupRenderTest extends TestCase
{
    private const TEMPLATES = __DIR__ . '/../../../../templates/default';

    private Environment $twig;

    protected function setUp(): void
    {
        $source = (string)file_get_contents(self::TEMPLATES . '/edit.html');
        $start = strpos($source, '{# lookup-block:start #}');
        $end = strpos($source, '{# lookup-block:end #}');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $block = substr($source, $start, $end - $start);

        $loader = new ChainLoader([
            new ArrayLoader(['lookup' => $block]),
            new FilesystemLoader(self::TEMPLATES),
        ]);
        $this->twig = new Environment($loader, ['strict_variables' => true]);
        $this->twig->addExtension(new TranslationExtension(new Translator('en')));
        $this->twig->addExtension(new BadgeTwigExtension());
        $this->twig->addExtension(new IntlExtension());
        $this->twig->addGlobal('base_url_prefix', '');
    }

    private function render(array $context): string
    {
        return $this->twig->render('lookup', $context + [
            'name_lookup_reason' => 'configured',
            'zone_id' => 42,
            'lookup_name' => '',
            'lookup_type' => '',
            'lookup_done' => false,
            'lookup_full_name' => '',
            'lookup_failed' => false,
            'record_types' => ['A', 'CNAME', 'TXT'],
            'records' => [],
        ]);
    }

    public function testTheWholeTemplateStillCompiles(): void
    {
        $source = (string)file_get_contents(self::TEMPLATES . '/edit.html');

        $this->twig->parse($this->twig->tokenize(new Source($source, 'edit.html')));
        $this->addToAssertionCount(1);
    }

    public function testAListedZoneRendersNothingOfTheLookup(): void
    {
        $this->assertSame('', trim($this->render(['name_lookup_reason' => ''])));
    }

    public function testAConfiguredLargeZoneShowsTheNoticeAndTheForm(): void
    {
        $html = $this->render([]);

        $this->assertStringContainsString('This zone is too large to list in full.', $html);
        $this->assertStringContainsString('looked up by name', $html);
        $this->assertStringNotContainsString('whatever the large zone settings say', $html);
        $this->assertStringContainsString('action="/zones/42/edit"', $html);
        $this->assertStringContainsString('name="lookup"', $html);
        $this->assertStringContainsString('name="lookup_type"', $html);
        $this->assertStringContainsString('<option value="CNAME" >', $html);
    }

    public function testAMarkedZoneSaysTheSettingDoesNotMatter(): void
    {
        $html = $this->render(['name_lookup_reason' => 'too_large']);

        $this->assertStringContainsString('too large to load through the PowerDNS API', $html);
        $this->assertStringContainsString('whatever the large zone settings say', $html);
    }

    public function testAFailedListingOffersTheLookupWithItsOwnNotice(): void
    {
        $html = $this->render(['name_lookup_reason' => 'failed']);

        $this->assertStringContainsString('could not be loaded from the PowerDNS API', $html);
        $this->assertStringContainsString('name="lookup"', $html);
    }

    public function testAMissShowsTheFullNameThatWasRead(): void
    {
        $html = $this->render(['lookup_name' => 'nope', 'lookup_done' => true, 'lookup_full_name' => 'nope.rpz.example']);

        $this->assertStringContainsString('No records found for this name: <code>nope.rpz.example</code>', $html);
        $this->assertStringContainsString('value="nope"', $html);
    }

    public function testAFailedLookupIsAnErrorNotAMiss(): void
    {
        $html = $this->render(['lookup_name' => 'x', 'lookup_done' => true, 'lookup_failed' => true, 'lookup_full_name' => 'x.rpz.example']);

        $this->assertStringContainsString('name-lookup-failed', $html);
        $this->assertStringNotContainsString('No records found', $html);
    }

    public function testAHitDoesNotShowTheMissNotice(): void
    {
        $html = $this->render(['lookup_name' => 'www', 'lookup_done' => true, 'lookup_full_name' => 'www.rpz.example', 'records' => [['id' => 1]], 'lookup_type' => 'A']);

        $this->assertStringNotContainsString('No records found', $html);
        $this->assertStringContainsString('<option value="A" selected>', $html);
    }

    public function testTheLookupIsEscaped(): void
    {
        $html = $this->render(['lookup_name' => '"><script>x</script>', 'lookup_done' => true, 'lookup_full_name' => '<b>x</b>']);

        $this->assertStringNotContainsString('<script>x', $html);
        $this->assertStringContainsString('<code>&lt;b&gt;x&lt;/b&gt;</code>', $html);
    }
}
