<?php

namespace SilverStripe\Dev\Tests\Command\ConfigAuditTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Versioned\Versioned;

class AppliesVersionedServiceName extends VersionedObject implements TestOnly
{
    private static $table_name = 'ConfigAuditTest_AppliesVersionedServiceName';

    private static $extensions = [
        Versioned::class . '.versioned',
    ];
}
