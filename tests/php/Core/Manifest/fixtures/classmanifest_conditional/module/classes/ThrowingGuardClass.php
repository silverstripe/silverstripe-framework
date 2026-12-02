<?php

namespace SilverStripe\Core\Tests\Manifest\ConditionalClasses;

use LogicException;

if (!trait_exists(MissingTrait::class)) {
    throw new LogicException('MissingTrait is required');
}

class ThrowingGuardClass extends BaseClass
{
    use MissingTrait;
}
