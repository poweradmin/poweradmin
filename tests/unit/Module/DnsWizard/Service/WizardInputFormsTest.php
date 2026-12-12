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

namespace Poweradmin\Tests\Unit\Module\DnsWizard\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Poweradmin\Module\DnsWizard\Service\DKIMWizard;
use Poweradmin\Module\DnsWizard\Service\DMARCWizard;
use Poweradmin\Module\DnsWizard\Service\SPFWizard;
use Poweradmin\Tests\Unit\Application\Controller\SeamConfiguration;

/**
 * Input forms the wizards must accept: underscore SPF includes, DMARC report address lists,
 * and an HTML pattern that stays valid under the browser's regex v flag.
 */
#[CoversClass(SPFWizard::class)]
#[CoversClass(DMARCWizard::class)]
#[CoversClass(DKIMWizard::class)]
class WizardInputFormsTest extends TestCase
{
    private SeamConfiguration $config;

    protected function setUp(): void
    {
        $this->config = new SeamConfiguration();
        $this->config->replace([]);
    }

    public function testSpfAcceptsUnderscoreIncludeLabels(): void
    {
        $result = (new SPFWizard($this->config))->validate(['includes' => "_spf.google.com\nspf.protection.outlook.com", 'all' => 'softfail']);

        $this->assertTrue($result['valid'], implode(', ', $result['errors']));
    }

    public function testSpfStillRejectsMalformedIncludes(): void
    {
        $result = (new SPFWizard($this->config))->validate(['includes' => 'bad domain!', 'all' => 'softfail']);

        $this->assertFalse($result['valid']);
    }

    public function testDmarcAcceptsAListWithAndWithoutMailtoAndEmitsMailtoOncePerItem(): void
    {
        $wizard = new DMARCWizard($this->config);
        $form = ['policy' => 'none', 'rua' => 'mailto:a@example.com, b@example.com', 'ruf' => 'c@example.com'];

        $this->assertTrue($wizard->validate($form)['valid']);
        $content = $wizard->generateRecord($form)['content'];
        $this->assertStringContainsString('rua=mailto:a@example.com,mailto:b@example.com', $content);
        $this->assertStringContainsString('ruf=mailto:c@example.com', $content);
        $this->assertStringNotContainsString('mailto:mailto:', $content);
    }

    public function testDmarcRejectsAnInvalidItemInTheList(): void
    {
        $result = (new DMARCWizard($this->config))->validate(['policy' => 'none', 'rua' => 'a@example.com, nope', 'ruf' => 'bad']);

        $this->assertFalse($result['valid']);
        $this->assertContains('Invalid aggregate report email address', $result['errors']);
        $this->assertContains('Invalid forensic report email address', $result['errors']);
    }

    public function testDkimSelectorPatternEscapesTheHyphenForTheVFlag(): void
    {
        $fields = [];
        foreach ((new DKIMWizard($this->config))->getFormSchema()['sections'] ?? [] as $section) {
            foreach ($section['fields'] ?? [] as $field) {
                $fields[$field['name']] = $field;
            }
        }

        $this->assertSame('[a-zA-Z0-9_\\-]+', $fields['selector']['pattern']);
    }
}
