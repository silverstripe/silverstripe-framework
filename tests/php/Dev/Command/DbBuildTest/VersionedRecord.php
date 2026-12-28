<?php

namespace SilverStripe\Dev\Tests\Command\DbBuildTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\Versioned;

/**
 * @mixin Versioned
 */
class VersionedRecord extends DataObject implements TestOnly
{
    private static $table_name = 'DbBuildTest_VersionedRecord';

    private static $extensions = [
        Versioned::class,
    ];
}
