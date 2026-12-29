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

namespace Poweradmin\Tests\Unit\Application\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Http\RefusalStatus;
use Poweradmin\Domain\Service\Auth\ApiKeyWriteResult;
use Poweradmin\Domain\Service\Dns\RecordWriteResult;
use Poweradmin\Domain\Service\Dns\SupermasterWriteResult;
use Poweradmin\Domain\Service\Dns\ZoneWriteResult;
use Poweradmin\Domain\Service\Template\ZoneTemplateWriteResult;
use Poweradmin\Domain\Service\User\UserManagementService;
use Poweradmin\Domain\Service\Validation\Refusal;
use Poweradmin\Domain\Service\Zone\ZoneChangeRequestResult;
use Poweradmin\Domain\Service\Zone\ZoneManagementService;
use Poweradmin\Domain\Service\Zone\ZoneOwnershipResolution;
use ReflectionClass;

/**
 * Pins the HTTP status every Domain refusal maps to. The factory rows call the
 * real result factories; the ERR_* rows record the statuses each service code
 * produces so the mapping table stays equivalent when the field changes shape.
 */
class RefusalStatusTest extends TestCase
{
    /** @return iterable<string, array{Refusal, int}> */
    public static function refusals(): iterable
    {
        yield 'INVALID_INPUT' => [Refusal::INVALID_INPUT, 400];
        yield 'FORBIDDEN' => [Refusal::FORBIDDEN, 403];
        yield 'NOT_FOUND' => [Refusal::NOT_FOUND, 404];
        yield 'CONFLICT' => [Refusal::CONFLICT, 409];
        yield 'PAYLOAD_TOO_LARGE' => [Refusal::PAYLOAD_TOO_LARGE, 413];
        yield 'BACKEND_FAILURE' => [Refusal::BACKEND_FAILURE, 500];
        yield 'BACKEND_REJECTED' => [Refusal::BACKEND_REJECTED, 422];
        yield 'BACKEND_UNREACHABLE' => [Refusal::BACKEND_UNREACHABLE, 502];
    }

    #[DataProvider('refusals')]
    public function testOfMapsEveryRefusal(Refusal $refusal, int $expectedStatus): void
    {
        $this->assertSame($expectedStatus, RefusalStatus::of($refusal));
    }

    public function testOfResultPrefersRefusalOverStatus(): void
    {
        $this->assertSame(403, RefusalStatus::ofResult(['refusal' => Refusal::FORBIDDEN, 'status' => 400]));
    }

    public function testOfResultFallsBackToStatus(): void
    {
        $this->assertSame(409, RefusalStatus::ofResult(['status' => 409]));
    }

    public function testOfResultFallsBackToDefaultStatus(): void
    {
        $this->assertSame(400, RefusalStatus::ofResult([]));
        $this->assertSame(422, RefusalStatus::ofResult([], 422));
    }

    /** @return iterable<string, array{callable(): object, int}> */
    public static function resultFactories(): iterable
    {
        yield 'ZoneWriteResult::failure default' => [fn(): ZoneWriteResult => ZoneWriteResult::failure('m'), 400];
        yield 'ZoneWriteResult::failure not found' => [fn(): ZoneWriteResult => ZoneWriteResult::failure('m', Refusal::NOT_FOUND), 404];
        yield 'ZoneWriteResult::forbidden' => [fn(): ZoneWriteResult => ZoneWriteResult::forbidden('m'), 403];
        yield 'ZoneWriteResult::backendFailure' => [fn(): ZoneWriteResult => ZoneWriteResult::backendFailure('m'), 500];

        yield 'RecordWriteResult::failure default' => [fn(): RecordWriteResult => RecordWriteResult::failure('m'), 400];
        yield 'RecordWriteResult::failure conflict' => [fn(): RecordWriteResult => RecordWriteResult::failure('m', Refusal::CONFLICT), 409];
        yield 'RecordWriteResult::forbidden' => [fn(): RecordWriteResult => RecordWriteResult::forbidden('m'), 403];
        yield 'RecordWriteResult::notFound' => [fn(): RecordWriteResult => RecordWriteResult::notFound('m'), 404];
        yield 'RecordWriteResult::backendFailure' => [fn(): RecordWriteResult => RecordWriteResult::backendFailure('m'), 500];

        yield 'SupermasterWriteResult::refused default' => [fn(): SupermasterWriteResult => SupermasterWriteResult::refused(SupermasterWriteResult::ERR_INVALID_IP, 'm'), 400];
        yield 'SupermasterWriteResult::refused exists' => [fn(): SupermasterWriteResult => SupermasterWriteResult::refused(SupermasterWriteResult::ERR_EXISTS, 'm', Refusal::CONFLICT), 409];
        yield 'SupermasterWriteResult::refused not found' => [fn(): SupermasterWriteResult => SupermasterWriteResult::refused(SupermasterWriteResult::ERR_NOT_FOUND, 'm', Refusal::NOT_FOUND), 404];
        yield 'SupermasterWriteResult::refused backend' => [fn(): SupermasterWriteResult => SupermasterWriteResult::refused(SupermasterWriteResult::ERR_BACKEND, 'm', Refusal::BACKEND_FAILURE), 500];

        yield 'ApiKeyWriteResult::refused forbidden' => [fn(): ApiKeyWriteResult => ApiKeyWriteResult::refused(ApiKeyWriteResult::ERR_FORBIDDEN, 'm', Refusal::FORBIDDEN), 403];
        yield 'ApiKeyWriteResult::refused limit' => [fn(): ApiKeyWriteResult => ApiKeyWriteResult::refused(ApiKeyWriteResult::ERR_LIMIT, 'm', Refusal::CONFLICT), 409];
        yield 'ApiKeyWriteResult::refused not found' => [fn(): ApiKeyWriteResult => ApiKeyWriteResult::refused(ApiKeyWriteResult::ERR_NOT_FOUND, 'm', Refusal::NOT_FOUND), 404];
        yield 'ApiKeyWriteResult::refused write' => [fn(): ApiKeyWriteResult => ApiKeyWriteResult::refused(ApiKeyWriteResult::ERR_WRITE, 'm', Refusal::BACKEND_FAILURE), 500];

        yield 'ZoneTemplateWriteResult::failure default' => [fn(): ZoneTemplateWriteResult => ZoneTemplateWriteResult::failure('m'), 400];
        yield 'ZoneTemplateWriteResult::failure not found' => [fn(): ZoneTemplateWriteResult => ZoneTemplateWriteResult::failure('m', Refusal::NOT_FOUND), 404];
        yield 'ZoneTemplateWriteResult::failure conflict' => [fn(): ZoneTemplateWriteResult => ZoneTemplateWriteResult::failure('m', Refusal::CONFLICT), 409];
        yield 'ZoneTemplateWriteResult::forbidden' => [fn(): ZoneTemplateWriteResult => ZoneTemplateWriteResult::forbidden('m'), 403];
        yield 'ZoneTemplateWriteResult::backendFailure' => [fn(): ZoneTemplateWriteResult => ZoneTemplateWriteResult::backendFailure('m'), 500];

        yield 'ZoneChangeRequestResult::failure default' => [fn(): ZoneChangeRequestResult => ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_NO_CHANGES, 'm'), 400];
        yield 'ZoneChangeRequestResult::failure not found' => [fn(): ZoneChangeRequestResult => ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_NOT_FOUND, 'm', Refusal::NOT_FOUND), 404];
        yield 'ZoneChangeRequestResult::failure decided' => [fn(): ZoneChangeRequestResult => ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_NOT_PENDING, 'm', Refusal::CONFLICT), 409];
        yield 'ZoneChangeRequestResult::failure read only' => [fn(): ZoneChangeRequestResult => ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_READ_ONLY_ZONE, 'm', Refusal::FORBIDDEN), 403];
        yield 'ZoneChangeRequestResult::failure too large' => [fn(): ZoneChangeRequestResult => ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_PAYLOAD_TOO_LARGE, 'm', Refusal::PAYLOAD_TOO_LARGE), 413];

        yield 'ZoneOwnershipResolution::error invalid' => [fn(): ZoneOwnershipResolution => ZoneOwnershipResolution::error('m', Refusal::INVALID_INPUT, ZoneOwnershipResolution::NO_OWNER), 400];
        yield 'ZoneOwnershipResolution::error forbidden' => [fn(): ZoneOwnershipResolution => ZoneOwnershipResolution::error('m', Refusal::FORBIDDEN, ZoneOwnershipResolution::OTHER_OWNER_FORBIDDEN), 403];
        yield 'ZoneOwnershipResolution::error unknown' => [fn(): ZoneOwnershipResolution => ZoneOwnershipResolution::error('m', Refusal::NOT_FOUND, ZoneOwnershipResolution::UNKNOWN_OWNER), 404];
    }

    #[DataProvider('resultFactories')]
    public function testResultFactoryStatus(callable $factory, int $expectedStatus): void
    {
        $result = $factory();

        $this->assertFalse($result->success ?? false);
        $this->assertInstanceOf(Refusal::class, $result->refusal);
        $this->assertSame($expectedStatus, RefusalStatus::of($result->refusal));
    }

    /**
     * Every ERR_* wire code of the array-returning services and the statuses its
     * branches produce today. Codes that relay a nested write carry the
     * statuses that write can produce.
     *
     * @return array<string, list<int>>
     */
    private static function userManagementStatuses(): array
    {
        return [
            'username_required' => [400],
            'invalid_ldap' => [400],
            'invalid_auth_method' => [400],
            'zone_limit' => [409],
            'password_required' => [400],
            'password_policy' => [400],
            'field_length' => [400],
            'username_exists' => [409],
            'username_claimed' => [409],
            'email_exists' => [409],
            'invalid_email' => [400],
            'no_template' => [400],
            'template_not_found' => [400],
            'not_found' => [404],
            'password_forbidden' => [400],
            'last_admin' => [409],
            'last_admin_demote' => [409],
            'transfer_target' => [400, 404],
            'zone_delete_forbidden' => [403],
            'zone_meta_forbidden' => [403],
            'zone_not_owned' => [400],
            'zone_write' => [400, 403, 404, 500],
            'write' => [500],
        ];
    }

    /** @return array<string, list<int>> */
    private static function zoneManagementStatuses(): array
    {
        return [
            'no_owner' => [400],
            'invalid_name' => [400],
            'exists' => [409],
            'overlap' => [409],
            'invalid_type' => [400],
            'master_required' => [400],
            'invalid_master' => [400],
            'invalid_soa_edit_api' => [400],
            'template_not_found' => [404],
            'template_ambiguous' => [409],
            'template_forbidden' => [403],
            'zone_write' => [400, 403, 404, 500],
            'not_found' => [404],
            'read_only' => [400],
            'zone_limit' => [409],
        ];
    }

    /** @return iterable<string, array{class-string, array<string, list<int>>}> */
    public static function serviceCodeTables(): iterable
    {
        yield 'UserManagementService' => [UserManagementService::class, self::userManagementStatuses()];
        yield 'ZoneManagementService' => [ZoneManagementService::class, self::zoneManagementStatuses()];
    }

    /**
     * @param class-string $service
     * @param array<string, list<int>> $table
     */
    #[DataProvider('serviceCodeTables')]
    public function testEveryServiceCodeIsTabulated(string $service, array $table): void
    {
        $codes = [];
        foreach ((new ReflectionClass($service))->getConstants() as $name => $value) {
            if (str_starts_with($name, 'ERR_')) {
                $codes[] = $value;
            }
        }

        // Invariant: the table lists exactly the codes the service declares
        $this->assertEqualsCanonicalizing($codes, array_keys($table));
        foreach ($table as $code => $statuses) {
            $this->assertNotEmpty($statuses, $code);
            foreach ($statuses as $status) {
                $this->assertContains($status, [400, 403, 404, 409, 500], $code);
            }
        }
    }
}
