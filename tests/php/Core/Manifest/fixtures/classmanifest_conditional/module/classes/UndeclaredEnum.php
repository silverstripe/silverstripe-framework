<?php

namespace SilverStripe\Core\Tests\Manifest\ConditionalClasses;

if (!class_exists(MissingClass::class)) {
    return;
}

enum UndeclaredEnum
{
}
