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

/**
 * Script that handles record deletions from zones
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2025 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller;

use Poweradmin\Application\Service\DnssecProviderFactory;
use Poweradmin\Application\Service\RecordCommentService;
use Poweradmin\BaseController;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Model\UserManager;
use Poweradmin\Domain\Service\DnsIdnService;
use Poweradmin\Domain\Service\DnsRecord;
use Poweradmin\Domain\Service\PermissionService;
use Poweradmin\Domain\Service\ReverseRecordCreator;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Domain\Service\Validator;
use Poweradmin\Domain\ValueObject\RecordIdentifier;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Utility\IpHelper;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;

class DeleteRecordController extends BaseController
{

    private LegacyLogger $auditLogger;
    private RecordCommentService $recordCommentService;
    private ReverseRecordCreator $reverseRecordCreator;
    private UserContextService $userContextService;
    private PermissionService $permissionService;
    private IpAddressRetriever $ipAddressRetriever;

    public function __construct(array $request)
    {
        parent::__construct($request);

        $this->auditLogger = new LegacyLogger($this->db);
        $this->ipAddressRetriever = new IpAddressRetriever($_SERVER);
        $backendProvider = $this->createDnsBackendProvider();
        $repositoryFactory = $this->getRepositoryFactory($backendProvider);
        $recordCommentRepository = $repositoryFactory->createRecordCommentRepository();
        $this->recordCommentService = new RecordCommentService($recordCommentRepository);

        $dnsRecord = new DnsRecord($this->db, $this->getConfig());
        $this->reverseRecordCreator = new ReverseRecordCreator(
            $this->db,
            $this->getConfig(),
            $this->auditLogger,
            $dnsRecord,
            $this->recordCommentService,
            $this->createDnsBackendProvider()
        );

        $this->userContextService = new UserContextService();
        $userRepository = new DbUserRepository($this->db, $this->getConfig());
        $this->permissionService = new PermissionService($userRepository);
    }

    public function run(): void
    {
        $record_id = $this->getSafeRequestValue('id');
        if (!$record_id || (!Validator::isNumber($record_id) && !RecordIdentifier::isEncoded($record_id))) {
            $this->showError(_('Invalid or unexpected input given.'));
            return;
        }
        if (Validator::isNumber($record_id)) {
            $record_id = (int)$record_id;
        }
        $dnsRecord = new DnsRecord($this->db, $this->getConfig());

        // Get zone ID from record first
        $zid = $dnsRecord->getZoneIdFromRecordId($record_id);
        $userId = $this->userContextService->getLoggedInUserId();
        if ($zid == null) {
            // Only a user who may edit every zone learns that the id matches no record
            $this->showError($this->permissionService->getEditPermissionLevel($userId) === 'all'
                ? _('Invalid record ID.')
                : _('You do not have permission to delete records in this zone.'));
            return;
        }

        // Early permission check - validate zone access before proceeding
        $user_is_zone_owner = UserManager::verifyUserIsOwnerZoneId($this->db, $zid);

        // Check zone-specific edit permission (includes group permissions)
        $perm_edit = $this->permissionService->getEditPermissionLevelForZone($this->db, $userId, $zid);

        if ($perm_edit === "none") {
            $this->showError(_('You do not have permission to delete records in this zone.'));
            return;
        }

        $domain_id = $dnsRecord->recidToDomid($record_id);

        if ($this->isPost()) {
            $this->validateCsrfToken();
            $record_info = $dnsRecord->getRecordFromId($record_id);
            if ($record_info === null) {
                $this->showError(_('Record not found.'));
                return;
            }

            // Check if this is an A or AAAA record that might have a corresponding PTR record
            $hasPtrRecord = false;
            $deletedPtrRecord = false;
            if (
                ($record_info['type'] === RecordType::A || $record_info['type'] === RecordType::AAAA) &&
                $this->config->get('interface', 'add_reverse_record', false)
            ) {
                $hasPtrRecord = true;
            }

            // Check if this is a PTR record that might have a corresponding A/AAAA record
            $hasForwardRecord = false;
            $deletedForwardRecord = false;
            if (
                $record_info['type'] === RecordType::PTR &&
                $this->config->get('interface', 'add_reverse_record', false)
            ) {
                $hasForwardRecord = true;
            }

            if ($dnsRecord->deleteRecord($record_id)) {
                if (isset($record_info['prio'])) {
                    $this->auditLogger->logInfo(sprintf(
                        'client_ip:%s user:%s operation:delete_record record_type:%s record:%s content:%s ttl:%s priority:%s',
                        $this->ipAddressRetriever->getClientIp(),
                        LegacyLogger::encodeUser($this->userContextService->getLoggedInUsername()),
                        LegacyLogger::value($record_info['type']),
                        LegacyLogger::value($record_info['name']),
                        LegacyLogger::value($record_info['content']),
                        $record_info['ttl'],
                        $record_info['prio']
                    ), $zid);
                } else {
                    $this->auditLogger->logInfo(sprintf(
                        'client_ip:%s user:%s operation:delete_record record_type:%s record:%s content:%s ttl:%s',
                        $this->ipAddressRetriever->getClientIp(),
                        LegacyLogger::encodeUser($this->userContextService->getLoggedInUsername()),
                        LegacyLogger::value($record_info['type']),
                        LegacyLogger::value($record_info['name']),
                        LegacyLogger::value($record_info['content']),
                        $record_info['ttl']
                    ), $zid);
                }

                DnsRecord::deleteRecordZoneTempl($this->db, $record_id);
                $dnsRecord = new DnsRecord($this->db, $this->getConfig());
                $dnsRecord->updateSOASerial($zid);

                // Delete corresponding PTR record if this was an A or AAAA record and deletion is requested
                $delete_ptr = isset($_POST['delete_ptr']) && $_POST['delete_ptr'] === '1';
                if ($hasPtrRecord && $delete_ptr) {
                    $deletedPtrRecord = $this->reverseRecordCreator->deleteReverseRecord(
                        $record_info['type'],
                        $record_info['content'],
                        $record_info['name']
                    );
                }

                // Delete corresponding A/AAAA record if this was a PTR record and deletion is requested
                $delete_forward = isset($_POST['delete_forward']) && $_POST['delete_forward'] === '1';
                if ($hasForwardRecord && $delete_forward) {
                    $deletedForwardRecord = $this->reverseRecordCreator->deleteForwardRecord(
                        $record_info['name'],
                        $record_info['content']
                    );
                }

                if ($this->config->get('dnssec', 'enabled', false)) {
                    $zone_name = $dnsRecord->getDomainNameById($zid);
                    $dnssecProvider = DnssecProviderFactory::create($this->db, $this->getConfig());
                    DnssecProviderFactory::rectifyWrittenZone($dnssecProvider, $this->getConfig(), $zone_name);
                }

                // Delete comment for this specific record (per-record comment by record_id)
                $this->recordCommentService->deleteCommentByRecordId($record_id);

                // For backward compatibility, also clean up RRset-based comments if no similar records remain
                $hasSimilarRecords = $dnsRecord->hasSimilarRecords($domain_id, $record_info['name'], $record_info['type'], $record_id);
                if (!$hasSimilarRecords) {
                    $this->recordCommentService->deleteLegacyComment($domain_id, $record_info['name'], $record_info['type']);
                }

                $shouldShowCommentWarning = false;

                if ($shouldShowCommentWarning) {
                    if ($deletedPtrRecord && $deletedForwardRecord) {
                        $this->setMessage('edit', 'warn', _('The record and its corresponding PTR and A/AAAA records were deleted but the comment was preserved because similar records exist.'));
                    } elseif ($deletedPtrRecord) {
                        $this->setMessage('edit', 'warn', _('The record and its corresponding PTR record were deleted but the comment was preserved because similar records exist.'));
                    } elseif ($deletedForwardRecord) {
                        $this->setMessage('edit', 'warn', _('The record and its corresponding A/AAAA record were deleted but the comment was preserved because similar records exist.'));
                    } else {
                        $this->setMessage('edit', 'warn', _('The record was deleted but the comment was preserved because similar records exist.'));
                    }
                } else {
                    if ($deletedPtrRecord && $deletedForwardRecord) {
                        $this->setMessage('edit', 'success', _('The record and its corresponding PTR and A/AAAA records have been deleted successfully.'));
                    } elseif ($deletedPtrRecord) {
                        $this->setMessage('edit', 'success', _('The record and its corresponding PTR record have been deleted successfully.'));
                    } elseif ($deletedForwardRecord) {
                        $this->setMessage('edit', 'success', _('The record and its corresponding A/AAAA record have been deleted successfully.'));
                    } elseif ($hasPtrRecord) {
                        $this->setMessage('edit', 'success', _('The record has been deleted successfully. No matching PTR record was found.'));
                    } elseif ($hasForwardRecord) {
                        $this->setMessage('edit', 'success', _('The record has been deleted successfully. No matching A/AAAA record was found.'));
                    } else {
                        $this->setMessage('edit', 'success', _('The record has been deleted successfully.'));
                    }
                }

                $this->redirect('/zones/' . $zid . '/edit');
            }
        }

        $dnsRecord = new DnsRecord($this->db, $this->getConfig());
        $zone_info = $dnsRecord->getZoneInfoFromId($zid);

        // SLAVE zones cannot have records deleted
        if ($zone_info['type'] == "SLAVE") {
            $this->showError(_("You cannot delete records from a SLAVE zone."));
        }

        // Permission already validated with zone-aware check at top of method

        $this->showQuestion($record_id, $zid, $domain_id);
    }

    public function showQuestion(string $record_id, $zid, int $zone_id): void
    {
        $dnsRecord = new DnsRecord($this->db, $this->getConfig());
        $zone_name = $dnsRecord->getDomainNameById($zone_id);

        if (str_starts_with($zone_name, "xn--")) {
            $idn_zone_name = DnsIdnService::toUtf8($zone_name);
        } else {
            $idn_zone_name = "";
        }

        $record_info = $dnsRecord->getRecordFromId($record_id);

        // Shorten IPv6 addresses in AAAA record content for display
        if ($record_info && $record_info['type'] === 'AAAA' && isset($record_info['content'])) {
            $record_info['content'] = IpHelper::shortenIPv6Address($record_info['content']);
        }

        // Shorten IPv6 reverse zone names (PTR records) for display
        if ($record_info && isset($record_info['name']) && str_ends_with($record_info['name'], '.ip6.arpa')) {
            $shortened = IpHelper::shortenIPv6ReverseZone($record_info['name']);
            if ($shortened !== null) {
                $record_info['display_name'] = $shortened;
            }
        }

        $this->setPageTitle(_('Delete Record'));
        $this->render('delete_record.html', [
            'record_id' => $record_id,
            'zone_id' => $zid,
            'zone_name' => $zone_name,
            'idn_zone_name' => $idn_zone_name,
            'record_info' => $record_info,
            'is_reverse_zone' => DnsHelper::isReverseZone($zone_name),
        ]);
    }
}
