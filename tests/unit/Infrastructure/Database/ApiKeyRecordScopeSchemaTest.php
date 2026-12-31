<?php

namespace Poweradmin\Tests\Unit\Infrastructure\Database;

use PHPUnit\Framework\TestCase;
use PoweradminInstall\DatabaseStructureHelper;

/**
 * The record restriction lists of api_keys (#1379) must be TEXT in the installer too: as long
 * VARCHARs they exceed the MySQL row size limit with utf8mb4 and the table cannot be created.
 */
class ApiKeyRecordScopeSchemaTest extends TestCase
{
    public function testInstallerCreatesTheRestrictionListsAsText(): void
    {
        require_once dirname(__DIR__, 4) . '/install/helpers/DatabaseStructureHelper.php';
        $tables = array_column(DatabaseStructureHelper::getDefaultTables(), null, 'table_name');

        foreach (['record_names', 'record_types'] as $column) {
            $field = $tables['api_keys']['fields'][$column];
            $this->assertSame('text', $field['type']);
            $this->assertArrayNotHasKey('length', $field, "A length turns $column into a VARCHAR");
        }
    }
}
