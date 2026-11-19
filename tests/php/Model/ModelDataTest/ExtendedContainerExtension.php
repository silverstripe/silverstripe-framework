<?php

namespace SilverStripe\Model\Tests\ModelDataTest;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Offers a method with the same name as one on {@link Failover}.
 */
class ExtendedContainerExtension extends Extension implements TestOnly
{
    public function testMethod()
    {
        return 'extension';
    }
}
