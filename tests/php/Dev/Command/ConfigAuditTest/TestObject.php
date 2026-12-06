<?php

namespace SilverStripe\Dev\Tests\Command\ConfigAuditTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;

class TestObject extends DataObject implements TestOnly
{
    private static $table_name = 'ConfigAuditTest_TestObject';

    private static $db = [
        'Title' => 'Varchar',
    ];

    private static $extensions = [
        TestExtension::class,
    ];
}
