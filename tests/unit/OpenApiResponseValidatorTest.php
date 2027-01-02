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

namespace Poweradmin\Tests\Unit;

use JsonException;
use OpenApi\Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TestHelpers\OpenApiResponseValidator;
use UnexpectedValueException;

final class OpenApiResponseValidatorTest extends TestCase
{
    private static OpenApiResponseValidator $contract;
    private static array $spec;

    public static function setUpBeforeClass(): void
    {
        $path = dirname(__DIR__, 2) . '/lib/Application/Controller/Api/V2';
        $spec = (new Generator())->generate([$path], validate: false);
        self::$spec = json_decode($spec->toJson(), true, 512, JSON_THROW_ON_ERROR);
        self::$contract = new OpenApiResponseValidator(self::$spec);
    }

    public function testJsonResponsesDeclareTheEnvelope(): void
    {
        foreach (self::$spec['paths'] as $path => $operations) {
            foreach ($operations as $verb => $operation) {
                foreach ($operation['responses'] ?? [] as $status => $response) {
                    $schema = $response['content']['application/json']['schema'] ?? null;
                    if ($schema === null && ($status >= 400 || $status === 204)) {
                        continue;
                    }
                    $context = "$verb $path HTTP $status";
                    self::assertIsArray($schema, $context);
                    if (isset($schema['$ref'])) {
                        $schema = self::$spec['components']['schemas'][basename($schema['$ref'])];
                    }
                    self::assertContains('success', $schema['required'] ?? [], $context);
                    self::assertContains('data', $schema['required'] ?? [], $context);
                }
            }
        }
    }

    public function testGeneratedSpecAcceptsValidResponses(): void
    {
        self::$contract->validate('GET', 'http://localhost/sub/api/v2/users?page=1', 200, 'application/json; charset=utf-8', '{"success":true,"data":{"users":[]}}');
        self::$contract->validate('GET', '/v2/zones', 200, 'application/json', '{"success":true,"data":{"zones":[{"id":1,"canonical_id":1,"name":"example.org","type":"MASTER","created_at":null}]}}');
        self::$contract->validate('GET', '/v2/zones/1/dnssec', 200, 'application/json', '{"success":true,"data":{"enabled":false,"presigned":false,"ds_records":[],"dnskey":null}}');
        self::$contract->validate('GET', '/v2/server/status', 503, 'application/json', '{"success":false,"message":"Unavailable","data":{"running":false}}');
        self::$contract->validate('POST', '/v2/unknown', 404, 'application/json', '{"success":false,"message":"Not found","data":null}', 404);
        self::$contract->validate('HEAD', '/v2/zones/1', 200, '', '');
        self::$contract->validate('DELETE', '/v2/zones/1', 204, '', '');
        $this->addToAssertionCount(7);
    }

    public static function invalidResponses(): iterable
    {
        yield 'missing collection' => ['GET', '/v2/users', 200, '{"success":true,"data":{}}', 'missing field users'];
        yield 'missing nullable field' => ['GET', '/v2/zones', 200, '{"success":true,"data":{"zones":[{"id":1,"canonical_id":1,"name":"example.org","type":"MASTER"}]}}', 'missing field created_at'];
        yield 'empty user' => ['GET', '/v2/users', 200, '{"success":true,"data":{"users":[{}]}}', 'missing field user_id'];
        yield 'array instead of object' => ['GET', '/v2/users', 200, '{"success":true,"data":[]}', 'expected object'];
        yield 'object instead of array' => ['GET', '/v2/users', 200, '{"success":true,"data":{"users":{}}}', 'expected array'];
        yield 'unknown field' => ['GET', '/v2/users', 200, '{"success":true,"data":{"users":[],"extra":1}}', 'undocumented field extra'];
        yield 'boolean instead of integer' => ['POST', '/v2/zones', 201, '{"success":true,"data":{"zone_id":true}}', 'expected integer'];
        yield 'missing referenced field' => ['GET', '/v2/zones/1/dnssec', 200, '{"success":true,"data":{"enabled":false}}', 'missing field presigned'];
        yield 'schema-less error' => ['GET', '/v2/zones/1', 404, '{"success":false,"data":null}', 'missing field message'];
        yield 'undocumented status' => ['GET', '/v2/users', 299, '{}', 'undocumented status'];
        yield 'unknown operation' => ['GET', '/v2/unknown', 404, '{}', 'undocumented operation'];
        yield 'literal beats parameter' => ['GET', '/v2/zones/1/dnssec/keys/import', 200, '{}', 'undocumented operation'];
        yield 'body on 204' => ['DELETE', '/v2/zones/1', 204, '{}', 'unexpected body'];
        yield 'wrong content type' => ['GET', '/v2/users', 200, '{}', 'application/json', 'text/html'];
    }

    #[DataProvider('invalidResponses')]
    public function testRejectsContractViolations(string $method, string $url, int $status, string $body, string $reason, string $media = 'application/json'): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage($reason);
        self::$contract->validate($method, $url, $status, $media, $body);
    }

    public function testMalformedJsonFails(): void
    {
        $this->expectException(JsonException::class);
        self::$contract->validate('GET', '/v2/users', 200, 'application/json', '{');
    }

    public function testComposedObjectAndTypedMap(): void
    {
        $schema = ['allOf' => [
            ['properties' => ['id' => ['oneOf' => [['type' => 'integer'], ['type' => 'string']]]]],
            ['properties' => ['counts' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']]]],
        ]];
        $response = ['content' => ['application/json' => ['schema' => $schema]]];
        $validator = new OpenApiResponseValidator(['paths' => ['/test' => ['get' => ['responses' => [200 => $response]]]]]);
        $validator->validate('GET', '/test', 200, 'application/json', '{"id":"abc","counts":{"A":2}}');
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('$.counts.A: expected integer');
        $validator->validate('GET', '/test', 200, 'application/json', '{"id":1,"counts":{"A":"2"}}');
    }
}
