<?php

namespace SilverStripe\Forms\Tests\FormRequestHandlerTest;

use SilverStripe\Control\HTTPResponse;
use SilverStripe\Dev\TestOnly;
use SilverStripe\Forms\FormField;

class ActionAllowingField extends FormField implements TestOnly
{
    private static $allowed_actions = [
        'myFieldAction',
        'myHandlerOnlyMethod',
        'myFormOnlyMethod',
    ];

    public function myFieldAction(): HTTPResponse
    {
        return new HTTPResponse('field', 200);
    }

    public function myHandlerOnlyMethod(): HTTPResponse
    {
        return new HTTPResponse('field', 200);
    }

    public function myFormOnlyMethod(): HTTPResponse
    {
        return new HTTPResponse('field', 200);
    }
}
