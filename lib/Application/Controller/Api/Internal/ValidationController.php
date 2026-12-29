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

namespace Poweradmin\Application\Controller\Api\Internal;

use Poweradmin\Application\Controller\Api\InternalApiController;
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Poweradmin\Application\Presenter\RecordFormFieldPresenter;
use Poweradmin\Domain\Service\Dns\DnsRecordValidationService;
use Poweradmin\Domain\Service\DnsValidation\DnsCommonValidator;
use Poweradmin\Domain\Service\DnsValidation\DnsValidatorRegistry;
use Poweradmin\Domain\Service\DnsValidation\DNSViolationValidator;
use Poweradmin\Domain\Service\DnsValidation\HostnamePolicy;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use Poweradmin\Domain\Service\Auth\UserContextService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Poweradmin\Domain\Model\PdnsCapabilities;

/**
 * Internal endpoint /api/internal/validation: validates a record against a zone before it is submitted.
 */
class ValidationController extends InternalApiController
{
    private DnsRecordValidationService $validationService;
    private ApiPermissionService $apiPermissionService;
    private UserContextService $userContextService;

    public function __construct(array $request)
    {
        parent::__construct($request);

        $backendProvider = $this->services()->dnsBackendProvider();
        $validatorRegistry = new DnsValidatorRegistry($this->getConfig(), $backendProvider, fn(): PdnsCapabilities => $this->services()->backend()->pdnsCapabilities());
        $dnsCommonValidator = new DnsCommonValidator($backendProvider);
        $dnsViolationValidator = new DNSViolationValidator($this->services()->repositoryFactory()->createRecordRepository());

        $this->validationService = new DnsRecordValidationService(
            $validatorRegistry,
            $dnsCommonValidator,
            $this->services()->domainRepository(),
            $dnsViolationValidator
        );
        $this->apiPermissionService = $this->services()->apiPermissionService();
        $this->userContextService = new UserContextService($this->session());
    }

    public function run(): void
    {
        $action = $this->request->query->get('action', '');

        $response = $action === 'validate_record'
            ? $this->validateRecord()
            : $this->returnErrorResponse('Unknown action', 400);

        $this->sendAndHalt($response);
    }

    /**
     * Validates a DNS record
     *
     * Expected JSON POST data:
     * {
     *   "zone_id": 123,
     *   "name": "www",
     *   "type": "A",
     *   "content": "192.168.1.1",
     *   "ttl": 3600,
     *   "prio": 0
     * }
     *
     * @return JsonResponse The JSON response
     */
    private function validateRecord(): JsonResponse
    {
        // Get input data - either from JSON or form post
        $jsonData = $this->getJsonInput();
        if ($jsonData === null) {
            return $this->returnErrorResponse('Invalid request data', 400);
        }

        if (isset($jsonData['records']) && !is_array($jsonData['records'])) {
            return $this->returnErrorResponse('Invalid request data', 400);
        }

        // Extract record data with fallbacks for different input formats
        $zoneId = (int)($jsonData['zone_id'] ?? 0);
        $name = $jsonData['name'] ?? ($jsonData['records'][0]['name'] ?? '');
        $type = $jsonData['type'] ?? ($jsonData['records'][0]['type'] ?? '');
        $content = $jsonData['content'] ?? ($jsonData['records'][0]['content'] ?? '');
        if (is_array($name) || is_array($type) || is_array($content)) {
            return $this->returnErrorResponse('Invalid request data', 400);
        }
        $ttl = $jsonData['ttl'] ?? ($jsonData['records'][0]['ttl'] ?? $this->getConfig()->get('dns', 'ttl', 3600));
        $prio = $jsonData['prio'] ?? ($jsonData['records'][0]['prio'] ?? 0);

        // Validation runs SQL conflict probes against the target zone (e.g. "already
        // exists", "CNAME conflict"). Refuse to validate against zones the caller
        // cannot view, otherwise an attacker enumerates record presence in others'
        // zones via validation error messages.
        if ($zoneId > 0) {
            $userId = $this->userContextService->getLoggedInUserId() ?? 0;
            if (!$this->apiPermissionService->canViewZone($userId, $zoneId)) {
                return $this->returnErrorResponse('You do not have permission to validate against this zone', 403);
            }

            // Same as every write path: a name outside the zone is placed inside it, so the
            // CNAME probe never looks at another zone's records.
            $zoneName = $this->services()->domainRepository()->getDomainNameById($zoneId);
            if ($zoneName !== null) {
                $name = (new HostnameValidator(HostnamePolicy::fromConfig($this->getConfig())))->normalizeRecordName((string)$name, $zoneName);
            }
        }

        // Validate the record
        $result = $this->validationService->validateRecord(
            0, // No record ID for new records
            $zoneId,
            $type,
            $content,
            $name,
            $prio,
            $ttl,
            $this->getConfig()->get('dns', 'hostmaster', 'hostmaster.example.com'),
            $this->getConfig()->get('dns', 'ttl', 3600)
        );

        if ($result->isValid()) {
            return $this->returnJsonResponse([
                'valid' => true,
                'data' => $result->getData(),
                'warnings' => $result->getWarnings()
            ]);
        } else {
            return $this->returnJsonResponse([
                'valid' => false,
                'errors' => $result->getErrors(),
                'field' => RecordFormFieldPresenter::fieldId($result->getField(), $result->getFirstError())
            ]);
        }
    }
}
