<?php

namespace SilverStripe\ORM\Tests\DataQueryTest;

use SilverStripe\Dev\TestOnly;

/**
 * Declares fields that VersionedDuplicateFieldParent already has
 */
class VersionedDuplicateFieldChild extends VersionedDuplicateFieldParent implements TestOnly
{
    private static $table_name = 'DataQueryTest_VersionedDuplicateFieldChild';

    private static $db = [
        'Name' => 'Varchar',
        'IsActive' => 'Boolean',
        'Price' => 'Money',
    ];
}
