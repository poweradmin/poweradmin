<?php

namespace Poweradmin\Tests\Unit\Domain\ValueObject;

use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\ValueObject\RecordIdentifier;

class RecordIdentifierTest extends TestCase
{
    public function testEncodeAndDecode(): void
    {
        $encoded = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);

        $decoded = RecordIdentifier::decode($encoded);

        $this->assertEquals('example.com', $decoded['zone_name']);
        $this->assertEquals('www.example.com', $decoded['name']);
        $this->assertEquals('A', $decoded['type']);
        $this->assertEquals('192.168.1.1', $decoded['content']);
        $this->assertEquals(0, $decoded['prio']);
    }

    public function testEncodeWithPriority(): void
    {
        $encoded = RecordIdentifier::encode('example.com', 'example.com', 'MX', 'mail.example.com', 10);

        $decoded = RecordIdentifier::decode($encoded);

        $this->assertEquals('MX', $decoded['type']);
        $this->assertEquals('mail.example.com', $decoded['content']);
        $this->assertEquals(10, $decoded['prio']);
    }

    public function testAnIdMadeWhileTheKxPreferenceSatInPrioMapsToTheIdReadBackNow(): void
    {
        $old = RecordIdentifier::encode('example.com', 'example.com', 'KX', 'kx.example.com', 20);

        $this->assertSame(RecordIdentifier::encode('example.com', 'example.com', 'KX', '20 kx.example.com', 0), RecordIdentifier::withPreferenceInContent($old));
        $this->assertNull(RecordIdentifier::withPreferenceInContent(RecordIdentifier::encode('example.com', 'example.com', 'KX', '20 kx.example.com', 0)));
        $this->assertNull(RecordIdentifier::withPreferenceInContent(RecordIdentifier::encode('example.com', 'example.com', 'MX', 'mail.example.com', 10)));
        $this->assertNull(RecordIdentifier::withPreferenceInContent('not-an-encoded-id-at-all'));
        // A preference 0 read back from PowerDNS stays 0, not the default for "not given"
        $zero = RecordIdentifier::encode('example.com', 'example.com', 'KX', 'kx.example.com', 0);
        $this->assertSame(RecordIdentifier::encode('example.com', 'example.com', 'KX', '0 kx.example.com', 0), RecordIdentifier::withPreferenceInContent($zero));
    }

    public function testIsEncodedWithInteger(): void
    {
        $this->assertFalse(RecordIdentifier::isEncoded(42));
    }

    public function testIsEncodedWithNumericString(): void
    {
        $this->assertFalse(RecordIdentifier::isEncoded('42'));
    }

    public function testIsEncodedWithEncodedString(): void
    {
        $encoded = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);

        $this->assertTrue(RecordIdentifier::isEncoded($encoded));
    }

    public function testEncodedStringIsUrlSafe(): void
    {
        $encoded = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);

        $this->assertMatchesRegularExpression(RecordIdentifier::ID_PATTERN, $encoded);
        $this->assertStringNotContainsString('+', $encoded);
        $this->assertStringNotContainsString('/', $encoded);
        $this->assertStringNotContainsString('=', $encoded);
    }

    /**
     * encode() strips the padding, so a padded variant is a second spelling of
     * the same record. The route pattern allows "=", so it has to be rejected here.
     */
    public function testIsEncodedRejectsPaddedVariants(): void
    {
        $encoded = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);

        $this->assertTrue(RecordIdentifier::isEncoded($encoded));
        $this->assertFalse(RecordIdentifier::isEncoded($encoded . '='));
        $this->assertFalse(RecordIdentifier::isEncoded($encoded . '=='));
    }

    public function testDecodeInvalidThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        RecordIdentifier::decode('not-valid-base64-json');
    }

    public function testRoundTripWithSpecialCharacters(): void
    {
        $encoded = RecordIdentifier::encode(
            'example.com',
            '_dmarc.example.com',
            'TXT',
            '"v=DMARC1; p=reject; rua=mailto:dmarc@example.com"',
            0
        );

        $decoded = RecordIdentifier::decode($encoded);

        $this->assertEquals('_dmarc.example.com', $decoded['name']);
        $this->assertEquals('"v=DMARC1; p=reject; rua=mailto:dmarc@example.com"', $decoded['content']);
    }
}
