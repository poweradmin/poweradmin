<?php

namespace TestHelpers;

use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Service\Dns\DnsRecordValidationService;
use Poweradmin\Domain\Service\Dns\DnsRecordValidationServiceInterface;
use Poweradmin\Domain\Service\DnsValidation\ARecordValidator;
use Poweradmin\Domain\Service\DnsValidation\AAAARecordValidator;
use Poweradmin\Domain\Service\DnsValidation\CNAMERecordValidator;
use Poweradmin\Domain\Service\DnsValidation\CSYNCRecordValidator;
use Poweradmin\Domain\Service\DnsValidation\DnsCommonValidator;
use Poweradmin\Domain\Service\DnsValidation\DnsRecordValidatorInterface;
use Poweradmin\Domain\Service\DnsValidation\DnsValidatorRegistry;
use Poweradmin\Domain\Service\DnsValidation\DSRecordValidator;
use Poweradmin\Domain\Service\DnsValidation\HINFORecordValidator;
use Poweradmin\Domain\Service\DnsValidation\HostnamePolicy;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use Poweradmin\Domain\Service\DnsValidation\LOCRecordValidator;
use Poweradmin\Domain\Service\DnsValidation\MINFORecordValidator;
use Poweradmin\Domain\Service\DnsValidation\MXRecordValidator;
use Poweradmin\Domain\Service\DnsValidation\NSRecordValidator;
use Poweradmin\Domain\Service\DnsValidation\PTRRecordValidator;
use Poweradmin\Domain\Service\DnsValidation\SOARecordValidator;
use Poweradmin\Domain\Service\DnsValidation\SPFRecordValidator;
use Poweradmin\Domain\Service\DnsValidation\SRVRecordValidator;
use Poweradmin\Domain\Service\DnsValidation\TXTRecordValidator;
use Poweradmin\Domain\Service\DnsValidation\DNSViolationValidator;
use Poweradmin\Infrastructure\Repository\SqlDomainRepository;
use Poweradmin\Infrastructure\Service\SqlDnsBackendProvider;
use Psr\Log\NullLogger;
use TestHelpers\FakeConfiguration;

/**
 * Base DNS test class with common setup for all DNS-related tests
 */
class BaseDnsTest extends SqliteDnsBackendTestCase
{

    protected DnsRecordValidationServiceInterface $validationService;
    protected SqlDnsBackendProvider $backendProvider;

    protected function setUp(): void
    {
        $configMock = new FakeConfiguration([
            'dns' => ['strict_tld_check' => true, 'top_level_tld_check' => true],
            'database' => ['pdns_db_name' => 'pdns'],
        ]);

        // Records the CNAME conflict checks see: two existing CNAMEs and one NS target
        $db = $this->sqliteRecordsDb([
            [123, 1, 'existing.cname.example.com', 'CNAME', 'target.example.com'],
            [456, 1, 'alias.example.com', 'CNAME', 'target.example.com'],
            [789, 1, 'example.com', 'NS', 'invalid.cname.target'],
        ]);
        $db->exec("INSERT INTO domains (id, name, type) VALUES (1, 'example.com', 'NATIVE'), (2, 'test.com', 'NATIVE')");
        $this->backendProvider = new SqlDnsBackendProvider($db, new FakeConfiguration(), new NullLogger());
        $domainRepository = new SqlDomainRepository($db, new FakeConfiguration());

        // Create a mock for DnsValidatorRegistry
        $registryMock = $this->createMock(DnsValidatorRegistry::class);
        $hostnameValidator = new HostnameValidator(HostnamePolicy::fromConfig($configMock));

        // Configure getValidator to return appropriate validator mocks
        $registryMock->method('getValidator')
            ->willReturnCallback(function ($type) use ($configMock, $hostnameValidator) {
                // Create validator mock for each record type
                $validator = null;

                switch ($type) {
                    case RecordType::A:
                        $validator = new ARecordValidator($hostnameValidator);
                        break;
                    case RecordType::AAAA:
                        $validator = new AAAARecordValidator($hostnameValidator);
                        break;
                    case RecordType::CNAME:
                        $validator = new CNAMERecordValidator($hostnameValidator, $this->backendProvider);
                        break;
                    case RecordType::MX:
                        $validator = new MXRecordValidator($hostnameValidator);
                        break;
                    case RecordType::NS:
                        $validator = new NSRecordValidator($hostnameValidator);
                        break;
                    case RecordType::PTR:
                        $validator = new PTRRecordValidator($hostnameValidator);
                        break;
                    case RecordType::SOA:
                        $validator = new SOARecordValidator($hostnameValidator, $configMock);
                        break;
                    case RecordType::TXT:
                        $validator = new TXTRecordValidator($hostnameValidator);
                        break;
                    case RecordType::SRV:
                        $validator = new SRVRecordValidator($hostnameValidator);
                        break;
                    case RecordType::SPF:
                        $validator = new SPFRecordValidator($hostnameValidator);
                        break;
                    case RecordType::HINFO:
                        $validator = new HINFORecordValidator($hostnameValidator);
                        break;
                    case RecordType::LOC:
                        $validator = new LOCRecordValidator($hostnameValidator);
                        break;
                    case RecordType::MINFO:
                        $validator = new MINFORecordValidator($hostnameValidator);
                        break;
                    case RecordType::DS:
                        $validator = new DSRecordValidator($hostnameValidator);
                        break;
                    case RecordType::CSYNC:
                        $validator = new CSYNCRecordValidator($hostnameValidator);
                        break;
                }

                return $validator;
            });

        $dnsCommonValidator = new DnsCommonValidator($this->backendProvider);
        $recordRepositoryMock = $this->createMock(RecordRepositoryInterface::class);
        $recordRepositoryMock->method('getRecordsByName')->willReturn([]);
        $dnsViolationValidator = new DNSViolationValidator($recordRepositoryMock);

        // Create validation service over the sqlite backend
        $this->validationService = new DnsRecordValidationService(
            $registryMock,
            $dnsCommonValidator,
            $domainRepository,
            $dnsViolationValidator
        );
    }
}
