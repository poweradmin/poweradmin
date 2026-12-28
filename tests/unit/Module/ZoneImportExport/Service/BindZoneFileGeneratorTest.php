<?php

namespace Poweradmin\Tests\Unit\Module\ZoneImportExport\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Module\ZoneImportExport\Service\BindZoneFileGenerator;
use Poweradmin\Module\ZoneImportExport\Service\BindZoneFileParser;

class BindZoneFileGeneratorTest extends TestCase
{
    private BindZoneFileGenerator $generator;

    protected function setUp(): void
    {
        $this->generator = new BindZoneFileGenerator();
    }

    public function testGenerateHeader(): void
    {
        $records = [
            ['name' => 'example.com', 'type' => 'SOA', 'content' => 'ns1.example.com admin.example.com 2024010101 3600 900 1209600 86400', 'ttl' => 86400, 'prio' => 0],
        ];

        $output = $this->generator->generate('example.com', $records);

        $this->assertStringContainsString(';; Zone: example.com.', $output);
        $this->assertStringContainsString(';; Exported:', $output);
        $this->assertStringContainsString('$ORIGIN example.com.', $output);
        $this->assertStringContainsString('$TTL 86400', $output);
    }

    public function testGenerateARecord(): void
    {
        $records = [
            ['name' => 'example.com', 'type' => 'SOA', 'content' => 'ns1.example.com admin.example.com 2024010101 3600 900 1209600 86400', 'ttl' => 86400, 'prio' => 0],
            ['name' => 'www.example.com', 'type' => 'A', 'content' => '192.0.2.1', 'ttl' => 3600, 'prio' => 0],
        ];

        $output = $this->generator->generate('example.com', $records);

        $this->assertStringContainsString('www.example.com. 3600 IN A 192.0.2.1', $output);
    }

    public function testGenerateMxRecord(): void
    {
        $records = [
            ['name' => 'example.com', 'type' => 'MX', 'content' => 'mail.example.com', 'ttl' => 3600, 'prio' => 10],
        ];

        $output = $this->generator->generate('example.com', $records);

        $this->assertStringContainsString('example.com. 3600 IN MX 10 mail.example.com.', $output);
    }

    public function testGenerateNsRecord(): void
    {
        $records = [
            ['name' => 'example.com', 'type' => 'NS', 'content' => 'ns1.example.com', 'ttl' => 86400, 'prio' => 0],
        ];

        $output = $this->generator->generate('example.com', $records);

        $this->assertStringContainsString('example.com. 86400 IN NS ns1.example.com.', $output);
    }

    public function testGenerateCnameRecord(): void
    {
        $records = [
            ['name' => 'www.example.com', 'type' => 'CNAME', 'content' => 'example.com', 'ttl' => 3600, 'prio' => 0],
        ];

        $output = $this->generator->generate('example.com', $records);

        $this->assertStringContainsString('www.example.com. 3600 IN CNAME example.com.', $output);
    }

    public function testGenerateSoaWithTrailingDots(): void
    {
        $records = [
            ['name' => 'example.com', 'type' => 'SOA', 'content' => 'ns1.example.com admin.example.com 2024010101 3600 900 1209600 86400', 'ttl' => 86400, 'prio' => 0],
        ];

        $output = $this->generator->generate('example.com', $records);

        $this->assertStringContainsString('ns1.example.com.', $output);
        $this->assertStringContainsString('admin.example.com.', $output);
    }

    public function testGenerateSrvRecord(): void
    {
        $records = [
            ['name' => '_sip._tcp.example.com', 'type' => 'SRV', 'content' => '60 5060 sip.example.com', 'ttl' => 3600, 'prio' => 10],
        ];

        $output = $this->generator->generate('example.com', $records);

        $this->assertStringContainsString('_sip._tcp.example.com. 3600 IN SRV 10 60 5060 sip.example.com.', $output);
    }

    public function testTargetsOfAliasSvcbHttpsAndRpGetATrailingDot(): void
    {
        $records = [
            ['name' => 'www.example.com', 'type' => 'ALIAS', 'content' => 'web.example.com', 'ttl' => 3600, 'prio' => 0],
            ['name' => 'example.com', 'type' => 'HTTPS', 'content' => '1 svc.example.com alpn=h2', 'ttl' => 3600, 'prio' => 0],
            ['name' => 'example.com', 'type' => 'HTTPS', 'content' => '1 . alpn=h3', 'ttl' => 3600, 'prio' => 0],
            ['name' => 'svc.example.com', 'type' => 'SVCB', 'content' => '0 example.net.', 'ttl' => 3600, 'prio' => 0],
            ['name' => 'example.com', 'type' => 'RP', 'content' => 'admin.example.com info.example.com', 'ttl' => 3600, 'prio' => 0],
            ['name' => 'host.example.com', 'type' => 'RP', 'content' => 'admin.example.com .', 'ttl' => 3600, 'prio' => 0],
        ];

        $output = $this->generator->generate('example.com', $records);

        $this->assertStringContainsString('www.example.com. 3600 IN ALIAS web.example.com.', $output);
        $this->assertStringContainsString('example.com. 3600 IN HTTPS 1 svc.example.com. alpn=h2', $output);
        $this->assertStringContainsString('example.com. 3600 IN HTTPS 1 . alpn=h3', $output);
        $this->assertStringContainsString('svc.example.com. 3600 IN SVCB 0 example.net.', $output);
        $this->assertStringContainsString('example.com. 3600 IN RP admin.example.com. info.example.com.', $output);
        $this->assertStringContainsString('host.example.com. 3600 IN RP admin.example.com. .', $output);
    }

    public function testAfsdbIsWrittenWithItsSubtypeAndATrailingDot(): void
    {
        $records = [
            ['name' => 'afs.example.com', 'type' => 'AFSDB', 'content' => '2 db1.example.com', 'ttl' => 3600, 'prio' => 0],
            ['name' => 'old.example.com', 'type' => 'AFSDB', 'content' => 'db2.example.com', 'ttl' => 3600, 'prio' => 2],
            ['name' => 'zero.example.com', 'type' => 'AFSDB', 'content' => 'db3.example.com', 'ttl' => 3600, 'prio' => 0],
        ];

        $output = $this->generator->generate('example.com', $records);

        $this->assertStringContainsString('afs.example.com. 3600 IN AFSDB 2 db1.example.com.', $output);
        $this->assertStringContainsString('old.example.com. 3600 IN AFSDB 2 db2.example.com.', $output);
        $this->assertStringContainsString('zero.example.com. 3600 IN AFSDB 1 db3.example.com.', $output);
    }

    public function testKxIsWrittenWithItsPreferenceAndATrailingDot(): void
    {
        $records = [
            ['name' => 'example.com', 'type' => 'KX', 'content' => '10 kx1.example.com', 'ttl' => 3600, 'prio' => 0],
            // A row saved before the preference moved into the content kept it in prio
            ['name' => 'old.example.com', 'type' => 'KX', 'content' => 'kx2.example.com', 'ttl' => 3600, 'prio' => 20],
        ];

        $output = $this->generator->generate('example.com', $records);

        $this->assertStringContainsString('example.com. 3600 IN KX 10 kx1.example.com.', $output);
        $this->assertStringContainsString('old.example.com. 3600 IN KX 20 kx2.example.com.', $output);
    }

    public function testGenerateRecordTypeGrouping(): void
    {
        $records = [
            ['name' => 'example.com', 'type' => 'SOA', 'content' => 'ns1.example.com admin.example.com 2024010101 3600 900 1209600 86400', 'ttl' => 86400, 'prio' => 0],
            ['name' => 'www.example.com', 'type' => 'A', 'content' => '192.0.2.1', 'ttl' => 3600, 'prio' => 0],
            ['name' => 'example.com', 'type' => 'NS', 'content' => 'ns1.example.com', 'ttl' => 86400, 'prio' => 0],
        ];

        $output = $this->generator->generate('example.com', $records);

        // SOA should come before NS which should come before A
        $soaPos = strpos($output, '; SOA Records');
        $nsPos = strpos($output, '; NS Records');
        $aPos = strpos($output, '; A Records');

        $this->assertLessThan($nsPos, $soaPos);
        $this->assertLessThan($aPos, $nsPos);
    }

    public function testGenerateTxtRecord(): void
    {
        $records = [
            ['name' => 'example.com', 'type' => 'TXT', 'content' => '"v=spf1 include:_spf.google.com ~all"', 'ttl' => 3600, 'prio' => 0],
        ];

        $output = $this->generator->generate('example.com', $records);

        $this->assertStringContainsString('TXT "v=spf1', $output);
    }

    public function testGenerateEmptyRecords(): void
    {
        $this->assertSame('', $this->generator->generate('example.com', []));
    }

    #[DataProvider('disabledFlagProvider')]
    public function testDisabledRecordsAreLeftOut(mixed $disabled, mixed $enabled): void
    {
        $records = [
            ['name' => 'on.example.com', 'type' => 'A', 'content' => '192.0.2.1', 'ttl' => 3600, 'prio' => 0, 'disabled' => $enabled],
            ['name' => 'off.example.com', 'type' => 'A', 'content' => '192.0.2.2', 'ttl' => 3600, 'prio' => 0, 'disabled' => $disabled],
        ];

        $output = $this->generator->generate('example.com', $records);

        $this->assertStringContainsString('on.example.com. 3600 IN A 192.0.2.1', $output);
        $this->assertStringNotContainsString('off.example.com', $output);
        $this->assertStringNotContainsString('192.0.2.2', $output);
    }

    public static function disabledFlagProvider(): array
    {
        return [
            'int' => [1, 0],
            'bool' => [true, false],
            'string 1' => ['1', '0'],
            'postgres t' => ['t', 'f'],
        ];
    }

    public function testAZoneWithOnlyDisabledRecordsExportsNothing(): void
    {
        $records = [
            ['name' => 'www.example.com', 'type' => 'A', 'content' => '192.0.2.1', 'ttl' => 3600, 'prio' => 0, 'disabled' => 1],
        ];

        $this->assertSame('', $this->generator->generate('example.com', $records));
    }

    #[DataProvider('contentWithQuotedSpaces')]
    public function testSpacesInsideQuotesSurviveAnExport(string $type, string $stored, string $exported): void
    {
        $output = $this->generator->generate('example.com', [['name' => 'x.example.com', 'type' => $type, 'content' => $stored, 'ttl' => 300, 'prio' => 0]]);

        $this->assertStringContainsString("x.example.com. 300 IN {$type} {$exported}\n", $output . "\n");

        $records = (new BindZoneFileParser())->parse($output)->getRecords();
        $this->assertCount(1, $records);
        $this->assertSame(rtrim($exported, '.'), rtrim($records[0]->content, '.'));
    }

    public static function contentWithQuotedSpaces(): array
    {
        return [
            'NAPTR, one space' => ['NAPTR', '100 10 "u" "E2U+sip" "!^.*$!sip:a b@example.com!" .', '100 10 "u" "E2U+sip" "!^.*$!sip:a b@example.com!" .'],
            'NAPTR, repeated spaces' => ['NAPTR', '100 10 "u" "E2U+sip" "!^.*$!sip:a  b@example.com!" .', '100 10 "u" "E2U+sip" "!^.*$!sip:a  b@example.com!" .'],
            'NAPTR, escaped quote before a space' => ['NAPTR', '100 10 "u" "E2U+sip" "!a\\" b!" .', '100 10 "u" "E2U+sip" "!a\\" b!" .'],
            'NAPTR, line break' => ['NAPTR', "100 10 \"u\" \"E2U+sip\" \"a\nb\" .", '100 10 "u" "E2U+sip" "a b" .'],
            'HTTPS, line break' => ['HTTPS', "1 . alpn=h2\r\nwww.example.com. 300 IN A 192.0.2.1", '1 . alpn=h2 www.example.com. 300 IN A 192.0.2.1'],
            'NAPTR, replacement without a dot' => ['NAPTR', '100 10 "s" "SIP+D2U" "" _sip._udp.example.com', '100 10 "s" "SIP+D2U" "" _sip._udp.example.com.'],
            'NAPTR, replacement with a dot' => ['NAPTR', '100 10 "s" "SIP+D2U" "" _sip._udp.example.com.', '100 10 "s" "SIP+D2U" "" _sip._udp.example.com.'],
            'SVCB' => ['SVCB', '1 svc.example.com. key65000="a  b"', '1 svc.example.com. key65000="a  b"'],
            'HTTPS' => ['HTTPS', '1 . alpn=h2 key65000="a  b"', '1 . alpn=h2 key65000="a  b"'],
        ];
    }

    public function testANaptrRecordWithoutAReplacementIsExportedAsStored(): void
    {
        $output = $this->generator->generate('example.com', [
            ['name' => 'x.example.com', 'type' => 'NAPTR', 'content' => '100 10 "u" "E2U+sip" "!^.*$!sip:a b@example.com!"', 'ttl' => 300, 'prio' => 0],
        ]);

        $this->assertStringContainsString('IN NAPTR 100 10 "u" "E2U+sip" "!^.*$!sip:a b@example.com!"' . "\n", $output . "\n");
    }
}
