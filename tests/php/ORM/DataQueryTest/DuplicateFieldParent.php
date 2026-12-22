<?php

namespace SilverStripe\ORM\Tests\DataQueryTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;

class DuplicateFieldParent extends DuplicateFieldBase implements TestOnly
{
    private static $table_name = 'DataQueryTest_DuplicateFieldParent';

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
