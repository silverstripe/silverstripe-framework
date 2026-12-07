<?php

namespace SilverStripe\Forms\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse_Exception;
use SilverStripe\Control\Session;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\CompositeField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\FormAction;
use SilverStripe\Forms\FormRequestHandler;
use SilverStripe\Forms\PasswordField;
use SilverStripe\Forms\Validation\RequiredFieldsValidator;
use SilverStripe\Forms\Tests\FormRequestHandlerTest\ActionAllowingField;
use SilverStripe\Forms\Tests\FormRequestHandlerTest\TestForm;
use SilverStripe\Forms\Tests\FormRequestHandlerTest\TestFormRequestHandler;
use SilverStripe\Forms\Tests\FormTest\ChildFieldManagerField;
use SilverStripe\Forms\TextField;

class FormRequestHandlerTest extends SapphireTest
{
    public function testCallsActionOnFormHandler()
    {
        $form = new TestForm(
            Controller::curr(),
            'Form',
            new FieldList(),
            new FieldList(new FormAction('mySubmitOnFormHandler'))
        );
        $form->disableSecurityToken();
        $handler = new TestFormRequestHandler($form);
        $request = new HTTPRequest('POST', '/', null, ['action_mySubmitOnFormHandler' => 1]);
        $request->setSession(new Session([]));
        $response = $handler->httpSubmission($request);
        $this->assertFalse($response->isError());
    }

    public function testCallsActionOnForm()
    {
        $form = new TestForm(
            Controller::curr(),
            'Form',
            new FieldList(),
            new FieldList(new FormAction('mySubmitOnForm'))
        );
        $form->disableSecurityToken();
        $handler = new FormRequestHandler($form);
        $request = new HTTPRequest('POST', '/', null, ['action_mySubmitOnForm' => 1]);
        $request->setSession(new Session([]));
        $response = $handler->httpSubmission($request);
        $this->assertFalse($response->isError());
    }

    public static function provideActionQueryString(): array
    {
        return [
            'query string cannot empty a submitted field' => [
                'postVars' => ['Password' => 'posted'],
                'actionName' => 'action_mySubmitWithData?Password=',
                'expectedValid' => true,
                'expectedData' => ['Password' => 'posted'],
            ],
            'query string cannot override a submitted field' => [
                'postVars' => ['Password' => 'posted'],
                'actionName' => 'action_mySubmitWithData?Password=fromAction',
                'expectedValid' => true,
                'expectedData' => ['Password' => 'posted'],
            ],
            'empty query string value for a required field that was not submitted fails validation' => [
                'postVars' => [],
                'actionName' => 'action_mySubmitWithData?Password=',
                'expectedValid' => false,
                'expectedData' => [],
            ],
            'query string value for a field that was not submitted is validated' => [
                'postVars' => [],
                'actionName' => 'action_mySubmitWithData?Password=fromAction',
                'expectedValid' => true,
                'expectedData' => ['Password' => 'fromAction'],
            ],
            'query string adds a value that is not a field' => [
                'postVars' => ['Password' => 'posted'],
                'actionName' => 'action_mySubmitWithData?StateID=abc',
                'expectedValid' => true,
                'expectedData' => ['StateID' => 'abc', 'Password' => 'posted'],
            ],
        ];
    }

    #[DataProvider('provideActionQueryString')]
    public function testActionQueryString(
        array $postVars,
        string $actionName,
        bool $expectedValid,
        array $expectedData
    ): void {
        $form = new TestForm(
            Controller::curr(),
            'Form',
            new FieldList(new TextField('Password')),
            new FieldList(new FormAction('mySubmitWithData')),
            new RequiredFieldsValidator(['Password'])
        );
        $form->disableSecurityToken();
        $handler = new FormRequestHandler($form);
        $request = new HTTPRequest('POST', '/', null, [...$postVars, $actionName => 1]);
        $request->setSession(new Session([]));
        $response = $handler->httpSubmission($request);
        $data = json_decode((string) $response->getBody(), true) ?? [];
        $this->assertSame($expectedValid, $form->getValidator()->getResult()->isValid());
        $this->assertSame($expectedData, array_intersect_key($data, ['Password' => true, 'StateID' => true]));
    }

    public function testDoesNotDispatchToNonActionFormMethod()
    {
        // Regression test for a public Form method being callable as an action without being a declared action
        $form = new TestForm(
            Controller::curr(),
            'Form',
            new FieldList(),
            new FieldList(new FormAction('mySubmitOnForm'))
        );
        $form->disableSecurityToken();
        $handler = new FormRequestHandler($form);
        $request = new HTTPRequest('POST', '/', null, [
            'action_setTemplate' => 1,
            'MaliciousTemplate' => 'ftp://attacker.example/evil.ss',
        ]);
        $request->setSession(new Session([]));
        $statusCode = null;
        try {
            $handler->httpSubmission($request);
        } catch (HTTPResponse_Exception $e) {
            $statusCode = $e->getResponse()->getStatusCode();
        }
        $this->assertSame(403, $statusCode);
        $this->assertNull($form->getTemplate());
    }

    public static function provideHttpSubmissionWithFieldAllowedAction(): array
    {
        return [
            'action that only the field has runs on the field' => [
                'action' => 'myFieldAction',
                'expectedStatus' => 200,
            ],
            'field cannot allow a form request handler method' => [
                'action' => 'myHandlerOnlyMethod',
                'expectedStatus' => 403,
            ],
            'field cannot allow a form method' => [
                'action' => 'myFormOnlyMethod',
                'expectedStatus' => 403,
            ],
        ];
    }

    #[DataProvider('provideHttpSubmissionWithFieldAllowedAction')]
    public function testHttpSubmissionWithFieldAllowedAction(string $action, int $expectedStatus): void
    {
        $form = new TestForm(
            Controller::curr(),
            'Form',
            new FieldList(new ActionAllowingField('MyField')),
            new FieldList(new FormAction('mySubmitOnForm'))
        );
        $form->disableSecurityToken();
        $handler = new TestFormRequestHandler($form);
        $request = new HTTPRequest('POST', '/', null, ['action_' . $action => 1]);
        $request->setSession(new Session([]));
        try {
            $response = $handler->httpSubmission($request);
        } catch (HTTPResponse_Exception $e) {
            $response = $e->getResponse();
        }
        $this->assertSame($expectedStatus, $response->getStatusCode());
    }

    public function testHandleRequestDoesNotRunHandlerMethodAllowedByField(): void
    {
        $form = new TestForm(
            Controller::curr(),
            'Form',
            new FieldList(new ActionAllowingField('MyField')),
            new FieldList(new FormAction('mySubmitOnForm'))
        );
        $handler = new TestFormRequestHandler($form);
        $request = new HTTPRequest('GET', 'myHandlerOnlyMethod');
        $request->setSession(new Session([]));
        $response = $handler->handleRequest($request);
        $this->assertSame(403, $response->getStatusCode());
    }

    public static function provideHandleField(): array
    {
        return [
            'data field at top level' => [
                'fieldToRequest' => 'FieldOne',
            ],
            'data field inside a composite' => [
                'fieldToRequest' => 'FieldTwo',
            ],
            'field managed by a child field manager' => [
                'fieldToRequest' => 'FieldThree',
            ],
            'field that does not exist' => [
                'fieldToRequest' => 'NonExistantField',
            ],
        ];
    }

    #[DataProvider('provideHandleField')]
    public function testHandleField(string $fieldToRequest): void
    {
        $expectedFields = [
            'FieldOne' => new TextField('FieldOne'),
            'FieldTwo' => new TextField('FieldTwo'),
            'FieldThree' => new TextField('FieldThree'),
        ];
        $form = new TestForm(
            Controller::curr(),
            'Form',
            new FieldList([
                $expectedFields['FieldOne'],
                new CompositeField([
                    $expectedFields['FieldTwo'],
                    new ChildFieldManagerField([
                        $expectedFields['FieldThree'],
                    ]),
                ]),
            ]),
            new FieldList(new FormAction('mySubmitOnForm'))
        );
        $handler = new FormRequestHandler($form);
        $request = new HTTPRequest('GET', '');
        // Setting the param here mimics what happens during real request handling further up the chain
        $request->setRouteParams(['FieldName' => $fieldToRequest]);
        $this->assertSame($expectedFields[$fieldToRequest] ?? null, $handler->handleField($request));
    }
}
