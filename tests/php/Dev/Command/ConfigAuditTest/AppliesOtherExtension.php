<?php

namespace SilverStripe\Dev\Tests\Command\ConfigAuditTest;

use SilverStripe\Dev\TestOnly;

class AppliesOtherExtension extends TestObject implements TestOnly
{
    private static $table_name = 'ConfigAuditTest_AppliesOtherExtension';

    private static $db = [
        'Subtitle' => 'Varchar',
    ];

    private static $extensions = [
        OtherExtension::class,
    ];
}
