<?php

namespace Poweradmin\Tests\Unit\Domain\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Service\BulkRecordParser;
use Poweradmin\Infrastructure\Utility\CsvFormulaEscaper;

class BulkRecordParserTest extends TestCase
{
    private BulkRecordParser $parser;
    private int $defaultTtl = 3600;

    protected function setUp(): void
    {
        $this->parser = new BulkRecordParser();
    }

    public function testParseARecord(): void
    {
        $result = $this->parser->parseLine('www,A,192.168.1.1', $this->defaultTtl);

        $this->assertIsArray($result);
        $this->assertSame('www', $result['name']);
        $this->assertSame('A', $result['type']);
        $this->assertSame('192.168.1.1', $result['content']);
        $this->assertSame(0, $result['prio']);
        $this->assertSame(3600, $result['ttl']);
        $this->assertSame('', $result['comment']);
    }

    public function testParseARecordWithAllFields(): void
    {
        $result = $this->parser->parseLine('www,A,192.168.1.1,0,300,web server', $this->defaultTtl);

        $this->assertIsArray($result);
        $this->assertSame('192.168.1.1', $result['content']);
        $this->assertSame(0, $result['prio']);
        $this->assertSame(300, $result['ttl']);
        $this->assertSame('web server', $result['comment']);
    }

    public function testParseMxRecord(): void
    {
        $result = $this->parser->parseLine('@,MX,mail.example.com.,10,3600', $this->defaultTtl);

        $this->assertIsArray($result);
        $this->assertSame('@', $result['name']);
        $this->assertSame('MX', $result['type']);
        $this->assertSame('mail.example.com.', $result['content']);
        $this->assertSame(10, $result['prio']);
        $this->assertSame(3600, $result['ttl']);
    }

    public function testParseSrvRecordCsvExportFormat(): void
    {
        $result = $this->parser->parseLine('_sip._tcp,SRV,"0 5060 sip.example.com.",0,3600', $this->defaultTtl);

        $this->assertIsArray($result);
        $this->assertSame('_sip._tcp', $result['name']);
        $this->assertSame('SRV', $result['type']);
        $this->assertSame('0 5060 sip.example.com.', $result['content']);
        $this->assertSame(0, $result['prio']);
        $this->assertSame(3600, $result['ttl']);
    }

    public function testParseSrvRecordCsvExportFormatWithComment(): void
    {
        $result = $this->parser->parseLine('_sip._tcp,SRV,"0 5060 sip.example.com.",0,3600,SIP service', $this->defaultTtl);

        $this->assertIsArray($result);
        $this->assertSame('0 5060 sip.example.com.', $result['content']);
        $this->assertSame(0, $result['prio']);
        $this->assertSame(3600, $result['ttl']);
        $this->assertSame('SIP service', $result['comment']);
    }

    public function testParseSrvRecordLegacyFormat(): void
    {
        $result = $this->parser->parseLine('_sip._tcp,SRV,sip.example.com.,0,5060,3600', $this->defaultTtl);

        $this->assertIsArray($result);
        $this->assertSame('_sip._tcp', $result['name']);
        $this->assertSame('SRV', $result['type']);
        $this->assertSame('0 5060 sip.example.com.', $result['content']);
        $this->assertSame(0, $result['prio']);
        $this->assertSame(3600, $result['ttl']);
    }

    public function testParseSrvRecordLegacyFormatWithComment(): void
    {
        $result = $this->parser->parseLine('_sip._tcp,SRV,sip.example.com.,0,5060,3600,SIP service', $this->defaultTtl);

        $this->assertIsArray($result);
        $this->assertSame('0 5060 sip.example.com.', $result['content']);
        $this->assertSame(3600, $result['ttl']);
        $this->assertSame('SIP service', $result['comment']);
    }

    public function testParseSrvRecordLegacyFormatDefaultTtl(): void
    {
        $result = $this->parser->parseLine('_sip._tcp,SRV,sip.example.com.,0,5060', $this->defaultTtl);

        $this->assertIsArray($result);
        $this->assertSame('0 5060 sip.example.com.', $result['content']);
        $this->assertSame(3600, $result['ttl']);
    }

    public function testParseSrvRecordCsvExportFormatDefaultTtl(): void
    {
        $result = $this->parser->parseLine('_sip._tcp,SRV,"0 5060 sip.example.com.",0', $this->defaultTtl);

        $this->assertIsArray($result);
        $this->assertSame('0 5060 sip.example.com.', $result['content']);
        $this->assertSame(3600, $result['ttl']);
    }

    public function testBothSrvFormatsProduceSameContent(): void
    {
        $csvFormat = $this->parser->parseLine('_sip._tcp,SRV,"0 5060 sip.example.com.",0,3600', $this->defaultTtl);
        $legacyFormat = $this->parser->parseLine('_sip._tcp,SRV,sip.example.com.,0,5060,3600', $this->defaultTtl);

        $this->assertIsArray($csvFormat);
        $this->assertIsArray($legacyFormat);
        $this->assertSame($csvFormat['content'], $legacyFormat['content']);
        $this->assertSame($csvFormat['ttl'], $legacyFormat['ttl']);
    }

    #[DataProvider('mistypedLegacySrvLines')]
    public function testLegacySrvLineWithAMistypedNumberIsRefused(string $line, string $field): void
    {
        $this->assertSame(
            "Invalid value for the $field field of the SRV record. Must be 0-65535.",
            $this->parser->parseLine($line, $this->defaultTtl)
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function mistypedLegacySrvLines(): array
    {
        return [
            'word as port' => ['_sip._tcp,SRV,sip.example.com.,5,abc,3600', 'port'],
            'empty port' => ['_sip._tcp,SRV,sip.example.com.,5,,3600', 'port'],
            'port with a trailing letter' => ['_sip._tcp,SRV,sip.example.com.,5,5060x,3600', 'port'],
            'fractional port' => ['_sip._tcp,SRV,sip.example.com.,5,5060.5,3600', 'port'],
            'negative port' => ['_sip._tcp,SRV,sip.example.com.,5,-1,3600', 'port'],
            'word as weight' => ['_sip._tcp,SRV,sip.example.com.,abc,5060,3600', 'weight'],
        ];
    }

    #[DataProvider('validLegacySrvLines')]
    public function testLegacySrvLineKeepsValidNumbers(string $line, string $content): void
    {
        $result = $this->parser->parseLine($line, $this->defaultTtl);

        $this->assertIsArray($result);
        $this->assertSame($content, $result['content']);
        $this->assertSame(3600, $result['ttl']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function validLegacySrvLines(): array
    {
        return [
            'service not available' => ['_sip._tcp,SRV,.,0,0,3600', '0 0 .'],
            'spaces around the numbers' => ['_sip._tcp, SRV, sip.example.com., 5 , 5060 , 3600', '5 5060 sip.example.com.'],
            'empty weight' => ['_sip._tcp,SRV,sip.example.com.,,5060,3600', '0 5060 sip.example.com.'],
        ];
    }

    #[DataProvider('mistypedPrioAndTtlLines')]
    public function testLineWithAMistypedPriorityOrTtlIsRefused(string $line, string $message): void
    {
        $this->assertSame($message, $this->parser->parseLine($line, $this->defaultTtl));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function mistypedPrioAndTtlLines(): array
    {
        $ttl = 'Invalid value for TTL field. It must be numeric.';
        $prio = 'Priority must be between 0 and 65535';

        return [
            'TTL with a unit' => ['www,A,192.0.2.1,0,1h', $ttl],
            'letter inside the TTL' => ['www,A,192.0.2.1,0,36o0', $ttl],
            'fractional TTL' => ['www,A,192.0.2.1,0,3600.5', $ttl],
            'letter in the priority' => ['@,MX,mail.example.com.,1O,3600', $prio],
            'SRV TTL with a unit' => ['_sip._tcp,SRV,"0 5060 sip.example.com.",0,1h', $ttl],
            'word as SRV priority' => ['_sip._tcp,SRV,"0 5060 sip.example.com.",x,3600', $prio],
            'legacy SRV TTL with a unit' => ['_sip._tcp,SRV,sip.example.com.,0,5060,1h', $ttl],
        ];
    }

    #[DataProvider('acceptedPrioAndTtlLines')]
    public function testPriorityAndTtlAreKeptOrDefaulted(string $line, int $prio, int $ttl): void
    {
        $result = $this->parser->parseLine($line, 7200);

        $this->assertIsArray($result);
        $this->assertSame([$prio, $ttl], [$result['prio'], $result['ttl']]);
    }

    /**
     * @return array<string, array{string, int, int}>
     */
    public static function acceptedPrioAndTtlLines(): array
    {
        return [
            'spaces around the numbers' => ['@,MX,mail.example.com., 10 , 300 ', 10, 300],
            'empty cells' => ['@,MX,mail.example.com.,,', 0, 7200],
            'blank cells' => ['@,MX,mail.example.com., , ', 0, 7200],
            'TTL of zero' => ['www,A,192.0.2.1,0,0', 0, 0],
            'negative numbers are left to the validators' => ['@,MX,mail.example.com.,-1,-5', -1, -5],
            'legacy SRV without a TTL value' => ['_sip._tcp,SRV,sip.example.com.,0,5060,', 0, 7200],
        ];
    }

    public function testInvalidSrvRecordTooFewFields(): void
    {
        $result = $this->parser->parseLine('_sip._tcp,SRV,sip.example.com.,0', $this->defaultTtl);

        $this->assertIsString($result);
    }

    public function testEmptyLineReturnsError(): void
    {
        $result = $this->parser->parseLine('', $this->defaultTtl);
        $this->assertIsString($result);
    }

    public function testTooFewFieldsReturnsError(): void
    {
        $result = $this->parser->parseLine('www,A', $this->defaultTtl);
        $this->assertIsString($result);
    }

    public function testTypeCaseInsensitive(): void
    {
        $result = $this->parser->parseLine('www,a,192.168.1.1', $this->defaultTtl);

        $this->assertIsArray($result);
        $this->assertSame('A', $result['type']);
    }

    public function testDefaultPriorityAndTtl(): void
    {
        $result = $this->parser->parseLine('www,A,192.168.1.1', 7200);

        $this->assertIsArray($result);
        $this->assertSame(0, $result['prio']);
        $this->assertSame(7200, $result['ttl']);
    }

    public function testParseDisabledFieldYes(): void
    {
        $result = $this->parser->parseLine('www,A,192.168.1.1,0,300,Yes', $this->defaultTtl);

        $this->assertIsArray($result);
        $this->assertSame(1, $result['disabled']);
        $this->assertSame('', $result['comment']);
    }

    public function testParseDisabledFieldNo(): void
    {
        $result = $this->parser->parseLine('www,A,192.168.1.1,0,300,No', $this->defaultTtl);

        $this->assertIsArray($result);
        $this->assertSame(0, $result['disabled']);
        $this->assertSame('', $result['comment']);
    }

    public function testParseDisabledFieldWithComment(): void
    {
        $result = $this->parser->parseLine('www,A,192.168.1.1,0,300,Yes,web server', $this->defaultTtl);

        $this->assertIsArray($result);
        $this->assertSame(1, $result['disabled']);
        $this->assertSame('web server', $result['comment']);
    }

    public function testParseWithoutDisabledField(): void
    {
        $result = $this->parser->parseLine('www,A,192.168.1.1,0,300,web server', $this->defaultTtl);

        $this->assertIsArray($result);
        $this->assertSame(0, $result['disabled']);
        $this->assertSame('web server', $result['comment']);
    }

    public function testParseSrvCsvExportWithDisabled(): void
    {
        $result = $this->parser->parseLine('_sip._tcp,SRV,"0 5060 sip.example.com.",0,3600,Yes', $this->defaultTtl);

        $this->assertIsArray($result);
        $this->assertSame(1, $result['disabled']);
        $this->assertSame('', $result['comment']);
    }

    public function testDefaultDisabledIsZero(): void
    {
        $result = $this->parser->parseLine('www,A,192.168.1.1', $this->defaultTtl);

        $this->assertIsArray($result);
        $this->assertSame(0, $result['disabled']);
    }

    public function testWhitespaceIsTrimmed(): void
    {
        $result = $this->parser->parseLine('  www , A , 192.168.1.1 ', $this->defaultTtl);

        $this->assertIsArray($result);
        $this->assertSame('www', $result['name']);
        $this->assertSame('A', $result['type']);
        $this->assertSame('192.168.1.1', $result['content']);
    }

    public function testANewlineInsideAQuotedCommentStaysInTheSameRow(): void
    {
        $text = "web,A,192.0.2.1,0,300,No,\"note\nwww,A,6.6.6.6\"\nmail,A,192.0.2.2";

        $rows = $this->parser->splitRows($text);

        $this->assertSame(["web,A,192.0.2.1,0,300,No,\"note\nwww,A,6.6.6.6\"", 'mail,A,192.0.2.2'], $rows);
        $parsed = $this->parser->parseLine($rows[0]);
        $this->assertIsArray($parsed);
        $this->assertSame("note\nwww,A,6.6.6.6", $parsed['comment']);
    }

    public function testUnquotedInputSplitsOnEveryNewline(): void
    {
        $this->assertSame(['a,A,1.1.1.1', '', 'b,A,2.2.2.2'], $this->parser->splitRows("a,A,1.1.1.1\n\nb,A,2.2.2.2"));
    }

    public function testAQuoteThatNeverClosesFallsBackToOneRowPerLine(): void
    {
        $rows = $this->parser->splitRows("a,A,1.1.1.1,0,300,No,\"oops\nb,A,2.2.2.2\nc,A,3.3.3.3");

        $this->assertSame(["a,A,1.1.1.1,0,300,No,\"oops", 'b,A,2.2.2.2', 'c,A,3.3.3.3'], $rows);
    }

    public function testAQuoteInsideAnUnquotedCellDoesNotOpenAQuotedCell(): void
    {
        $this->assertSame(['a,A,say"hi,0', 'b,A,2.2.2.2'], $this->parser->splitRows("a,A,say\"hi,0\nb,A,2.2.2.2"));
    }

    public function testADoubledQuoteInsideAQuotedCommentKeepsTheCellOpen(): void
    {
        $rows = $this->parser->splitRows("a,A,1.1.1.1,0,300,No,\"x \"\"q\"\" y\nz\"\nb,A,2.2.2.2");

        $this->assertSame(['a,A,1.1.1.1,0,300,No,"x ""q"" y' . "\n" . 'z"', 'b,A,2.2.2.2'], $rows);
    }

    public function testABackslashInsideAQuotedCellIsPlainData(): void
    {
        $text = "a,A,1.1.1.1,0,300,No,\"x\\\"\nb,A,2.2.2.2,0,300,No,\"\ny\"";

        $rows = $this->parser->splitRows($text);

        $this->assertSame(['a,A,1.1.1.1,0,300,No,"x\\"', "b,A,2.2.2.2,0,300,No,\"\ny\""], $rows);
        $parsed = $this->parser->parseLine($rows[0]);
        $this->assertIsArray($parsed);
        $this->assertSame('x\\', $parsed['comment']);
    }

    public function testABackslashPairBeforeTheClosingQuoteEndsTheCell(): void
    {
        $text = '"a\\\\",A,1.1.1.1' . "\n" . 'b,A,2.2.2.2,0,300,"c"' . "\n" . 'd,A,3.3.3.3';

        $this->assertCount(3, $this->parser->splitRows($text));
    }

    public function testAQuoteAfterACarriageReturnStillOpensAQuotedCell(): void
    {
        $rows = $this->parser->splitRows("a,A,1.1.1.1,0,300,\r\"x\ny\"\nb,A,2.2.2.2");

        $this->assertSame(["a,A,1.1.1.1,0,300,\r\"x\ny\"", 'b,A,2.2.2.2'], $rows);
    }

    public function testAMissingClosingQuoteDoesNotSwallowTheNextLine(): void
    {
        $rows = $this->parser->splitRows("@,TXT,\"v=spf1 -all\n_dmarc,TXT,\"v=DMARC1; p=reject\"");

        $this->assertSame(['@,TXT,"v=spf1 -all', '_dmarc,TXT,"v=DMARC1; p=reject"'], $rows);
    }

    public function testTxtWithEscapedQuotesRoundTripsThroughTheCsvExportFormat(): void
    {
        $content = '"say \\"hi\\""';
        $stream = fopen('php://memory', 'w+');
        fputcsv($stream, ['www.example.com', 'TXT', $content, 0, 3600], ',', '"', '');
        rewind($stream);
        $line = rtrim((string)stream_get_contents($stream), "\n");
        fclose($stream);

        $parsed = (new BulkRecordParser())->parseLine($line);

        $this->assertIsArray($parsed);
        $this->assertSame($content, $parsed['content']);
        $this->assertSame(3600, $parsed['ttl']);
    }

    public function testExportedFormulaLookingCellsParseBackUnchanged(): void
    {
        $row = ['www', 'A', '=spf', 0, 300, 'No', '- migrated'];
        $out = fopen('php://memory', 'w+');
        fputcsv($out, CsvFormulaEscaper::escapeRow($row), ',', '"', '');
        rewind($out);
        $line = stream_get_contents($out);
        fclose($out);

        $result = $this->parser->parseLine($line, $this->defaultTtl);

        $this->assertIsArray($result);
        $this->assertSame('=spf', $result['content']);
        $this->assertSame('- migrated', $result['comment']);
    }

    public function testLeadingQuoteBeforeAnOrdinaryCharacterIsKept(): void
    {
        $result = $this->parser->parseLine("www,A,'hello,0,300,No,it's", $this->defaultTtl);

        $this->assertIsArray($result);
        $this->assertSame("'hello", $result['content']);
    }

    public function testQuoteLedValuesBeforeAFormulaCharacterSurviveTheRoundTrip(): void
    {
        foreach (["'=x", "'- see ticket", "' -foo", "''=x", "'plain"] as $value) {
            $handle = fopen('php://memory', 'w+');
            fputcsv($handle, CsvFormulaEscaper::escapeRow(["www", "A", $value, 0, 300, "No", $value]), ',', '"', '');
            rewind($handle);
            $line = (string)stream_get_contents($handle);
            fclose($handle);

            $parsed = $this->parser->parseLine($line, $this->defaultTtl);

            $this->assertIsArray($parsed);
            $this->assertSame($value, $parsed['content'], $value);
            $this->assertSame($value, $parsed['comment'], $value);
        }
    }

    public function testTheTxtExamplesOnThePageAreQuotedForTheValidator(): void
    {
        $acme = $this->parser->parseLine('_acme,TXT,"verification=12345"');
        $spf = $this->parser->parseLine('@,TXT,"v=spf1 mx a ip4:192.168.0.0/24 ~all"');

        $this->assertIsArray($acme);
        $this->assertSame('"verification=12345"', $acme['content']);
        $this->assertIsArray($spf);
        $this->assertSame('"v=spf1 mx a ip4:192.168.0.0/24 ~all"', $spf['content']);
    }

    public function testAnUnquotedSpfTypeValueIsQuotedToo(): void
    {
        $parsed = $this->parser->parseLine('@,SPF,v=spf1 -all');

        $this->assertIsArray($parsed);
        $this->assertSame('"v=spf1 -all"', $parsed['content']);
    }

    public function testAnExportStyleTxtLineKeepsItsQuotes(): void
    {
        $parsed = $this->parser->parseLine('@,TXT,"""v=spf1 mx ~all""",0,3600');

        $this->assertIsArray($parsed);
        $this->assertSame('"v=spf1 mx ~all"', $parsed['content']);
        $this->assertSame(3600, $parsed['ttl']);
    }

    public function testATxtValueWithQuotesOrBackslashesIsLeftForTheValidator(): void
    {
        $parsed = $this->parser->parseLine('a,TXT,"say ""hi"" c:\\x"');

        $this->assertIsArray($parsed);
        $this->assertSame('say "hi" c:\\x', $parsed['content']);
    }

    public function testUnquotedMultiStringTxtIsNotWrappedIntoOneString(): void
    {
        $parsed = $this->parser->parseLine('x,TXT,"v=DKIM1; k=rsa; p=AAA" "BBB",0,3600');

        $this->assertIsArray($parsed);
        $this->assertSame('v=DKIM1; k=rsa; p=AAA "BBB"', $parsed['content']);
    }

    public function testATxtValueWithPresentationEscapesIsNotDoubled(): void
    {
        $parsed = $this->parser->parseLine('x,TXT,v=DKIM1\; k=rsa');

        $this->assertIsArray($parsed);
        $this->assertSame('v=DKIM1\; k=rsa', $parsed['content']);
    }

    public function testAMultiStringTxtValueIsKeptAsWritten(): void
    {
        $parsed = $this->parser->parseLine('a,TXT,"""a"" ""b"""');

        $this->assertIsArray($parsed);
        $this->assertSame('"a" "b"', $parsed['content']);
    }
}
