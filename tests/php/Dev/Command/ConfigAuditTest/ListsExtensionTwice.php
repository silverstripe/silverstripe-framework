<?php

namespace SilverStripe\Dev\Tests\Command\ConfigAuditTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;

class ListsExtensionTwice extends DataObject implements TestOnly
{
    private static $table_name = 'ConfigAuditTest_ListsExtensionTwice';

    private static $extensions = [
        OtherExtension::class,
        OtherExtension::class,
    ];
}
