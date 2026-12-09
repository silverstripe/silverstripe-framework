<?php

namespace SilverStripe\Security\Tests;

use SilverStripe\Forms\HiddenField;
use SilverStripe\Security\SecurityToken;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Forms\FieldList;

class SecurityTokenTest extends SapphireTest
{

    public function testIsEnabled()
    {
        $inst1 = SecurityToken::inst();
        $this->assertTrue($inst1->isEnabled());

        SecurityToken::disable();
        $inst2 = SecurityToken::inst();
        $this->assertFalse($inst2->isEnabled());

        SecurityToken::enable();
    }

    public function testEnableAndDisable()
    {
        $inst = SecurityToken::inst();
        $this->assertFalse($inst->check('randomvalue'));

        SecurityToken::disable();
        $inst = SecurityToken::inst();
        $this->assertTrue($inst->check('randomvalue'));

        SecurityToken::enable();
        $inst = SecurityToken::inst();
        $this->assertFalse($inst->check('randomvalue'));
    }

    public function testIsEnabledStatic()
    {
        $this->assertTrue(SecurityToken::is_enabled());

        SecurityToken::disable();
        $this->assertFalse(SecurityToken::is_enabled());

        SecurityToken::enable();
        $this->assertTrue(SecurityToken::is_enabled());
    }

    public function testInst()
    {
        $inst1 = SecurityToken::inst();
        $this->assertInstanceOf('SilverStripe\\Security\\SecurityToken', $inst1);
    }

    public function testInstReturnsSingleton()
    {
        $inst1 = SecurityToken::inst();
        $inst2 = SecurityToken::inst();
        $this->assertEquals($inst1, $inst2);
    }

    public function testCheck()
    {
        $t = new SecurityToken();

        $t->setValue(null);
        $this->assertFalse($t->check('invalidtoken'), 'Any token is invalid if no token is stored');

        $t->setValue(null);
        $this->assertFalse($t->check(null), 'NULL token is invalid if no token is stored');

        $t->setValue('mytoken');
        $this->assertFalse($t->check('invalidtoken'), 'Invalid token returns false');

        $t->setValue('mytoken');
        $this->assertTrue($t->check('mytoken'), 'Valid token returns true');
    }

    public function testReset()
    {
        $t = new SecurityToken();
        $initialValue = $t->getValue();
        $t->reset();

        $this->assertNotEquals($t->getValue(), $initialValue);
    }

    public function testCheckRequest()
    {
        $t = new SecurityToken();
        $n = $t->getName();

        $t->setValue(null);
        $r = new HTTPRequest('GET', 'dummy', [$n => 'invalidtoken']);
        $this->assertFalse($t->checkRequest($r), 'Any token is invalid if no token is stored');

        $t->setValue(null);
        $r = new HTTPRequest('GET', 'dummy', [$n => null]);
        $this->assertFalse($t->checkRequest($r), 'NULL token is invalid if no token is stored');

        $t->setValue('mytoken');
        $r = new HTTPRequest('GET', 'dummy', [$n => 'invalidtoken']);
        $this->assertFalse($t->checkRequest($r), 'Invalid token returns false');

        $t->setValue('mytoken');
        $r = new HTTPRequest('GET', 'dummy', [$n => 'mytoken']);
        $this->assertTrue($t->checkRequest($r), 'Valid token returns true');

        $t->setValue('mytoken');
        $r = new HTTPRequest('GET', 'dummy');
        $r->addHeader('X-Securityid', 'mytoken');
        $this->assertTrue($t->checkRequest($r), 'Valid token returns true');

        $t->setValue('mytoken');
        $r = new HTTPRequest('GET', 'dummy');
        $r->addHeader('X-Securityid', 'wrongtoken');
        $this->assertFalse($t->checkRequest($r), 'Valid token returns true');
    }

    public function testAddToUrl()
    {
        $t = new SecurityToken();

        $url = 'http://absolute.tld/action';
        $this->assertEquals(
            sprintf('%s?%s=%s', $url, $t->getName(), $t->getValue()),
            $t->addToUrl($url),
            'Urls without existing GET parameters'
        );

        $url = 'http://absolute.tld?getparam=1';
        $this->assertEquals(
            sprintf('%s&%s=%s', $url, $t->getName(), $t->getValue()),
            $t->addToUrl($url),
            'Urls with existing GET parameters'
        );
    }

    public function testUpdateFieldSet()
    {
        $fs = new FieldList();
        $t = new SecurityToken();
        $t->updateFieldSet($fs);
        $f = $fs->dataFieldByName($t->getName());

        $this->assertInstanceOf(HiddenField::class, $f);
        $this->assertEquals($f->getName(), $t->getName(), 'Name matches');
        $this->assertEquals($f->getValue(), $t->getValue(), 'Value matches');
    }

    public function testUpdateFieldSetDoesntAddTwice()
    {
        $fs = new FieldList();
        $t = new SecurityToken();
        $t->updateFieldSet($fs); // first
        $t->updateFieldSet($fs); // second
        $f = $fs->dataFieldByName($t->getName());

        $this->assertInstanceOf(HiddenField::class, $f);
        $this->assertEquals(1, $fs->count());
    }

    public function testUnnamedTokensCarrySameValue()
    {
        $t1 = new SecurityToken();
        $t2 = new SecurityToken();

        $this->assertEquals($t1->getName(), $t2->getName());
        $this->assertEquals($t1->getValue(), $t2->getValue());
    }

    public function testNamedTokensCarryDifferentValues()
    {
        $t1 = new SecurityToken('one');
        $t2 = new SecurityToken('two');

        $this->assertNotEquals($t1->getName(), $t2->getName());
        $this->assertNotEquals($t1->getValue(), $t2->getValue());
    }

    public function testCheckRefusesNumericallyEqualToken()
    {
        $t = new SecurityToken();
        $t->setValue('0e' . str_repeat('1', 38));
        $this->assertFalse($t->check('0e1'));
    }

    public function testCheckAcceptsExactNumericStringToken()
    {
        $t = new SecurityToken();
        $t->setValue('0e' . str_repeat('1', 38));
        $this->assertTrue($t->check('0e' . str_repeat('1', 38)));
    }

    public function testCheckRequestRefusesNumericallyEqualRequestVar()
    {
        $t = new SecurityToken();
        $t->setValue('0e' . str_repeat('1', 38));
        $r = new HTTPRequest('POST', 'dummy', [], [$t->getName() => '0e1']);
        $this->assertFalse($t->checkRequest($r));
    }

    public function testCheckRequestRefusesNumericallyEqualHeader()
    {
        $t = new SecurityToken();
        $t->setValue('0e' . str_repeat('1', 38));
        $r = new HTTPRequest('POST', 'dummy');
        $r->addHeader('X-Securityid', '0e1');
        $this->assertFalse($t->checkRequest($r));
    }

    public function testCheckRequestRefusesArrayRequestVar()
    {
        $t = new SecurityToken();
        $t->setValue('mytoken');
        $r = new HTTPRequest('POST', 'dummy', [], [$t->getName() => ['mytoken']]);
        $this->assertFalse($t->checkRequest($r));
    }
}
