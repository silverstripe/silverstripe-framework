<?php

namespace SilverStripe\ORM\Tests\DataQueryTest;

use SilverStripe\Dev\TestOnly;

/**
 * Declares a field that its sibling DuplicateFieldParent also declares
 */
class DuplicateFieldSibling extends DuplicateFieldBase implements TestOnly
{
    private static $table_name = 'DataQueryTest_DuplicateFieldSibling';

    private static $db = [
        'Name' => 'Varchar',
    ];
}
