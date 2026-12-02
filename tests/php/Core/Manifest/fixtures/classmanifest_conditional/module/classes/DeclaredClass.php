<?php

namespace SilverStripe\Core\Tests\Manifest\ConditionalClasses;

if (!trait_exists(ExistingTrait::class)) {
    return;
}

class DeclaredClass extends BaseClass implements MarkerInterface
{
    use ExistingTrait;
}
