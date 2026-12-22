<?php

namespace SilverStripe\ORM\Tests\DataQueryTest;

use SilverStripe\Dev\TestOnly;

class VersionedDuplicateFieldParent extends VersionedDuplicateFieldBase implements TestOnly
{
    private static $table_name = 'DataQueryTest_VersionedDuplicateFieldParent';

    private static $db = [
        'Name' => 'Varchar',
        'IsActive' => 'Boolean',
        'Price' => 'Money',
    ];
}
