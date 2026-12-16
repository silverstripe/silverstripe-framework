<?php

namespace SilverStripe\Dev\Tests\Command\ConfigAuditTest;

use SilverStripe\Dev\TestOnly;

class RepeatsExtension extends TestObject implements TestOnly
{
    private static $table_name = 'ConfigAuditTest_RepeatsExtension';

    private static $extensions = [
        TestExtension::class,
    ];
}
