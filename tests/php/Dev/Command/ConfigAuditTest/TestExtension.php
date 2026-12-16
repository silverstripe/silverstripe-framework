<?php

namespace SilverStripe\Dev\Tests\Command\ConfigAuditTest;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

class TestExtension extends Extension implements TestOnly
{
    private static $db = [
        'IsFeatured' => 'Boolean',
    ];
}
