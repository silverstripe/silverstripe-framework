<?php

namespace SilverStripe\Dev\Tests\Command\ConfigAuditTest;

use SilverStripe\Dev\TestOnly;

class AppliesExtensionSubclass extends TestObject implements TestOnly
{
    private static $table_name = 'ConfigAuditTest_AppliesExtensionSubclass';

    private static $extensions = [
        TestExtensionSubclass::class,
    ];
}
