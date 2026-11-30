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

namespace Poweradmin\Tests\Unit\Application\Controller\Api\V2;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\Api\V2\ZonesController;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Poweradmin\Domain\Service\DnsValidation\IPAddressValidator;
use Poweradmin\Application\Service\ControllerServiceFactory;
use Poweradmin\Application\Service\Zone\ZoneOwnershipFormResolver;
use Poweradmin\Application\Service\Web\AuditService;
use Poweradmin\Domain\Service\Zone\ShadowedRecords;
use Poweradmin\Domain\Service\Zone\ZoneCreateOwnershipResolver;
use Poweradmin\Domain\Service\Zone\ZoneOwnershipResolution;
use Poweradmin\Domain\Service\Zone\ZoneManagementService;
use Symfony\Component\HttpFoundation\JsonResponse;
use TestHelpers\FakeConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Poweradmin\Domain\Service\Validation\Refusal;

/**
 * Characterization of POST, PUT and DELETE on /api/v2/zones: the deliberate
 * 404-before-403 ordering, the split between metadata and description
 * permissions on an update, and the input refusals a create answers with.
 */
class ZonesControllerWriteTest extends V2ControllerTestCase
{

    private const USER_ID = 8;
    private const ZONE_ID = 71;

    private ApiPermissionService&MockObject $permissions;
    private ZoneRepositoryInterface&MockObject $zones;
    private DomainRepositoryInterface&MockObject $domains;
    private ZoneManagementService&MockObject $zoneManagement;
    private AuditService&MockObject $audit;
    private ApiKeyScope $scope;
    private int $zoneIdParameter = self::ZONE_ID;
    private ?FakeConfiguration $config = null;
    private bool $mayNameAccount = true;

    protected function setUp(): void
    {
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->zones = $this->createMock(ZoneRepositoryInterface::class);
        $this->domains = $this->createMock(DomainRepositoryInterface::class);
        $this->zoneManagement = $this->createMock(ZoneManagementService::class);
        $this->audit = $this->createMock(AuditService::class);
        $this->scope = ApiKeyScope::unrestricted();

        $this->domains->method('zoneIdExists')->willReturn(true);
        $this->permissions->method('canEditZoneMeta')->willReturn(true);
        $this->permissions->method('hasZoneContentEditPermission')->willReturn(true);
        $this->permissions->method('canCreateZone')->willReturn(true);
        $this->permissions->method('canDeleteZone')->willReturn(true);
        $this->permissions->method('zoneDeleteRequiresApproval')->willReturn(false);
    }

    public function testAZoneRestrictedKeyMayNotCreateZones(): void
    {
        $this->scope = new ApiKeyScope([1], null, false);
        $this->zoneManagement->expects($this->never())->method('createZone');

        $response = $this->invokeHandler('createZone', 'POST', ['name' => 'example.com']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(
            'Forbidden: this API key is restricted to specific zones and cannot create new zones',
            $this->messageOf($response)
        );
    }

    protected function stubServiceFactory(): ControllerServiceFactory
    {
        $resolver = $this->createMock(ZoneCreateOwnershipResolver::class);
        $resolver->method('resolve')->willReturn(ZoneOwnershipResolution::success(self::USER_ID, []));

        $factory = $this->createMock(ControllerServiceFactory::class);
        $factory->method('auditService')->willReturn($this->audit);
        $factory->method('userRepository')->willReturn($this->stubUsers());
        $factory->method('zoneCreateOwnershipResolver')->willReturn($resolver);
        $formResolver = $this->createMock(ZoneOwnershipFormResolver::class);
        $formResolver->method('mayNameAccount')->willReturnCallback(fn(): bool => $this->mayNameAccount);
        $factory->method('zoneOwnershipFormResolver')->willReturn($formResolver);

        return $factory;
    }

    public function testACreateThatHidesParentRecordsReportsThem(): void
    {
        $this->zoneManagement->method('createZone')->willReturn([
            'success' => true, 'zone_id' => 90, 'domain' => 'shop.example.com', 'type' => 'MASTER', 'dnssec' => null,
            'shadowed' => new ShadowedRecords(12, 'example.com', [
                ['name' => 'www.shop.example.com', 'type' => 'A'],
                ['name' => 'shop.example.com', 'type' => 'MX'],
            ]),
        ]);

        $response = $this->invokeHandler('createZone', 'POST', ['name' => 'shop.example.com']);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame([
            'zone_id' => 90,
            'shadowed_records' => [
                'parent_zone' => 'example.com',
                'records' => [
                    ['name' => 'www.shop.example.com', 'type' => 'A'],
                    ['name' => 'shop.example.com', 'type' => 'MX'],
                ],
            ],
        ], $this->decode($response)['data']);
    }

    public function testACreateThatHidesNothingHasNoShadowedRecordsField(): void
    {
        $this->zoneManagement->method('createZone')->willReturn([
            'success' => true, 'zone_id' => 91, 'domain' => 'other.test', 'type' => 'MASTER', 'dnssec' => null, 'shadowed' => null,
        ]);

        $response = $this->invokeHandler('createZone', 'POST', ['name' => 'other.test']);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(['zone_id' => 91], $this->decode($response)['data']);
    }

    public function testAScalarBodyOnCreateIs400(): void
    {
        $response = $this->invokeRaw('createZone', 'POST', '"example.com"');

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Invalid JSON in request body', $this->messageOf($response));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function malformedCreateFieldProvider(): array
    {
        return [
            'array name' => [['name' => ['example.com']]],
            'integer type' => [['name' => 'example.com', 'type' => 7]],
            'array description' => [['name' => 'example.com', 'description' => []]],
            'integer account' => [['name' => 'example.com', 'account' => 5]],
            'unparseable enable_dnssec' => [['name' => 'example.com', 'enable_dnssec' => 'yes please']],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('malformedCreateFieldProvider')]
    public function testAMalformedCreateFieldIs400(array $body): void
    {
        $response = $this->invokeHandler('createZone', 'POST', $body);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Invalid field types in request body', $this->messageOf($response));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function readOnlyCreateTypeProvider(): array
    {
        return ['secondary' => ['SLAVE'], 'consumer' => ['consumer']];
    }

    #[DataProvider('readOnlyCreateTypeProvider')]
    public function testSigningASecondaryOrConsumerZoneOnCreateIs400BeforeAnythingIsCreated(string $type): void
    {
        $this->permissions->method('canCreateZone')->willReturn(true);
        $this->zoneManagement->expects($this->never())->method('createZone');

        $response = $this->invokeHandler('createZone', 'POST', ['name' => 'example.com', 'type' => $type, 'masters' => '192.0.2.1', 'enable_dnssec' => true]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('DNSSEC for Secondary and Consumer zones is managed at the primary server', $this->messageOf($response));
    }

    public function testAnAccountWithOtherCharactersIs400BeforeAnythingIsCreated(): void
    {
        $this->zoneManagement->expects($this->never())->method('createZone');

        $response = $this->invokeHandler('createZone', 'POST', ['name' => 'example.com', 'account' => 'bad name;']);

        $this->assertSame(400, $response->getStatusCode());
    }

    public function testAnAccountTheCallerMayNotNameIs403BeforeAnythingIsCreated(): void
    {
        $this->mayNameAccount = false;
        $this->zoneManagement->expects($this->never())->method('createZone');

        $response = $this->invokeHandler('createZone', 'POST', ['name' => 'example.com', 'account' => 'someone-else']);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testANonNumericTemplateIs400(): void
    {
        $response = $this->invokeHandler('createZone', 'POST', ['name' => 'example.com', 'template' => 'corporate']);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Template must be a numeric ID', $this->messageOf($response));
    }

    public function testCreatingAZoneKindTheCallerMayNotCreateIs403(): void
    {
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->permissions->expects($this->once())->method('canCreateZone')->with(self::USER_ID, 'SLAVE')->willReturn(false);

        $response = $this->invokeHandler('createZone', 'POST', ['name' => 'example.com', 'type' => 'slave']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('You do not have permission to create zones of this type', $this->messageOf($response));
    }

    public function testANonPositiveZoneIdIsRefusedOnUpdate(): void
    {
        $this->zoneIdParameter = 0;
        $this->domains->expects($this->never())->method('zoneIdExists');

        $response = $this->invokeHandler('updateZone', 'PUT', ['description' => 'x']);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Valid zone ID is required', $this->messageOf($response));
    }

    public function testUpdatingAMissingZoneIs404BeforeAnyPermissionCheck(): void
    {
        // The deliberate 404-before-403 order: existence is confirmed first so the
        // answer matches getZone()'s.
        $this->domains = $this->createMock(DomainRepositoryInterface::class);
        $this->domains->method('zoneIdExists')->willReturn(false);
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->permissions->expects($this->never())->method('canEditZoneMeta');

        $response = $this->invokeHandler('updateZone', 'PUT', ['description' => 'x']);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('Zone not found', $this->messageOf($response));
    }

    public function testACallerWithNeitherEditPermissionIs403(): void
    {
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->permissions->method('canEditZoneMeta')->willReturn(false);
        $this->permissions->method('hasZoneContentEditPermission')->willReturn(false);
        $this->permissions->method('canViewZone')->willReturn(true);

        $response = $this->invokeHandler('updateZone', 'PUT', ['description' => 'x']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('You do not have permission to edit this zone', $this->messageOf($response));
    }

    public function testACallerWhoCannotViewTheZoneGetsTheMissingZoneAnswerOnUpdate(): void
    {
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->permissions->method('canEditZoneMeta')->willReturn(false);
        $this->permissions->method('hasZoneContentEditPermission')->willReturn(false);
        $this->permissions->method('canViewZone')->willReturn(false);

        $response = $this->invokeHandler('updateZone', 'PUT', ['description' => 'x']);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('Zone not found', $this->messageOf($response));
    }

    public function testAnUnknownZoneTypeIs400(): void
    {
        $response = $this->invokeHandler('updateZone', 'PUT', ['type' => 'PRODUCER']);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Invalid zone type. Must be one of: MASTER, SLAVE, NATIVE', $this->messageOf($response));
    }

    public function testAMalformedMasterListIs400(): void
    {
        $response = $this->invokeHandler('updateZone', 'PUT', ['master' => 'not-an-ip']);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringStartsWith('Invalid master servers format:', $this->messageOf($response));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function malformedUpdateFieldProvider(): array
    {
        return [
            'array type' => [['type' => ['MASTER']]],
            'integer master' => [['master' => 0]],
            'boolean master' => [['master' => false]],
            'integer name' => [['name' => 7]],
            'integer masters' => [['masters' => 5]],
            'masters array with a number' => [['masters' => ['192.0.2.1', 2]]],
            'masters array with a list' => [['masters' => [['192.0.2.1']]]],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('malformedUpdateFieldProvider')]
    public function testAMalformedUpdateFieldIs400(array $body): void
    {
        $this->zoneManagement->expects($this->never())->method('updateZone');

        $response = $this->invokeHandler('updateZone', 'PUT', $body);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Invalid field types in request body', $this->messageOf($response));
    }

    public function testABodyWithNoRecognisedFieldIs400(): void
    {
        $response = $this->invokeHandler('updateZone', 'PUT', ['nickname' => 'corp']);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('No valid fields provided for update', $this->messageOf($response));
    }

    public function testResendingTheStoredValuesLeavesNothingToUpdate(): void
    {
        // Clients resend the whole zone; values equal to the stored ones are dropped,
        // and once every field is dropped there is nothing left to write.
        $this->zones->method('getZoneById')->willReturn([
            'id' => self::ZONE_ID,
            'name' => 'example.com.',
            'type' => 'master',
            'master' => '192.0.2.1, 192.0.2.2',
        ]);
        $this->zoneManagement->expects($this->never())->method('updateZone');

        $response = $this->invokeHandler('updateZone', 'PUT', [
            'name' => 'example.com',
            'type' => 'MASTER',
            'master' => '192.0.2.1,192.0.2.2',
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Zone updated successfully', $this->messageOf($response));
    }

    public function testConvertingToSlaveWithoutAMasterIs400(): void
    {
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'MASTER']);

        $response = $this->invokeHandler('updateZone', 'PUT', ['type' => 'SLAVE']);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Master IP address is required for SLAVE zones', $this->messageOf($response));
    }

    /**
     * @return array<string, array{string|list<string>}>
     */
    public static function mastersInputProvider(): array
    {
        return [
            'array' => [['192.0.2.9', '192.0.2.10']],
            'comma-separated string' => ['192.0.2.9, 192.0.2.10'],
        ];
    }

    /**
     * @param string|list<string> $masters
     */
    #[DataProvider('mastersInputProvider')]
    public function testMastersUpdatesASlaveZonesMasters(string|array $masters): void
    {
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'SLAVE', 'master' => '192.0.2.1']);
        $this->zoneManagement->expects($this->once())->method('updateZone')
            ->with(self::ZONE_ID, ['master' => '192.0.2.9,192.0.2.10'])
            ->willReturn(['success' => true]);

        $response = $this->invokeHandler('updateZone', 'PUT', ['masters' => $masters]);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testConvertingToSlaveAcceptsMasters(): void
    {
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'MASTER']);
        $this->zoneManagement->expects($this->once())->method('updateZone')
            ->with(self::ZONE_ID, ['type' => 'SLAVE', 'master' => '192.0.2.9'])
            ->willReturn(['success' => true]);

        $response = $this->invokeHandler('updateZone', 'PUT', ['type' => 'SLAVE', 'masters' => ['192.0.2.9']]);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testMastersTakesPrecedenceOverMaster(): void
    {
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'SLAVE', 'master' => '192.0.2.1']);
        $this->zoneManagement->expects($this->once())->method('updateZone')
            ->with(self::ZONE_ID, ['master' => '192.0.2.9'])
            ->willReturn(['success' => true]);

        $response = $this->invokeHandler('updateZone', 'PUT', ['master' => '192.0.2.5', 'masters' => ['192.0.2.9']]);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testMalformedMastersAreValidatedLikeMaster(): void
    {
        $this->zoneManagement->expects($this->never())->method('updateZone');

        $response = $this->invokeHandler('updateZone', 'PUT', ['masters' => ['not-an-ip']]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringStartsWith('Invalid master servers format:', $this->messageOf($response));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function zeroMasterProvider(): array
    {
        return [
            'master' => [['master' => '0']],
            'masters' => [['masters' => ['0']]],
        ];
    }

    /**
     * empty("0") is true, so "0" used to skip validation and be written as the master.
     *
     * @param array<string, mixed> $body
     */
    #[DataProvider('zeroMasterProvider')]
    public function testAZeroMasterIsValidatedNotWritten(array $body): void
    {
        $this->zoneManagement->expects($this->never())->method('updateZone');

        $response = $this->invokeHandler('updateZone', 'PUT', $body);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringStartsWith('Invalid master servers format:', $this->messageOf($response));
    }

    public function testConvertingToSlaveWithTheStoredMasterIsAccepted(): void
    {
        // A MASTER zone can still carry a master from an earlier life as a SLAVE; it is
        // re-sent so the backend is told, since the stored one may be only a cache.
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'MASTER', 'master' => '192.0.2.9']);
        $this->zoneManagement->expects($this->once())->method('updateZone')
            ->with(self::ZONE_ID, ['type' => 'SLAVE', 'master' => '192.0.2.9'])
            ->willReturn(['success' => true]);

        $response = $this->invokeHandler('updateZone', 'PUT', ['type' => 'SLAVE', 'masters' => ['192.0.2.9']]);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testConvertingToSlaveWithAnEmptyMastersIs400(): void
    {
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'MASTER', 'master' => '192.0.2.9']);
        $this->zoneManagement->expects($this->never())->method('updateZone');

        $response = $this->invokeHandler('updateZone', 'PUT', ['type' => 'SLAVE', 'masters' => []]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Master IP address is required for SLAVE zones', $this->messageOf($response));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function blankMasterProvider(): array
    {
        return [
            'empty masters array' => [['masters' => []]],
            'empty master' => [['master' => '']],
            'whitespace master' => [['master' => '   ']],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('blankMasterProvider')]
    public function testAnExistingSlaveCannotBeLeftWithoutAMaster(array $body): void
    {
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'SLAVE', 'master' => '192.0.2.1']);
        $this->zoneManagement->expects($this->never())->method('updateZone');

        $response = $this->invokeHandler('updateZone', 'PUT', $body);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Master IP address is required for SLAVE zones', $this->messageOf($response));
    }

    public function testLeavingSlaveMayClearTheMaster(): void
    {
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'SLAVE', 'master' => '192.0.2.1']);
        $this->zoneManagement->expects($this->once())->method('updateZone')
            ->with(self::ZONE_ID, ['type' => 'MASTER', 'master' => ''])
            ->willReturn(['success' => true]);

        $response = $this->invokeHandler('updateZone', 'PUT', ['type' => 'MASTER', 'masters' => []]);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testATypeAndPrimariesChangeIsAudited(): void
    {
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'MASTER']);
        $this->zoneManagement->method('updateZone')->willReturn(['success' => true]);
        $this->audit->expects($this->once())->method('logApiZoneEdit')
            ->with(self::ZONE_ID, 'example.com', 'SLAVE', '192.0.2.9');

        $this->invokeHandler('updateZone', 'PUT', ['type' => 'SLAVE', 'masters' => ['192.0.2.9']]);
    }

    public function testAPrimariesOnlyChangeIsAuditedWithoutAType(): void
    {
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'SLAVE', 'master' => '192.0.2.1']);
        $this->zoneManagement->method('updateZone')->willReturn(['success' => true]);
        $this->audit->expects($this->once())->method('logApiZoneEdit')
            ->with(self::ZONE_ID, 'example.com', null, '192.0.2.9');

        $this->invokeHandler('updateZone', 'PUT', ['masters' => ['192.0.2.9']]);
    }

    public function testARefusedTypeChangeIsNotAudited(): void
    {
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'MASTER']);
        $this->zoneManagement->method('updateZone')->willReturn(['success' => false, 'message' => 'no', 'refusal' => Refusal::CONFLICT]);
        $this->audit->expects($this->never())->method('logApiZoneEdit');

        $this->invokeHandler('updateZone', 'PUT', ['type' => 'SLAVE', 'masters' => ['192.0.2.9']]);
    }

    public function testARenameAloneIsNotAudited(): void
    {
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'MASTER']);
        $this->zoneManagement->method('updateZone')->willReturn(['success' => true]);
        $this->audit->expects($this->never())->method('logApiZoneEdit');

        $this->invokeHandler('updateZone', 'PUT', ['name' => 'renamed.example.com']);
    }

    public function testMetadataChangesNeedTheMetadataPermissionNotJustContentEdit(): void
    {
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->permissions->method('canEditZoneMeta')->willReturn(false);
        $this->permissions->method('hasZoneContentEditPermission')->willReturn(true);
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'MASTER']);

        $response = $this->invokeHandler('updateZone', 'PUT', ['name' => 'renamed.example.com']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame("You do not have permission to edit this zone's settings", $this->messageOf($response));
    }

    public function testADescriptionChangeNeedsTheContentEditPermission(): void
    {
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->permissions->method('canEditZoneMeta')->willReturn(true);
        $this->permissions->method('hasZoneContentEditPermission')->willReturn(false);
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'MASTER']);
        $this->zones->expects($this->never())->method('updateZoneComment');

        $response = $this->invokeHandler('updateZone', 'PUT', ['description' => 'new text']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('You do not have permission to edit this zone', $this->messageOf($response));
    }

    #[DataProvider('readOnlyKinds')]
    public function testADescriptionOnAReadOnlyZoneIsRefusedBeforeAnyWrite(string $kind): void
    {
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => $kind]);
        $this->zones->method('getZoneComment')->willReturn('old');
        $this->zones->expects($this->never())->method('updateZoneComment');
        $this->zoneManagement->expects($this->never())->method('updateZone');

        $response = $this->invokeHandler('updateZone', 'PUT', ['description' => 'new', 'master' => '192.0.2.1']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('read-only', $this->messageOf($response));
    }

    /** @return array<string, array{string}> */
    public static function readOnlyKinds(): array
    {
        return ['slave' => ['SLAVE'], 'consumer' => ['CONSUMER']];
    }

    public function testADescriptionIsRefusedWhenTheZoneRequiresApproval(): void
    {
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->permissions->method('canEditZoneMeta')->willReturn(true);
        $this->permissions->method('hasZoneContentEditPermission')->willReturn(true);
        $this->permissions->method('getChangeApprovalMode')->willReturn('request');
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'MASTER']);
        $this->zones->method('getZoneComment')->willReturn('old');
        $this->zones->expects($this->never())->method('updateZoneComment');

        $response = $this->invokeHandler('updateZone', 'PUT', ['description' => 'new']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(ZonesController::CHANGE_REQUEST_REQUIRED, $this->messageOf($response));
    }

    public function testAZoneTypeOrPrimariesChangeIsRefusedWhenTheZoneRequiresApproval(): void
    {
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->permissions->method('canEditZoneMeta')->willReturn(true);
        $this->permissions->method('canCreateZone')->willReturn(true);
        $this->permissions->method('getChangeApprovalMode')->willReturn('request');
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'MASTER']);
        $this->zoneManagement->expects($this->never())->method('updateZone');

        $response = $this->invokeHandler('updateZone', 'PUT', ['type' => 'SLAVE', 'master' => '192.0.2.1']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(ZonesController::CHANGE_REQUEST_REQUIRED, $this->messageOf($response));
    }

    public function testResendingTheStoredValuesIsAcceptedWhenTheZoneRequiresApproval(): void
    {
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->permissions->method('canEditZoneMeta')->willReturn(true);
        $this->permissions->method('canCreateZone')->willReturn(true);
        $this->permissions->method('getChangeApprovalMode')->willReturn('request');
        $this->zones->method('getZoneById')->willReturn([
            'id' => self::ZONE_ID,
            'name' => 'example.com',
            'type' => 'SLAVE',
            'master' => '192.0.2.1',
        ]);
        $this->zoneManagement->expects($this->never())->method('updateZone');

        $response = $this->invokeHandler('updateZone', 'PUT', ['type' => 'SLAVE', 'master' => '192.0.2.1']);

        $this->assertSame(200, $response->getStatusCode());
    }

    #[DataProvider('equivalentMasterSpellings')]
    public function testADifferentSpellingOfTheStoredPrimariesIsNotAChange(string $stored, string $submitted): void
    {
        $this->zones->method('getZoneById')->willReturn([
            'id' => self::ZONE_ID,
            'name' => 'example.com',
            'type' => 'SLAVE',
            'master' => $stored,
        ]);
        $this->zoneManagement->expects($this->never())->method('updateZone');

        $response = $this->invokeHandler('updateZone', 'PUT', ['master' => $submitted]);

        $this->assertSame(200, $response->getStatusCode());
    }

    /** @return array<string, array{string, string}> */
    public static function equivalentMasterSpellings(): array
    {
        return [
            'upper case IPv6' => ['2001:db8::1', '2001:DB8::1'],
            'uncompressed IPv6' => ['2001:db8::1', '2001:0db8:0000:0000:0000:0000:0000:0001'],
            'default port' => ['192.0.2.1', '192.0.2.1:53'],
            'bracketed IPv6 default port' => ['2001:db8::1', '[2001:DB8::1]:53'],
        ];
    }

    public function testALeadingZeroIPv4SpellingIsStillAChange(): void
    {
        $this->zones->method('getZoneById')->willReturn([
            'id' => self::ZONE_ID,
            'name' => 'example.com',
            'type' => 'SLAVE',
            'master' => '192.0.2.01',
        ]);
        $this->zoneManagement->expects($this->once())->method('updateZone')->willReturn(['success' => true, 'message' => 'ok']);

        $this->invokeHandler('updateZone', 'PUT', ['master' => '192.0.2.1']);
    }

    public function testADifferentPortIsStillAChange(): void
    {
        $this->zones->method('getZoneById')->willReturn([
            'id' => self::ZONE_ID,
            'name' => 'example.com',
            'type' => 'SLAVE',
            'master' => '192.0.2.1',
        ]);
        $this->zoneManagement->expects($this->once())->method('updateZone')->willReturn(['success' => true, 'message' => 'ok']);

        $this->invokeHandler('updateZone', 'PUT', ['master' => '192.0.2.1:5300']);
    }

    public function testADescriptionIsRefusedWhenZoneCommentsAreDisabled(): void
    {
        $this->config = new FakeConfiguration(['interface' => ['show_zone_comments' => false]]);
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'MASTER']);
        $this->zones->method('getZoneComment')->willReturn('old');
        $this->zones->expects($this->never())->method('updateZoneComment');

        $response = $this->invokeHandler('updateZone', 'PUT', ['description' => 'new']);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testACreateWithADescriptionIsRefusedBeforeAnythingIsCreatedWhenZoneCommentsAreDisabled(): void
    {
        $this->config = new FakeConfiguration(['interface' => ['show_zone_comments' => false]]);
        $this->zoneManagement->expects($this->never())->method('createZone');
        $this->zones->expects($this->never())->method('updateZoneComment');

        $response = $this->invokeHandler('createZone', 'POST', ['name' => 'example.com', 'description' => 'text']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('Zone comments feature is disabled in configuration', $this->messageOf($response));
    }

    public function testResendingTheStoredDescriptionOnAReadOnlyZoneIsAccepted(): void
    {
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'SLAVE']);
        $this->zones->method('getZoneComment')->willReturn('same');

        $response = $this->invokeHandler('updateZone', 'PUT', ['description' => 'same']);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testConvertingAZoneNeedsTheCreatePermissionForTheTargetKind(): void
    {
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->permissions->method('canEditZoneMeta')->willReturn(true);
        $this->permissions->method('hasZoneContentEditPermission')->willReturn(true);
        $this->permissions->expects($this->once())->method('canCreateZone')->with(self::USER_ID, 'NATIVE')->willReturn(false);
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'MASTER']);

        $response = $this->invokeHandler('updateZone', 'PUT', ['type' => 'NATIVE']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('You do not have permission to change this zone to that type', $this->messageOf($response));
    }

    public function testAFailedUpdateKeepsTheServiceStatusAndMessage(): void
    {
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'MASTER']);
        $this->zoneManagement->method('updateZone')->willReturn(['success' => false, 'message' => 'Zone already exists', 'refusal' => Refusal::CONFLICT]);

        $response = $this->invokeHandler('updateZone', 'PUT', ['name' => 'other.example.com']);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('Zone already exists', $this->messageOf($response));
    }

    public function testADescriptionOnlyUpdateWritesTheCommentAndEchoesTheZone(): void
    {
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'MASTER']);
        $this->zones->expects($this->once())->method('updateZoneComment')->with(self::ZONE_ID, 'the corporate zone');
        $this->zones->method('getZoneComment')->willReturn('the corporate zone');
        $this->zoneManagement->expects($this->never())->method('updateZone');

        $response = $this->invokeHandler('updateZone', 'PUT', ['description' => 'the corporate zone']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('the corporate zone', $this->decode($response)['data']['zone']['description']);
    }

    public function testTheUpdateResponseBodyIsTheDocumentedEnvelope(): void
    {
        $this->zones->method('getZoneById')->willReturn([
            'id' => (string)self::ZONE_ID,
            'name' => 'example.com',
            'type' => 'MASTER',
            'account' => '',
            'master' => '',
        ]);
        $this->zones->method('getZoneComment')->willReturn('');

        $response = $this->invokeHandler('updateZone', 'PUT', ['description' => '']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'success' => true,
            'data' => [
                'zone' => [
                    'id' => self::ZONE_ID,
                    'canonical_id' => self::ZONE_ID,
                    'name' => 'example.com',
                    'type' => 'MASTER',
                    'masters' => null,
                    'account' => null,
                    'description' => null,
                    'created_at' => null,
                ],
            ],
            'message' => 'Zone updated successfully',
        ], $this->decode($response));
    }

    public function testANonPositiveZoneIdIsRefusedOnDelete(): void
    {
        $this->zoneIdParameter = -1;
        $this->domains->expects($this->never())->method('zoneIdExists');

        $response = $this->invokeHandler('deleteZone', 'DELETE', null);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Valid zone ID is required', $this->messageOf($response));
    }

    public function testDeletingAMissingZoneIs404BeforeThePermissionCheck(): void
    {
        $this->domains = $this->createMock(DomainRepositoryInterface::class);
        $this->domains->method('zoneIdExists')->willReturn(false);
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->permissions->expects($this->never())->method('canDeleteZone');

        $response = $this->invokeHandler('deleteZone', 'DELETE', null);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('Zone not found', $this->messageOf($response));
    }

    public function testDeletingAZoneWithoutPermissionIs403(): void
    {
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->permissions->method('canDeleteZone')->willReturn(false);
        $this->permissions->method('canViewZone')->willReturn(true);

        $response = $this->invokeHandler('deleteZone', 'DELETE', null);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('You do not have permission to delete this zone', $this->messageOf($response));
    }

    public function testDeletingAZoneTheCallerCannotViewAnswersLikeAMissingOne(): void
    {
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->permissions->method('canDeleteZone')->willReturn(false);
        $this->permissions->method('canViewZone')->willReturn(false);

        $response = $this->invokeHandler('deleteZone', 'DELETE', null);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('Zone not found', $this->messageOf($response));
    }

    public function testADeleteNeedingApprovalIsPointedAtChangeRequests(): void
    {
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->permissions->method('canDeleteZone')->willReturn(true);
        $this->permissions->method('zoneDeleteRequiresApproval')->willReturn(true);
        $this->zoneManagement->expects($this->never())->method('deleteZone');

        $response = $this->invokeHandler('deleteZone', 'DELETE', null);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('Changes to this zone require approval; create a change request instead', $this->messageOf($response));
    }

    public function testASuccessfulZoneDeleteIs204WithAnEmptyBody(): void
    {
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com']);
        $this->zoneManagement->method('deleteZone')->willReturn(['success' => true]);

        $response = $this->invokeHandler('deleteZone', 'DELETE', null);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('', (string)$response->getContent());
    }

    public function testAFailedZoneDeleteKeepsTheServiceStatus(): void
    {
        $this->zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com']);
        $this->zoneManagement->method('deleteZone')->willReturn(['success' => false, 'message' => 'Zone is a catalog member', 'refusal' => Refusal::CONFLICT]);

        $response = $this->invokeHandler('deleteZone', 'DELETE', null);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('Zone is a catalog member', $this->messageOf($response));
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function invokeHandler(string $handler, string $method, ?array $body): JsonResponse
    {
        return $this->invokeRaw($handler, $method, $body === null ? '' : (string)json_encode($body));
    }

    private function invokeRaw(string $handler, string $method, string $rawBody): JsonResponse
    {
        $controller = $this->bareController(ZonesController::class);
        $this->injectBaseCollaborators($controller, $method);
        $this->inject($controller, 'request', Request::create(
            '/api/v2/zones',
            $method,
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            $rawBody
        ));

        $this->inject($controller, 'zoneRepository', $this->zones);
        $this->inject($controller, 'domainRepository', $this->domains);
        $this->inject($controller, 'zoneManagementService', $this->zoneManagement);
        $this->inject($controller, 'apiPermissionService', $this->permissions);
        $this->inject($controller, 'ipAddressValidator', new IPAddressValidator());
        $this->inject($controller, 'authenticatedUserId', self::USER_ID);
        $this->inject($controller, 'apiKeyScope', $this->scope);
        $this->inject($controller, 'pathParameters', ['id' => $this->zoneIdParameter]);
        if ($this->config !== null) {
            $this->inject($controller, 'config', $this->config);
        }

        return $this->callHandler($controller, $handler);
    }
}
