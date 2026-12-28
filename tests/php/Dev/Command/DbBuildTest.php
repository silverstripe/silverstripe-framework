<?php

namespace SilverStripe\Dev\Tests\Command;

use ReflectionMethod;
use SilverStripe\Dev\Command\DbBuild;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\Tests\Command\DbBuildTest\ClassNameFieldsRecord;

class DbBuildTest extends SapphireTest
{
    public function testGetClassNameRemappingFields(): void
    {
        $method = new ReflectionMethod(DbBuild::class, 'getClassNameRemappingFields');
        $fields = $method->invoke(new DbBuild());

        $this->assertEqualsCanonicalizing(
            ['ClassName', 'EnumClass', 'VarcharClass'],
            $fields[ClassNameFieldsRecord::class]
        );
    }
}
