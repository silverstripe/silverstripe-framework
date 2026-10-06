<?php

namespace SilverStripe\Core\Tests\Manifest\ConditionalClasses;

// The class must use the missing trait: if only the guard referenced it,
// PHP would bind the class at compile time and declare it after all
if (!trait_exists(MissingTrait::class)) {
    return;
}

class UndeclaredClass extends BaseClass implements MarkerInterface
{
    use MissingTrait;
}
