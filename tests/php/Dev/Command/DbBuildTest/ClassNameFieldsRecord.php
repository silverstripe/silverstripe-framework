<?php

namespace SilverStripe\Dev\Tests\Command\DbBuildTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;

class ClassNameFieldsRecord extends DataObject implements TestOnly
{
    private static $table_name = 'DbBuildTest_ClassNameFieldsRecord';

    private static $db = [
        'Title' => 'Varchar',
        'EnumClass' => 'DBClassName',
        'VarcharClass' => 'DBClassNameVarchar',
    ];
}
