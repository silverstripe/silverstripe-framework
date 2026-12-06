<?php

namespace SilverStripe\ORM\Tests\DataQueryTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;

class DuplicateFieldBase extends DataObject implements TestOnly
{
    private static $table_name = 'DataQueryTest_DuplicateFieldBase';

    private static $db = [
        'Title' => 'Varchar',
    ];
}
