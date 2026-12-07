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

namespace Poweradmin\Tests\Unit\Module\Rdap\Service;

use PHPUnit\Framework\TestCase;
use Poweradmin\Infrastructure\Network\EnvironmentProxyContext;
use Poweradmin\Module\Rdap\Service\RdapService;
use Poweradmin\Domain\Port\ProxyContextInterface;
use LogicException;

class RdapServiceTest extends TestCase
{
    private string $testDataFile;
    private RdapService $rdapService;

    protected function setUp(): void
    {
        $this->testDataFile = sys_get_temp_dir() . '/rdap_servers_test.php';
        $this->createTestDataFile([
            'com' => 'https://rdap.verisign.com/com/v1/',
            'net' => 'https://rdap.verisign.com/net/v1/',
            'org' => 'https://rdap.identitydigital.services/rdap/',
            'example' => 'https://example.rdap.server/',
            'test' => 'http://test.rdap.server:8080/',
        ]);
        $this->rdapService = new RdapService(new EnvironmentProxyContext(), $this->testDataFile);
    }

    protected function tearDown(): void
    {
        if (file_exists($this->testDataFile)) {
            unlink($this->testDataFile);
        }
    }

    private function createTestDataFile(array $data): void
    {
        $content = "<?php\nreturn " . var_export($data, true) . ";\n";
        file_put_contents($this->testDataFile, $content);
    }

    /** Builds a service whose proxy hook records each outbound request and aborts it before any network I/O. */
    private function serviceWithRecordingProxy(): array
    {
        $proxy = new class implements ProxyContextInterface {
            /** @var array<int, array{options: array, url: string}> */
            public array $calls = [];

            public function applyTo(array $options, string $url): array
            {
                $this->calls[] = ['options' => $options, 'url' => $url];
                throw new LogicException('request reached the transport');
            }
        };

        return [new RdapService($proxy, $this->testDataFile), $proxy];
    }

    /** Whether query() lets the request through to the transport for this server URL and domain. */
    private function queryReachesTransport(string $serverUrl, string $domain = 'example.com'): bool
    {
        [$service, $proxy] = $this->serviceWithRecordingProxy();
        try {
            $this->assertNull($service->query($domain, $serverUrl));
        } catch (LogicException) {
            // the recording proxy aborted the request
        }

        return count($proxy->calls) === 1;
    }

    public function testValidRdapUrls(): void
    {
        $validServers = [
            'https://rdap.verisign.com/com/v1/',
            'https://rdap.verisign.com/net/v1',
            'https://rdap.identitydigital.services/rdap/',
            'https://example.rdap.server/',
            'http://test.rdap.server:8080/',
        ];

        foreach ($validServers as $server) {
            $this->assertTrue($this->queryReachesTransport($server), "Server should be accepted: $server");
        }

        [$service, $proxy] = $this->serviceWithRecordingProxy();
        try {
            $service->query('example.com', 'https://rdap.verisign.com/com/v1');
        } catch (LogicException) {
        }
        $this->assertSame('https://rdap.verisign.com/com/v1/domain/example.com', $proxy->calls[0]['url']);

        [$service, $proxy] = $this->serviceWithRecordingProxy();
        try {
            $service->query('example.com', 'https://rdap.verisign.com/com/v1/');
        } catch (LogicException) {
        }
        $this->assertSame('https://rdap.verisign.com/com/v1/domain/example.com', $proxy->calls[0]['url']);
    }

    public function testInvalidRdapUrls(): void
    {
        $invalidServers = [
            'https://rdap.verisign.com/com/v1/../../../etc/passwd',
            'https://rdap.verisign.com/com/v1/domain/../../secrets',
            'ftp://rdap.verisign.com/com/v1/',
            'file:///etc/passwd',
            'javascript:alert(1)',
            'not-a-url',
            '',
            'http:///',
            'https:///',
            'https://rdap.verisign.com/a\\b/',
            'https://rdap.verisign.com/com/v1\\..\\..\\etc\\passwd',
        ];

        foreach ($invalidServers as $server) {
            $this->assertFalse($this->queryReachesTransport($server), "Server should be refused: $server");
        }
    }

    public function testGetRdapServer(): void
    {
        $this->assertEquals('https://rdap.verisign.com/com/v1/', $this->rdapService->getRdapServer('com'));
        $this->assertEquals('https://rdap.identitydigital.services/rdap/', $this->rdapService->getRdapServer('org'));
        $this->assertNull($this->rdapService->getRdapServer('nonexistent'));
    }

    public function testGetRdapServerForDomain(): void
    {
        $this->assertEquals('https://rdap.verisign.com/com/v1/', $this->rdapService->getRdapServerForDomain('example.com'));
        $this->assertEquals('https://rdap.identitydigital.services/rdap/', $this->rdapService->getRdapServerForDomain('test.org'));
        $this->assertNull($this->rdapService->getRdapServerForDomain('invalid'));
    }

    public function testHasTld(): void
    {
        $this->assertTrue($this->rdapService->hasTld('com'));
        $this->assertTrue($this->rdapService->hasTld('org'));
        $this->assertFalse($this->rdapService->hasTld('nonexistent'));
    }

    public function testGetAllRdapServers(): void
    {
        $servers = $this->rdapService->getAllRdapServers();

        $this->assertCount(5, $servers);
        $this->assertArrayHasKey('com', $servers);
        $this->assertArrayHasKey('org', $servers);
        $this->assertEquals('https://rdap.verisign.com/com/v1/', $servers['com']);
    }

    public function testCaseSensitivityHandling(): void
    {
        $this->assertEquals('https://rdap.verisign.com/com/v1/', $this->rdapService->getRdapServer('COM'));
        $this->assertEquals('https://rdap.verisign.com/com/v1/', $this->rdapService->getRdapServer('Com'));
        $this->assertEquals('https://rdap.verisign.com/com/v1/', $this->rdapService->getRdapServerForDomain('Example.COM'));
    }

    public function testSetRequestTimeout(): void
    {
        $timeoutSent = function (?int $set): int {
            [$service, $proxy] = $this->serviceWithRecordingProxy();
            if ($set !== null) {
                $service->setRequestTimeout($set);
            }
            try {
                $service->query('example.com', 'https://rdap.verisign.com/com/v1/');
            } catch (LogicException) {
            }

            return $proxy->calls[0]['options']['http']['timeout'];
        };

        $this->assertSame(10, $timeoutSent(null));
        $this->assertSame(15, $timeoutSent(15));
        $this->assertSame(1, $timeoutSent(0));
        $this->assertSame(1, $timeoutSent(-5));
    }

    public function testMissingDataFile(): void
    {
        $rdapService = new RdapService(new EnvironmentProxyContext(), '/path/to/nonexistent/file.php');

        $this->assertNull($rdapService->getRdapServer('com'));
        $this->assertFalse($rdapService->hasTld('com'));
        $this->assertEmpty($rdapService->getAllRdapServers());
    }

    public function testRefresh(): void
    {
        $this->assertEquals('https://rdap.verisign.com/com/v1/', $this->rdapService->getRdapServer('com'));

        $this->createTestDataFile([
            'com' => 'https://modified.rdap.server.com/',
            'net' => 'https://rdap.verisign.com/net/v1/'
        ]);

        $this->assertTrue($this->rdapService->refresh());
        $this->assertEquals('https://modified.rdap.server.com/', $this->rdapService->getRdapServer('com'));
        $this->assertNull($this->rdapService->getRdapServer('org'));
    }

    public function testSetCustomServersOverridesBuiltIn(): void
    {
        $this->assertEquals('https://rdap.verisign.com/com/v1/', $this->rdapService->getRdapServer('com'));

        $this->rdapService->setCustomServers(['com' => 'https://custom.rdap.server/']);

        $this->assertEquals('https://custom.rdap.server/', $this->rdapService->getRdapServer('com'));
    }

    public function testSetCustomServersAddsNewTld(): void
    {
        $this->assertNull($this->rdapService->getRdapServer('za'));

        $this->rdapService->setCustomServers(['za' => 'https://rdap.registry.net.za/']);

        $this->assertEquals('https://rdap.registry.net.za/', $this->rdapService->getRdapServer('za'));
        $this->assertEquals('https://rdap.registry.net.za/', $this->rdapService->getRdapServerForDomain('example.co.za'));
    }

    public function testSetCustomServersPreservesExisting(): void
    {
        $this->rdapService->setCustomServers(['za' => 'https://rdap.registry.net.za/']);

        $this->assertEquals('https://rdap.verisign.com/com/v1/', $this->rdapService->getRdapServer('com'));
        $this->assertEquals('https://rdap.identitydigital.services/rdap/', $this->rdapService->getRdapServer('org'));
    }

    public function testGetRdapInfoWithNoServer(): void
    {
        $this->createTestDataFile([]);
        $emptyService = new RdapService(new EnvironmentProxyContext(), $this->testDataFile);

        $result = $emptyService->getRdapInfo('example.nonexistent');

        $this->assertFalse($result['success']);
        $this->assertNull($result['data']);
        $this->assertEquals('No RDAP server found for this domain', $result['error']);
    }

    public function testFormatRdapResponse(): void
    {
        $testResponse = [
            'objectClassName' => 'domain',
            'handle' => 'EXAMPLE-COM',
            'ldhName' => 'example.com',
            'status' => ['client transfer prohibited', 'client update prohibited'],
        ];

        $formattedResponse = $this->rdapService->formatRdapResponse($testResponse);

        $decodedResponse = json_decode($formattedResponse, true);
        $this->assertEquals($testResponse, $decodedResponse);
        $this->assertStringContainsString('    ', $formattedResponse);
        $this->assertStringNotContainsString('\/', $formattedResponse);
    }

    public function testWhitespaceHandling(): void
    {
        $this->assertEquals('https://rdap.verisign.com/com/v1/', $this->rdapService->getRdapServerForDomain(' example.com '));
        $this->assertEquals('https://rdap.verisign.com/com/v1/', $this->rdapService->getRdapServer(' COM '));
        $this->assertTrue($this->rdapService->hasTld(' com '));
    }

    public function testSubdomainHandling(): void
    {
        $this->assertEquals('https://rdap.verisign.com/com/v1/', $this->rdapService->getRdapServerForDomain('sub.example.com'));
        $this->assertEquals('https://rdap.identitydigital.services/rdap/', $this->rdapService->getRdapServerForDomain('deep.sub.example.org'));
    }

    public function testInvalidDomainInput(): void
    {
        $this->assertNull($this->rdapService->getRdapServerForDomain('invalid'));
        $this->assertNull($this->rdapService->getRdapServerForDomain(''));
        $this->assertNull($this->rdapService->getRdapServerForDomain('example.nonexistent'));
    }

    public function testSecurityAgainstPathTraversal(): void
    {
        $attempts = [
            ['https://rdap.verisign.com/com/v1/domain/../../../etc/passwd', 'example.com'],
            ['https://rdap.verisign.com/com/v1/domain/....//....//etc/passwd', 'example.com'],
            ['https://rdap.verisign.com/com/v1/domain/\\..\\..\\windows\\system32\\config\\sam', 'example.com'],
            ['https://rdap.verisign.com/com/v1/', '../../etc/passwd'],
        ];

        foreach ($attempts as [$server, $domain]) {
            $this->assertFalse($this->queryReachesTransport($server, $domain), "Path traversal attempt should be blocked: $server $domain");
        }
    }
}
