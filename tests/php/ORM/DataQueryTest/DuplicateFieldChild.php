<?php

namespace SilverStripe\ORM\Tests\DataQueryTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;

/**
 * Declares fields that DuplicateFieldParent already has, both directly and by applying the same extension again
 */
class DuplicateFieldChild extends DuplicateFieldParent implements TestOnly
{
    private static $table_name = 'DataQueryTest_DuplicateFieldChild';

    private static $db = [
        'Name' => 'Varchar',
        'IsActive' => 'Boolean',
        'Price' => 'Money',
    ];

    private static $has_one = [
        'Related' => ObjectC::class,
        'Owner' => DataObject::class,
    ];

    private static $extensions = [
        DuplicateFieldExtension::class,
    ];
}
