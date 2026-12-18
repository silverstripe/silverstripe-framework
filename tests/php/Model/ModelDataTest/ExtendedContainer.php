<?php

namespace SilverStripe\Model\Tests\ModelDataTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Model\ModelData;

class ExtendedContainer extends ModelData implements TestOnly
{
    private static $extensions = [
        ExtendedContainerExtension::class,
    ];
}
