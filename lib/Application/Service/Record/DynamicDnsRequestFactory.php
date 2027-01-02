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

namespace Poweradmin\Application\Service\Record;

use Closure;
use PDO;
use Poweradmin\Application\Http\ClientContext;
use Poweradmin\Domain\Repository\DynamicDnsRepositoryInterface;
use Poweradmin\Domain\Service\Zone\ChangeApprovalPolicy;
use Poweradmin\Domain\Service\DnsValidation\IPAddressValidator;
use Poweradmin\Domain\Service\Auth\DynamicDnsAuthenticationService;
use Poweradmin\Domain\Service\Dns\DynamicDnsUpdateService;
use Poweradmin\Domain\Service\Dns\DynamicDnsValidationService;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\ValueObject\DynamicDnsRequest;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Application\Service\Auth\DynamicDnsActor;
use Poweradmin\Domain\Port\RecordChangeWriterInterface;
use Poweradmin\Infrastructure\Logger\RecordChangeLogger;
use Poweradmin\Infrastructure\Repository\DbLoginAttemptRepository;
use Symfony\Component\HttpFoundation\Request;
use Poweradmin\Application\Service\Auth\LoginAttemptService;
use Poweradmin\Application\Service\Auth\UserAuthenticationService;
use Poweradmin\Application\Service\Web\AuditService;
use Poweradmin\Domain\Port\ZoneCacheFlusherInterface;
use Poweradmin\Domain\Service\Dns\PostWriteZoneRectifier;

/**
 * Builds the dyndns2 request value object and the update service that handles it.
 * Reading $_SERVER and the Symfony request lives here so the value object stays
 * a plain, dependency-free carrier of already-resolved values.
 */
class DynamicDnsRequestFactory
{
    /**
     * Wires the update service from the live database connection and configuration.
     */
    public static function createUpdateService(
        PDO $db,
        ConfigurationInterface $config,
        DynamicDnsRepositoryInterface $repository,
        PermissionService $permissions,
        AuditService $auditService,
        ?ZoneCacheFlusherInterface $zoneCacheFlusher = null,
        ?PostWriteZoneRectifier $zoneRectifier = null,
        ?RecordChangeWriterInterface $apiWriter = null
    ): DynamicDnsUpdateService {
        $client = ClientContext::fromServer($_SERVER, $config);

        return new DynamicDnsUpdateService(
            new DynamicDnsValidationService($config),
            new DynamicDnsAuthenticationService(
                $repository,
                UserAuthenticationService::fromConfig($config),
                new LoginAttemptService(new DbLoginAttemptRepository($db, $config), $config),
                $auditService
            ),
            $repository,
            $auditService,
            $client->ip,
            self::requiresApproval($config, $permissions),
            $zoneCacheFlusher,
            $zoneRectifier,
            // API v2 already has an authenticated actor. Legacy DynDNS authenticates the client later.
            static fn(int $userId, string $username): RecordChangeWriterInterface =>
                $apiWriter ?? new RecordChangeLogger($db, $config, new DynamicDnsActor($userId, $username))
        );
    }

    /**
     * Whether a DDNS user's changes to a zone would have to go through review.
     */
    private static function requiresApproval(ConfigurationInterface $config, PermissionService $permissions): Closure
    {
        return static fn(int $userId, int $zoneId): bool => ChangeApprovalPolicy::mode(
            (bool)$config->get('approval', 'enabled', false),
            (bool)$config->get('approval', 'require_review_for_all', false),
            $permissions->getEditPermissionLevelForZone($userId, $zoneId),
            $permissions->getChangeRequestPermissionLevelForZone($userId, $zoneId),
            $permissions->userOwnsZone($userId, $zoneId)
        ) === ChangeApprovalPolicy::MODE_REQUEST;
    }

    public static function fromHttpRequest(Request $request, ConfigurationInterface $config): DynamicDnsRequest
    {
        $username = $_SERVER['PHP_AUTH_USER'] ?? self::queryString($request, 'username') ?? '';
        $password = $_SERVER['PHP_AUTH_PW'] ?? self::queryString($request, 'password') ?? '';
        $hostname = self::queryString($request, 'hostname') ?? '';
        $ipv4 = self::queryString($request, 'myip') ?? self::queryString($request, 'ip') ?? '';
        $ipv6 = self::queryString($request, 'myip6') ?? self::queryString($request, 'ip6') ?? '';
        $dualstackUpdate = self::queryString($request, 'dualstack_update') === '1';
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';

        [$ipv4, $ipv6] = self::routeAddressFamilies($ipv4, $ipv6);

        // dyndns2 clients that omit the address expect the caller's own; not under dualstack_update,
        // where the missing family would have its records deleted, nor when a sent value was unusable
        if (!$dualstackUpdate && !self::sendsAnyAddress($request)) {
            $ipv4 = $ipv6 = 'whatismyip';
        } elseif ($ipv4 === 'whatismyip' && $ipv6 === '' && !self::sendsAnyAddress($request, ['myip6', 'ip6'])) {
            // myip carries either family, so an IPv6-only client is detected into the AAAA slot
            $ipv6 = 'whatismyip';
        }

        if ($ipv4 === 'whatismyip' || $ipv6 === 'whatismyip') {
            $clientIp = ClientContext::fromServer($_SERVER, $config)->ip;
            $ipValidator = new IPAddressValidator();

            if ($ipv4 === 'whatismyip') {
                $ipv4 = $ipValidator->isValidIPv4($clientIp) ? $clientIp : '';
            }

            if ($ipv6 === 'whatismyip') {
                $ipv6 = $ipValidator->isValidIPv6($clientIp) ? $clientIp : '';
            }
        }

        return new DynamicDnsRequest(
            $username,
            $password,
            $hostname,
            $ipv4,
            $ipv6,
            $dualstackUpdate,
            $userAgent
        );
    }

    /**
     * @param list<string> $keys
     */
    private static function sendsAnyAddress(Request $request, array $keys = ['myip', 'ip', 'myip6', 'ip6']): bool
    {
        foreach ($keys as $key) {
            if ($request->query->has($key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A query value as a string, or null when absent or not a string: `myip[]=1` arrives
     * as an array, which InputBag::get() refuses with an exception.
     */
    private static function queryString(Request $request, string $key): ?string
    {
        $value = $request->query->all()[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * Route each address in `myip` to the slot matching its family. The standard dyndns2
     * `myip` parameter carries either family, and ddclient 3.11+ sends both as one
     * comma-separated list - moving the whole value to the v6 slot discarded every IPv4
     * address, which under `dualstack_update` then deleted the existing A records.
     *
     * An explicit `myip6` stays authoritative: v6 values in `myip` are dropped rather than
     * merged into it.
     *
     * @return array{0: string, 1: string} the IPv4 and IPv6 slots
     */
    private static function routeAddressFamilies(string $ipv4, string $ipv6): array
    {
        if ($ipv4 === '' || $ipv4 === 'whatismyip') {
            return [$ipv4, $ipv6];
        }

        $ipv4Parts = [];
        $ipv6Parts = [];
        foreach (explode(',', $ipv4) as $address) {
            $address = trim($address);
            if ($address === '') {
                continue;
            }
            if (str_contains($address, ':')) {
                $ipv6Parts[] = $address;
            } else {
                $ipv4Parts[] = $address;
            }
        }

        return [implode(',', $ipv4Parts), $ipv6 === '' ? implode(',', $ipv6Parts) : $ipv6];
    }
}
