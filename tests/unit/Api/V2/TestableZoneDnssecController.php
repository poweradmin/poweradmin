<?php

namespace Poweradmin\Tests\Unit\Api\V2;

use Poweradmin\Application\Controller\Api\V2\ZoneDnssecController;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Poweradmin\Domain\Port\DnssecProviderInterface;
use Poweradmin\Domain\Service\Zone\ZoneSigningService;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use TestHelpers\FakeConfiguration;

/**
 * Test double that injects mocks and skips the parent constructor (which performs
 * authentication and a real DB connection). The handler logic under test is the
 * real ZoneDnssecController code.
 */
class TestableZoneDnssecController extends ZoneDnssecController
{
    public ?array $loggedChange = null;
    public array $soaBumps = [];
    public ?string $signingValidationError = null;
    private ZoneSigningService $zoneSigningService;

    /**
     * @phpstan-ignore-next-line constructor.unusedParameter
     */
    public function __construct(array $request = [], array $pathParameters = [])
    {
        $this->request = new Request();
        $this->pathParameters = $pathParameters;
        $this->authenticatedUserId = 1;
        $this->config = new FakeConfiguration();
    }

    public function setDomainRepository(DomainRepositoryInterface $repository): void
    {
        $this->domainRepository = $repository;
    }

    public function setApiPermissionService(ApiPermissionService $service): void
    {
        $this->apiPermissionService = $service;
    }

    public function setDnssecProvider(DnssecProviderInterface $provider): void
    {
        $this->dnssecProvider = $provider;
    }

    public function setApiClient(?PowerdnsApiClient $client): void
    {
        $this->apiClient = $client;
    }

    public function setApiKeyScope(\Poweradmin\Domain\Model\ApiKeyScope $scope): void
    {
        $this->apiKeyScope = $scope;
    }

    public function setRequestBody(string $content): void
    {
        $this->request = new Request([], [], [], [], [], [], $content);
    }

    public function callGetStatus(): JsonResponse
    {
        return $this->getStatus();
    }

    public function callSetStatus(): JsonResponse
    {
        return $this->setStatus();
    }

    public function setZoneSigningService(ZoneSigningService $service): void
    {
        $this->zoneSigningService = $service;
    }

    protected function zoneSigningService(): ZoneSigningService
    {
        return $this->zoneSigningService;
    }
}
