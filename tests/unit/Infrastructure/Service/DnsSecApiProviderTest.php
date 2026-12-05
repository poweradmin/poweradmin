<?php

namespace Poweradmin\Tests\Unit\Infrastructure\Service;

use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Model\CryptoKey;
use Poweradmin\Domain\Model\Zone;
use Poweradmin\Domain\Utility\DnssecTransformer;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Infrastructure\Logger\LegacyLoggerInterface;
use Poweradmin\Infrastructure\Service\DnsSecApiProvider;

class DnsSecApiProviderTest extends TestCase
{
    private $mockApiClient;
    private $mockLogger;
    private $mockTransformer;
    private DnsSecApiProvider $provider;

    protected function setUp(): void
    {
        $this->mockApiClient = $this->createMock(PowerdnsApiClient::class);
        $this->mockLogger = $this->createMock(LegacyLoggerInterface::class);
        $this->mockTransformer = $this->createMock(DnssecTransformer::class);

        $this->provider = new DnsSecApiProvider(
            $this->mockApiClient,
            $this->mockLogger,
            $this->mockTransformer,
            '192.168.1.1',
            'testuser'
        );
    }

    /**
     * Test that keyExists works correctly with integer comparison
     * This tests the core functionality that should work after bug fixes
     */
    public function testKeyExistsWithIntegerComparison(): void
    {
        // Mock keys with integer IDs (proper scenario)
        $key1 = $this->createMockCryptoKey(5);
        $key2 = $this->createMockCryptoKey(6);
        $mockKeys = [$key1, $key2];

        $this->mockApiClient
            ->expects($this->once())
            ->method('getZoneKeys')
            ->willReturn($mockKeys);

        // Test with integer keyId
        $result = $this->provider->keyExists('example.com', 6);

        $this->assertTrue($result, 'keyExists should return true when key ID matches');
    }

    /**
     * Test that keyExists returns false when key doesn't exist
     */
    public function testKeyExistsReturnsFalseWhenKeyNotFound(): void
    {
        $key1 = $this->createMockCryptoKey(5);
        $mockKeys = [$key1];

        $this->mockApiClient
            ->expects($this->once())
            ->method('getZoneKeys')
            ->willReturn($mockKeys);

        $result = $this->provider->keyExists('example.com', 999);

        $this->assertFalse($result, 'keyExists should return false when key ID not found');
    }

    /**
     * Test that getZoneKey works correctly
     */
    public function testGetZoneKeyReturnsCorrectKey(): void
    {
        $targetKey = $this->createMockCryptoKey(6);
        $mockKeys = [
            $this->createMockCryptoKey(5),
            $targetKey
        ];

        $expectedTransformedKey = ['id' => 6, 'type' => 'ksk', 'active' => true];

        $this->mockApiClient
            ->expects($this->once())
            ->method('getZoneKeys')
            ->willReturn($mockKeys);

        $this->mockTransformer
            ->expects($this->once())
            ->method('transformKey')
            ->with($targetKey)
            ->willReturn($expectedTransformedKey);

        $result = $this->provider->getZoneKey('example.com', 6);

        $this->assertEquals($expectedTransformedKey, $result);
    }

    /**
     * Test that getZoneKey returns empty array when key not found
     */
    public function testGetZoneKeyReturnsEmptyArrayWhenKeyNotFound(): void
    {
        $mockKeys = [
            $this->createMockCryptoKey(5),
            $this->createMockCryptoKey(7)
        ];

        $this->mockApiClient
            ->expects($this->once())
            ->method('getZoneKeys')
            ->willReturn($mockKeys);

        $this->mockTransformer
            ->expects($this->never())
            ->method('transformKey');

        $result = $this->provider->getZoneKey('example.com', 6);

        $this->assertEquals([], $result);
    }

    /**
     * Test that keyExists works with multiple keys
     */
    public function testKeyExistsWithMultipleKeys(): void
    {
        $key1 = $this->createMockCryptoKey(5);
        $key2 = $this->createMockCryptoKey(6);
        $mockKeys = [$key1, $key2];

        $this->mockApiClient
            ->expects($this->exactly(2))
            ->method('getZoneKeys')
            ->willReturn($mockKeys);

        // Test finding first key
        $this->assertTrue($this->provider->keyExists('example.com', 5));

        // Test finding second key
        $this->assertTrue($this->provider->keyExists('example.com', 6));
    }


    public function testGetDsRecordsWithKeysWithoutDsRecords(): void
    {
        $zskKey = new CryptoKey(
            id: 1,
            type: 'zsk',
            size: 256,
            algorithm: 'ECDSAP256SHA256',
            isActive: true,
            dnskey: 'example-dnskey-string',
            ds: null
        );

        $this->mockApiClient
            ->expects($this->once())
            ->method('getZoneKeys')
            ->willReturn([$zskKey]);

        $result = $this->provider->getDsRecords('example.com');

        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    public function testGetDsRecordsWithKeysWithDsRecords(): void
    {
        $kskKey = new CryptoKey(
            id: 2,
            type: 'ksk',
            size: 256,
            algorithm: 'ECDSAP256SHA256',
            isActive: true,
            dnskey: 'example-dnskey-string',
            ds: ['12345 13 2 abcdef...', '12345 13 4 123456...']
        );

        $this->mockApiClient
            ->expects($this->once())
            ->method('getZoneKeys')
            ->willReturn([$kskKey]);

        $result = $this->provider->getDsRecords('example.com');

        $this->assertCount(2, $result);
        $this->assertStringContainsString('example.com. IN DS 12345', $result[0]);
        $this->assertStringContainsString('example.com. IN DS 12345', $result[1]);
    }

    public function testGetDsRecordsWithMixedKeyTypes(): void
    {
        $zskKey = new CryptoKey(
            id: 1,
            type: 'zsk',
            size: 256,
            algorithm: 'ECDSAP256SHA256',
            isActive: true,
            dnskey: 'zsk-dnskey-string',
            ds: null
        );

        $kskKey = new CryptoKey(
            id: 2,
            type: 'ksk',
            size: 256,
            algorithm: 'ECDSAP256SHA256',
            isActive: true,
            dnskey: 'ksk-dnskey-string',
            ds: ['67890 13 2 fedcba...']
        );

        $this->mockApiClient
            ->expects($this->once())
            ->method('getZoneKeys')
            ->willReturn([$zskKey, $kskKey]);

        $result = $this->provider->getDsRecords('example.com');

        $this->assertCount(1, $result);
        $this->assertStringContainsString('example.com. IN DS 67890', $result[0]);
    }

    public function testGetDnsKeyRecordsWithSingleKey(): void
    {
        $key = new CryptoKey(
            id: 1,
            type: 'ksk',
            size: 256,
            algorithm: 'ECDSAP256SHA256',
            isActive: true,
            dnskey: 'example-dnskey-data',
            ds: ['12345 13 2 abcdef...']
        );

        $this->mockApiClient
            ->expects($this->once())
            ->method('getZoneKeys')
            ->willReturn([$key]);

        $result = $this->provider->getDnsKeyRecords('example.com');

        $this->assertCount(1, $result);
        $this->assertEquals('example.com. IN DNSKEY example-dnskey-data', $result[0]);
    }

    public function testGetDnsKeyRecordsWithMultipleKeys(): void
    {
        $zskKey = new CryptoKey(
            id: 1,
            type: 'zsk',
            size: 256,
            algorithm: 'ECDSAP256SHA256',
            isActive: true,
            dnskey: 'zsk-dnskey-data',
            ds: null
        );

        $kskKey = new CryptoKey(
            id: 2,
            type: 'ksk',
            size: 256,
            algorithm: 'ECDSAP256SHA256',
            isActive: true,
            dnskey: 'ksk-dnskey-data',
            ds: ['67890 13 2 fedcba...']
        );

        $this->mockApiClient
            ->expects($this->once())
            ->method('getZoneKeys')
            ->willReturn([$zskKey, $kskKey]);

        $result = $this->provider->getDnsKeyRecords('example.com');

        $this->assertCount(2, $result);
        $this->assertEquals('example.com. IN DNSKEY zsk-dnskey-data', $result[0]);
        $this->assertEquals('example.com. IN DNSKEY ksk-dnskey-data', $result[1]);
    }

    public function testGetDnsKeyRecordsReturnsEmptyArrayWhenNoKeys(): void
    {
        $this->mockApiClient
            ->expects($this->once())
            ->method('getZoneKeys')
            ->willReturn([]);

        $result = $this->provider->getDnsKeyRecords('example.com');

        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    public function testIsZonePresignedReturnsTrueWhenMetadataIsOne(): void
    {
        $this->mockApiClient
            ->expects($this->once())
            ->method('getZoneMetadataKind')
            ->with($this->isInstanceOf(Zone::class), 'PRESIGNED')
            ->willReturn(['kind' => 'PRESIGNED', 'metadata' => ['1']]);

        $this->assertTrue($this->provider->isZonePresigned('example.com'));
    }

    public function testIsZonePresignedReturnsFalseWhenMetadataMissing(): void
    {
        $this->mockApiClient
            ->method('getZoneMetadataKind')
            ->willReturn(['kind' => 'PRESIGNED', 'metadata' => []]);

        $this->assertFalse($this->provider->isZonePresigned('example.com'));
    }

    public function testIsZonePresignedReturnsFalseOnApiError(): void
    {
        // getZoneMetadataKind returns [] when the API call fails
        $this->mockApiClient
            ->method('getZoneMetadataKind')
            ->willReturn([]);

        $this->assertFalse($this->provider->isZonePresigned('example.com'));
    }

    public function testIsZonePresignedReturnsFalseWhenMetadataNotOne(): void
    {
        $this->mockApiClient
            ->method('getZoneMetadataKind')
            ->willReturn(['kind' => 'PRESIGNED', 'metadata' => ['0']]);

        $this->assertFalse($this->provider->isZonePresigned('example.com'));
    }

    public function testGetEditedSerialReturnsServedSerial(): void
    {
        $this->mockApiClient
            ->expects($this->once())
            ->method('getZone')
            ->with('example.com.', false)
            ->willReturn(['name' => 'example.com.', 'dnssec' => true, 'serial' => 2024010101, 'edited_serial' => 2024010199]);

        $this->assertSame(2024010199, $this->provider->getEditedSerial('example.com'));
    }

    public function testGetEditedSerialReturnsNullForUnsignedZone(): void
    {
        // Unsigned zones serve the plain serial, so there is no signed serial to report
        $this->mockApiClient
            ->method('getZone')
            ->willReturn(['name' => 'example.com.', 'dnssec' => false, 'serial' => 2024010101, 'edited_serial' => 2024010101]);

        $this->assertNull($this->provider->getEditedSerial('example.com'));
    }

    public function testGetEditedSerialReturnsNullWhenZoneUnavailable(): void
    {
        // getZone returns null on API failure or unknown zone
        $this->mockApiClient
            ->method('getZone')
            ->willReturn(null);

        $this->assertNull($this->provider->getEditedSerial('example.com'));
    }

    public function testGetEditedSerialReturnsNullWhenFieldMissing(): void
    {
        // PowerDNS versions before 4.2 do not expose edited_serial
        $this->mockApiClient
            ->method('getZone')
            ->willReturn(['name' => 'example.com.', 'dnssec' => true, 'serial' => 2024010101]);

        $this->assertNull($this->provider->getEditedSerial('example.com'));
    }

    /**
     * Helper method to create mock CryptoKey with specific ID
     */
    private function createMockCryptoKey(int $id): CryptoKey
    {
        $mock = $this->createMock(CryptoKey::class);
        $mock->method('getId')->willReturn($id);
        return $mock;
    }

    public function testKeyListIsAvailableWhenPowerDnsAnswersEvenWithoutKeys(): void
    {
        $this->mockApiClient->method('fetchZoneKeys')->willReturn([]);

        $this->assertTrue($this->provider->isKeyListAvailable('example.com'));
    }

    public function testKeyListIsUnavailableWhenPowerDnsDoesNotAnswer(): void
    {
        $this->mockApiClient->method('fetchZoneKeys')->willReturn(null);

        $this->assertFalse($this->provider->isKeyListAvailable('example.com'));
    }

    /** @return array<string, array{0: list<array{name: string, value: string}>, 1: bool}> */
    public static function serverConfigProvider(): array
    {
        return [
            'gmysql with dnssec' => [[['name' => 'launch', 'value' => 'gmysql'], ['name' => 'gmysql-dnssec', 'value' => 'yes']], true],
            'gmysql without dnssec' => [[['name' => 'launch', 'value' => 'gmysql'], ['name' => 'gmysql-dnssec', 'value' => 'no']], false],
            'lmdb only' => [[['name' => 'launch', 'value' => 'lmdb']], true],
            'named lmdb instance next to gsqlite3' => [[['name' => 'launch', 'value' => 'gsqlite3,lmdb:second'], ['name' => 'gsqlite3-dnssec', 'value' => 'no']], true],
            'space separated launch list' => [[['name' => 'launch', 'value' => 'gmysql lmdb']], true],
            'backend name merely containing lmdb' => [[['name' => 'launch', 'value' => 'notlmdb']], false],
            'bind with a dnssec db' => [[['name' => 'launch', 'value' => 'bind'], ['name' => 'bind-dnssec-db', 'value' => '/var/lib/pdns/dnssec.db']], true],
            'bind without a dnssec db' => [[['name' => 'launch', 'value' => 'bind'], ['name' => 'bind-dnssec-db', 'value' => '']], false],
            'geoip with a key directory' => [[['name' => 'launch', 'value' => 'geoip'], ['name' => 'geoip-dnssec-keydir', 'value' => '/etc/pdns/keys']], true],
            'config not readable' => [[], false],
        ];
    }

    /** @param list<array{name: string, value: string}> $config */
    #[\PHPUnit\Framework\Attributes\DataProvider('serverConfigProvider')]
    public function testDnssecIsEnabledBySqlSwitchOrByTheLmdbBackend(array $config, bool $expected): void
    {
        $this->mockApiClient->method('getConfig')->willReturn($config);

        $this->assertSame($expected, $this->provider->isDnssecEnabled());
    }

    public function testIsZoneUnsignedIsTrueOnlyWhenPowerDnsAnsweredUnsigned(): void
    {
        $this->mockApiClient->method('fetchZoneSecured')->willReturnOnConsecutiveCalls(false, true, null);

        $this->assertTrue($this->provider->isZoneUnsigned('example.com'));
        $this->assertFalse($this->provider->isZoneUnsigned('example.com'), 'signed');
        $this->assertFalse($this->provider->isZoneUnsigned('example.com'), 'unknown state still rectifies');
    }
}
