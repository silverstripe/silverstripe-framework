<?php

namespace SilverStripe\Model\Tests\ModelDataTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Model\ModelData;

/**
 * Counts how often the method table for this class is built.
 */
class CountingContainer extends ModelData implements TestOnly
{
    public static int $defineMethodsCalls = 0;

    public function defineMethods()
    {
        static::$defineMethodsCalls++;
        parent::defineMethods();
    }
}
