<?php

namespace SilverStripe\ORM\Tests\DataQueryTest;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

class DuplicateFieldExtension extends Extension implements TestOnly
{
    private static $db = [
        'IsFeatured' => 'Boolean',
    ];
}
