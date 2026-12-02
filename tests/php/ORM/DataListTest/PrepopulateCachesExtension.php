<?php

namespace SilverStripe\ORM\Tests\DataListTest;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Records the IDs that DataList::prepopulateCaches() passes to extensions.
 */
class PrepopulateCachesExtension extends Extension implements TestOnly
{
    public static array $ids = [];

    protected function onPrepopulateCaches(array $ids): void
    {
        PrepopulateCachesExtension::$ids = $ids;
    }
}
