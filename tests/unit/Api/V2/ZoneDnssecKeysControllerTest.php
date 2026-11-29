<?php

namespace Poweradmin\Tests\Unit\Api\V2;

use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Model\CryptoKey;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Service\ApiPermissionService;
use Poweradmin\Domain\Service\DnssecProvider;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;

class ZoneDnssecKeysControllerTest extends TestCase
{
    public function testAddingAKeyNeedsViewAccessAsWellAsDnssecManagement(): void
    {
        $zones = $this->createMock(ZoneRepositoryInterface::class);
        $zones->method('zoneExists')->willReturn(true);
        $permissions = $this->createMock(ApiPermissionService::class);
        $permissions->method('canViewZone')->willReturn(false);
        $permissions->method('canManageDnssec')->willReturn(true);
        $api = $this->createMock(PowerdnsApiClient::class);
        $api->expects($this->never())->method($this->anything());

        $controller = new TestableZoneDnssecKeysController([], ['id' => 5]);
        $controller->setZoneRepository($zones);
        $controller->setApiPermissionService($permissions);
        $controller->setApiClient($api);
        $controller->setRequestBody('{"type":"csk","algorithm":"ecdsap256sha256"}');

        $response = $controller->callAddKey();

        $this->assertSame(403, $response->getStatusCode());
    }

    private const SECONDARY_MESSAGE = 'DNSSEC for Secondary and Consumer zones is managed at the primary server';

    private function secondaryZoneController(string $type, string $body, \PHPUnit\Framework\MockObject\MockObject $api): TestableZoneDnssecKeysController
    {
        $zones = $this->createMock(ZoneRepositoryInterface::class);
        $zones->method('zoneExists')->willReturn(true);
        $zones->method('getDomainNameById')->willReturn('example.com');
        $zones->method('getDomainType')->willReturn($type);
        $permissions = $this->createMock(ApiPermissionService::class);
        $permissions->method('canViewZone')->willReturn(true);
        $permissions->method('canManageDnssec')->willReturn(true);
        $provider = $this->createMock(DnssecProvider::class);
        $provider->method('isDnssecEnabled')->willReturn(true);
        $provider->method('isZonePresigned')->willReturn(false);

        $controller = new TestableZoneDnssecKeysController([], ['id' => 5, 'key_id' => 1]);
        $controller->setZoneRepository($zones);
        $controller->setApiPermissionService($permissions);
        $controller->setDnssecProvider($provider);
        $controller->setApiClient($api);
        $controller->setRequestBody($body);

        return $controller;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function readOnlyTypes(): array
    {
        return ['slave' => ['SLAVE'], 'consumer' => ['CONSUMER']];
    }

    /**
     * @dataProvider readOnlyTypes
     */
    public function testAddingAKeyToAReadOnlyZoneIsRefused(string $type): void
    {
        $api = $this->createMock(PowerdnsApiClient::class);
        $api->expects($this->never())->method('addZoneKey');
        $controller = $this->secondaryZoneController($type, '{"type":"csk","algorithm":"ecdsap256sha256"}', $api);

        $response = $controller->callAddKey();

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(self::SECONDARY_MESSAGE, json_decode($response->getContent(), true)['message']);
    }

    /**
     * @dataProvider readOnlyTypes
     */
    public function testActivatingAKeyOnAReadOnlyZoneIsRefused(string $type): void
    {
        $api = $this->createMock(PowerdnsApiClient::class);
        $api->expects($this->never())->method('activateZoneKey');
        $api->expects($this->never())->method('deactivateZoneKey');
        $controller = $this->secondaryZoneController($type, '{"active":true}', $api);

        $response = $controller->callUpdateKey();

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(self::SECONDARY_MESSAGE, json_decode($response->getContent(), true)['message']);
    }

    public function testDeletingAKeyOnAReadOnlyZoneIsNotRefused(): void
    {
        $key = new CryptoKey(1, 'ksk', 256, '13', true, '257 3 13 KSKKEY', []);
        $api = $this->createMock(PowerdnsApiClient::class);
        $api->method('fetchZoneKeys')->willReturn([$key]);
        $api->expects($this->once())->method('removeZoneKey')->willReturn(false);
        $controller = $this->secondaryZoneController('SLAVE', '', $api);

        $response = $controller->callDeleteKey();

        // Gets as far as asking PowerDNS to remove the key
        $this->assertSame(500, $response->getStatusCode());
    }

    public function testListingKeysOfAReadOnlyZoneStillWorks(): void
    {
        $key = new CryptoKey(1, 'ksk', 256, '13', true, '257 3 13 KSKKEY', []);
        $api = $this->createMock(PowerdnsApiClient::class);
        $api->method('fetchZoneKeys')->willReturn([$key]);
        $controller = $this->secondaryZoneController('SLAVE', '', $api);

        $response = $controller->callListKeys();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(1, json_decode($response->getContent(), true)['data']);
    }
}
