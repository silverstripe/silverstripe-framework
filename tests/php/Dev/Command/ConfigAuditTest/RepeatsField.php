<?php

namespace SilverStripe\Dev\Tests\Command\ConfigAuditTest;

use SilverStripe\Dev\TestOnly;

class RepeatsField extends TestObject implements TestOnly
{
    private static $table_name = 'ConfigAuditTest_RepeatsField';

    private static $db = [
        'Title' => 'Varchar',
    ];
}
