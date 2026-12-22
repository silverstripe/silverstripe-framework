<?php

namespace SilverStripe\Model\Tests\ModelDataTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Model\ModelData;

class Failover extends ModelData implements TestOnly
{
    public function testMethod()
    {
        return 'failover';
    }

    protected function protectedMethod()
    {
        return 'protected';
    }

    private function getSecret()
    {
        return 'secret';
    }
}
