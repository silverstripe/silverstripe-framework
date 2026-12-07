<?php

namespace SilverStripe\i18n\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Assets\Filesystem;
use SilverStripe\Core\Manifest\ModuleLoader;
use SilverStripe\Core\Manifest\ModuleManifest;
use SilverStripe\Core\Path;
use SilverStripe\Dev\Exceptions\ExpectedNoticeException;
use SilverStripe\Dev\Exceptions\ExpectedWarningException;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\i18n\i18n;
use SilverStripe\i18n\Messages\YamlWriter;
use SilverStripe\i18n\Tests\i18nTextCollectorTest\Collector;
use SilverStripe\i18n\Tests\i18nTextCollectorTest\i18nTextCollectorTestException;
use SilverStripe\i18n\TextCollection\i18nTextCollector;

class i18nTextCollectorTest extends SapphireTest
{
    use i18nTestManifest;

    /**
     * @var string
     */
    protected $alternateBaseSavePath = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setupManifest();

        $this->alternateBaseSavePath = TEMP_PATH . DIRECTORY_SEPARATOR . 'i18nTextCollectorTest_webroot';
        Filesystem::makeFolder($this->alternateBaseSavePath);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->alternateBaseSavePath ?? '')) {
            Filesystem::removeFolder($this->alternateBaseSavePath);
        }

        $this->tearDownManifest();
        parent::tearDown();
    }

    public function testConcatenationInEntityValues()
    {
        $c = i18nTextCollector::create();
        $module = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');

        $php = <<<PHP
_t(
'Test.CONCATENATED',
'Line 1 and ' .
'Line \'2\' and ' .
'Line "3"',

'Comment'
);

_t(
'Test.CONCATENATED2',
"Line \"4\" and " .
"Line 5");
PHP;
        $this->assertEquals(
            [
                'Test.CONCATENATED' => [
                    'default' => "Line 1 and Line '2' and Line \"3\"",
                    'comment' => 'Comment'
                ],
                'Test.CONCATENATED2' => "Line \"4\" and Line 5"
            ],
            $c->collectFromCode($php, null, $module)
        );
    }

    public function testCollectFromNewTemplateSyntaxUsingParserSubclass()
    {
        $this->enableErrorHandler();

        $c = i18nTextCollector::create();
        $c->setWarnOnEmptyDefault(false);
        $mymodule = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');

        $html = <<<SS
        <%t Test.SINGLEQUOTE 'Single Quote' %>
<%t i18nTestModule.NEWMETHODSIG "New _t method signature test" %>
<%t i18nTestModule.INJECTIONS_0 "Hello {name} {greeting}, and {goodbye}" name="Mark" greeting="welcome" goodbye="bye" %>
<%t i18nTestModule.INJECTIONS_1 "Hello {name} {greeting}, and {goodbye}" name="Paul" greeting="welcome" goodbye="cya" %>
<%t i18nTestModule.INJECTIONS_2 "Hello {name} {greeting}" is "context (ignored)" name="Steffen" greeting="Wilkommen" %>
<%t i18nTestModule.INJECTIONS_3 name="Cat" greeting='meow' goodbye="meow" %>
<%t i18nTestModule.INJECTIONS_4 name=\$absoluteBaseURL greeting=\$get_locale goodbye="global calls" %>
<%t i18nTestModule.INJECTIONS_9 "An item|{count} items" is "Test Pluralisation" count=4 %>
<%t SilverStripe\\TestModule\\i18nTestModule.INJECTIONS_10 "This string is namespaced" %>
<%t SilverStripe\\\\TestModule\\\\i18nTestModule.INJECTIONS_11 "Escaped namespaced string" %>
SS;
        $c->collectFromTemplate($html, null, $mymodule);

        $this->assertEquals(
            [
                'Test.SINGLEQUOTE' => 'Single Quote',
                'i18nTestModule.NEWMETHODSIG' => "New _t method signature test",
                'i18nTestModule.INJECTIONS_0' => "Hello {name} {greeting}, and {goodbye}",
                'i18nTestModule.INJECTIONS_1' => "Hello {name} {greeting}, and {goodbye}",
                'i18nTestModule.INJECTIONS_2' => [
                    'default' => "Hello {name} {greeting}",
                    'comment' => 'context (ignored)',
                ],
                'i18nTestModule.INJECTIONS_9' => [
                    'one' => 'An item',
                    'other' => '{count} items',
                    'comment' => 'Test Pluralisation'
                ],
                'SilverStripe\\TestModule\\i18nTestModule.INJECTIONS_10' => 'This string is namespaced',
                'SilverStripe\\TestModule\\i18nTestModule.INJECTIONS_11' => 'Escaped namespaced string'
            ],
            $c->collectFromTemplate($html, null, $mymodule)
        );

        // Test warning is raised on empty default
        $c->setWarnOnEmptyDefault(true);
        $this->expectException(ExpectedNoticeException::class);
        $this->expectExceptionMessage('Missing localisation default for key i18nTestModule.INJECTIONS_3');

        $c->collectFromTemplate($html, null, $mymodule);
    }

    public function testCollectFromTemplateSimple()
    {
        $c = i18nTextCollector::create();
        $mymodule = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');

        $html = <<<SS
<%t Test.SINGLEQUOTE 'Single Quote' %>
SS;
        $this->assertEquals(
            [ 'Test.SINGLEQUOTE' => 'Single Quote' ],
            $c->collectFromTemplate($html, null, $mymodule)
        );

        $html = <<<SS
<%t   Test.DOUBLEQUOTE "Double Quote and Spaces"    %>
SS;
        $this->assertEquals(
            [ 'Test.DOUBLEQUOTE' => "Double Quote and Spaces" ],
            $c->collectFromTemplate($html, null, $mymodule)
        );

        $html = <<<SS
<%t Test.NOSEMICOLON "No Semicolon" %>
SS;
        $this->assertEquals(
            [ 'Test.NOSEMICOLON' => "No Semicolon" ],
            $c->collectFromTemplate($html, null, $mymodule)
        );
    }

    public function testCollectFromTemplateAdvanced()
    {
        $this->enableErrorHandler();
        $c = i18nTextCollector::create();
        $c->setWarnOnEmptyDefault(false);
        $mymodule = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');

        $html = <<<SS
<%t Test.PRIOANDCOMMENT ' Prio and Value with "Double Quotes"' is 'Comment with "Double Quotes"' %>
SS;
        $this->assertEquals(
            [ 'Test.PRIOANDCOMMENT' => [
                'default' => ' Prio and Value with "Double Quotes"',
                'comment' => 'Comment with "Double Quotes"',
            ]],
            $c->collectFromTemplate($html, 'Test', $mymodule)
        );

        $html = <<<SS
<%t Test.PRIOANDCOMMENT " Prio and Value with 'Single Quotes'" is "Comment with 'Single Quotes'" %>
SS;
        $this->assertEquals(
            [ 'Test.PRIOANDCOMMENT' => [
                'default' => " Prio and Value with 'Single Quotes'",
                'comment' => "Comment with 'Single Quotes'",
            ]],
            $c->collectFromTemplate($html, 'Test', $mymodule)
        );

        // Test empty
        $html = <<<SS
<%t Test.PRIOANDCOMMENT %>
SS;
        $this->assertEquals(
            [],
            $c->collectFromTemplate($html, null, $mymodule)
        );

        // Test warning is raised on empty default
        $c->setWarnOnEmptyDefault(true);
        $this->expectException(ExpectedNoticeException::class);
        $this->expectExceptionMessage('Missing localisation default for key Test.PRIOANDCOMMENT');

        $c->collectFromTemplate($html, 'Test', $mymodule);
    }


    public function testCollectFromCodeSimple()
    {
        $c = i18nTextCollector::create();
        $mymodule = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');

        $php = <<<PHP
_t('Test.SINGLEQUOTE','Single Quote');
PHP;
        $this->assertEquals(
            [ 'Test.SINGLEQUOTE' => 'Single Quote' ],
            $c->collectFromCode($php, null, $mymodule)
        );

        $php = <<<PHP
_t(  "Test.DOUBLEQUOTE", "Double Quote and Spaces"   );
PHP;
        $this->assertEquals(
            [ 'Test.DOUBLEQUOTE' => "Double Quote and Spaces" ],
            $c->collectFromCode($php, null, $mymodule)
        );
    }

    public function testCollectFromCodeAdvanced()
    {
        $c = i18nTextCollector::create();
        $mymodule = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');

        $php = <<<PHP
_t(
	'Test.NEWLINES',
	'New Lines'
);
PHP;
        $this->assertEquals(
            [ 'Test.NEWLINES' => "New Lines" ],
            $c->collectFromCode($php, null, $mymodule)
        );

        $php = <<<PHP
_t(
	'Test.PRIOANDCOMMENT',
	' Value with "Double Quotes"',

	'Comment with "Double Quotes"'
);
PHP;
        $this->assertEquals(
            [
                'Test.PRIOANDCOMMENT' => [
                    'default' => ' Value with "Double Quotes"',
                    'comment' => 'Comment with "Double Quotes"',
                ]
            ],
            $c->collectFromCode($php, null, $mymodule)
        );

        $php = <<<PHP
_t(
	'Test.PRIOANDCOMMENT',
	" Value with 'Single Quotes'",

	"Comment with 'Single Quotes'"
);
PHP;
        $this->assertEquals(
            [ 'Test.PRIOANDCOMMENT' => [
                'default' => " Value with 'Single Quotes'",
                'comment' => "Comment with 'Single Quotes'"
            ] ],
            $c->collectFromCode($php, null, $mymodule)
        );

        $php = <<<PHP
_t(
	'Test.PRIOANDCOMMENT',
	'Value with \'Escaped Single Quotes\''
);
PHP;
        $this->assertEquals(
            [ 'Test.PRIOANDCOMMENT' => "Value with 'Escaped Single Quotes'" ],
            $c->collectFromCode($php, null, $mymodule)
        );

        $php = <<<PHP
_t(
	'Test.PRIOANDCOMMENT',
	"Doublequoted Value with 'Unescaped Single Quotes'"


);
PHP;
        $this->assertEquals(
            [ 'Test.PRIOANDCOMMENT' => "Doublequoted Value with 'Unescaped Single Quotes'"],
            $c->collectFromCode($php, null, $mymodule)
        );
    }

    public function testCollectFromCodeNamespace()
    {
        $c = i18nTextCollector::create();
        $mymodule = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');
        $php = <<<PHP
<?php
namespace SilverStripe\Framework\Core;

use SilverStripe\ORM\DataObject;

class MyClass extends Base implements SomeService {
    public function getNewLines(\$class) {
        if (
            !is_subclass_of(\$class, DataObject::class)
            || !Object::has_extension(\$class, \SilverStripe\Versioned\Versioned::class)
        ) {
            return null;
        }
        return _t(
            __CLASS__.'.NEWLINES',
            'New Lines'
        );
    }
    public function getAnotherString() {
        return _t(
            'SilverStripe\\\\Framework\\\\MyClass.ANOTHER_STRING',
            'Slash=\\\\, Quote=\\''
        );
    }
    public function getDoubleQuotedString() {
        return _t(
            "SilverStripe\\\\Framework\\\\MyClass.DOUBLE_STRING",
            "Slash=\\\\, Quote=\\""
        );
    }
    public function getMagicConstantStringFromSelf()
    {
        return _t(
            self::class . '.SELF_CLASS',
            'Self Class'
        );
    }
}
PHP;

        $this->assertEquals(
            [
                'SilverStripe\\Framework\\Core\\MyClass.NEWLINES' => "New Lines",
                'SilverStripe\\Framework\\MyClass.ANOTHER_STRING' => 'Slash=\\, Quote=\'',
                'SilverStripe\\Framework\\MyClass.DOUBLE_STRING' => 'Slash=\\, Quote="',
                'SilverStripe\\Framework\\Core\\MyClass.SELF_CLASS' => 'Self Class',
            ],
            $c->collectFromCode($php, null, $mymodule)
        );
    }

    public function testCollectFromClassSyntax()
    {
        $c = i18nTextCollector::create();
        $mymodule = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');
        $php = <<<PHP
        <?php
        namespace SilverStripe\Framework\Core;

        use SilverStripe\ORM\DataObject;
        use SilverStripe\Versioned\Versioned;
        use Some\Space\MyClass as AliasClass;
        use NoNamespaceClass;

        class MyClass extends Base implements SomeService {
            public function pointlessFunction1(\$class) {
                if (
                    !is_subclass_of(\$class, DataObject::class)
                    || !Object::has_extension(\$class, Versioned::class)
                ) {
                    return null;
                }
                return _t(
                    Versioned::class . '.OTHER_NAMESPACE',
                    'New Lines'
                );
            }
            public function pointlessFunction2() {
                return _t(
                    SameNamespaceClass::class . '.SAME_NAMESPACE',
                    'Slash=\\\\, Quote=\\''
                );
            }
            public function pointlessFunction3() {
                return _t(
                    AliasClass::class . ".ALIAS_CLASS",
                    "Slash=\\\\, Quote=\\""
                );
            }
            public function pointlessFunction4()
            {
                return _t(
                    NoNamespaceClass::class . '.NO_NAMESPACE',
                    'Self Class'
                );
            }
        }
        PHP;

        $this->assertEquals(
            [
                'SilverStripe\\Versioned\\Versioned.OTHER_NAMESPACE' => "New Lines",
                'SilverStripe\\Framework\\Core\\SameNamespaceClass.SAME_NAMESPACE' => 'Slash=\\, Quote=\'',
                'Some\\Space\\MyClass.ALIAS_CLASS' => 'Slash=\\, Quote="',
                'NoNamespaceClass.NO_NAMESPACE' => 'Self Class',
            ],
            $c->collectFromCode($php, null, $mymodule)
        );
    }

    public function testCollectFromTrait()
    {
        $c = i18nTextCollector::create();
        $mymodule = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');
        $php = <<<PHP
<?php
namespace SilverStripe\Framework\Core;

use SilverStripe\ORM\DataObject;

trait MyTrait {
    public function getNewLines(\$class) {
        if (
            !is_subclass_of(\$class, DataObject::class)
            || !Object::has_extension(\$class, \SilverStripe\Versioned\Versioned::class)
        ) {
            return null;
        }
        return _t(
            __TRAIT__.'.NEWLINES',
            'New Lines'
        );
    }
}
PHP;
        $this->assertEquals(
            [
                'SilverStripe\\Framework\\Core\\MyTrait.NEWLINES' => "New Lines",
            ],
            $c->collectFromCode($php, null, $mymodule)
        );
    }

    public function testNewlinesInEntityValues()
    {
        $c = i18nTextCollector::create();
        $mymodule = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');

        $php = <<<PHP
_t(
'Test.NEWLINESINGLEQUOTE',
'Line 1
Line 2'
);
PHP;

        $eol = PHP_EOL;
        $this->assertEquals(
            [ 'Test.NEWLINESINGLEQUOTE' => "Line 1{$eol}Line 2" ],
            $c->collectFromCode($php, null, $mymodule)
        );

        $php = <<<PHP
_t(
'Test.NEWLINEDOUBLEQUOTE',
"Line 1
Line 2"
);
PHP;
        $this->assertEquals(
            [ 'Test.NEWLINEDOUBLEQUOTE' => "Line 1{$eol}Line 2" ],
            $c->collectFromCode($php, null, $mymodule)
        );
    }

    /**
     * Test extracting entities from the new _t method signature
     */
    public function testCollectFromCodeNewSignature()
    {
        $this->enableErrorHandler();
        $c = i18nTextCollector::create();
        $c->setWarnOnEmptyDefault(false); // Disable warnings for tests
        $mymodule = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');

        $php = <<<PHP
_t('i18nTestModule.NEWMETHODSIG',"New _t method signature test");
_t('i18nTestModule.INJECTIONS2', "Hello {name} {greeting}. But it is late, {goodbye}",
	["name"=>"Paul", "greeting"=>"good you are here", "goodbye"=>"see you"]);
_t("i18nTestModule.INJECTIONS3", "Hello {name} {greeting}. But it is late, {goodbye}",
		"New context (this should be ignored)",
		["name"=>"Steffen", "greeting"=>"willkommen", "goodbye"=>"wiedersehen"]);
_t('i18nTestModule.INJECTIONS4', ["name"=>"Cat", "greeting"=>"meow", "goodbye"=>"meow"]);
_t('i18nTestModule.INJECTIONS6', "Hello {name} {greeting}. But it is late, {goodbye}",
	["name"=>"Paul", "greeting"=>"good you are here", "goodbye"=>"see you"]);
_t("i18nTestModule.INJECTIONS7", "Hello {name} {greeting}. But it is late, {goodbye}",
		"New context (this should be ignored)",
		["name"=>"Steffen", "greeting"=>"willkommen", "goodbye"=>"wiedersehen"]);
_t('i18nTestModule.INJECTIONS8', ["name"=>"Cat", "greeting"=>"meow", "goodbye"=>"meow"]);
_t('i18nTestModule.INJECTIONS9', "An item|{count} items", ['count' => 4], "Test Pluralisation");
PHP;

        $collectedTranslatables = $c->collectFromCode($php, null, $mymodule);

        $expectedArray = [
            'i18nTestModule.INJECTIONS2' => "Hello {name} {greeting}. But it is late, {goodbye}",
            'i18nTestModule.INJECTIONS3' => [
                'default' => "Hello {name} {greeting}. But it is late, {goodbye}",
                'comment' => 'New context (this should be ignored)'
            ],
            'i18nTestModule.INJECTIONS6' => "Hello {name} {greeting}. But it is late, {goodbye}",
            'i18nTestModule.INJECTIONS7' => [
                'default' => "Hello {name} {greeting}. But it is late, {goodbye}",
                'comment' => "New context (this should be ignored)",
            ],
            'i18nTestModule.INJECTIONS9' => [
                'one' => 'An item',
                'other' => '{count} items',
                'comment' => 'Test Pluralisation',
            ],
            'i18nTestModule.NEWMETHODSIG' => "New _t method signature test",
        ];
        $this->assertEquals($expectedArray, $collectedTranslatables);

        // Test warning is raised on empty default
        $this->expectException(ExpectedNoticeException::class);
        $this->expectExceptionMessage('Missing localisation default for key i18nTestModule.INJECTIONS4');

        $php = <<<PHP
_t('i18nTestModule.INJECTIONS4', ["name"=>"Cat", "greeting"=>"meow", "goodbye"=>"meow"]);
PHP;
        $c->setWarnOnEmptyDefault(true);
        $c->collectFromCode($php, null, $mymodule);
    }

    public function testUncollectableCode()
    {
        $c = i18nTextCollector::create();
        $mymodule = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');

        $php = <<<PHP
_t(static::class.'.KEY1', 'Default');
_t(parent::class.'.KEY1', 'Default');
_t('Collectable.KEY4', 'Default');
PHP;

        $collectedTranslatables = $c->collectFromCode($php, null, $mymodule);

        // Only one item is collectable
        $expectedArray = [ 'Collectable.KEY4' => 'Default' ];
        $this->assertEquals($expectedArray, $collectedTranslatables);
    }

    public function testCollectFromIncludedTemplates()
    {
        $c = i18nTextCollector::create();
        $c->setWarnOnEmptyDefault(false); // Disable warnings for tests
        $mymodule = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');

        $templateFilePath = $this->alternateBasePath . '/i18ntestmodule/templates/Layout/i18nTestModule.ss';
        $html = file_get_contents($templateFilePath ?? '');
        $matches = $c->collectFromTemplate($html, $templateFilePath, $mymodule);

        $this->assertArrayHasKey('i18nTestModule.ss.LAYOUTTEMPLATENONAMESPACE', $matches);
        $this->assertEquals(
            'Layout Template no namespace',
            $matches['i18nTestModule.ss.LAYOUTTEMPLATENONAMESPACE']
        );
        $this->assertArrayHasKey('i18nTestModule.ss.REPLACEMENTNONAMESPACE', $matches);
        $this->assertEquals(
            'My replacement no namespace: {replacement}',
            $matches['i18nTestModule.ss.REPLACEMENTNONAMESPACE']
        );
        $this->assertArrayHasKey('i18nTestModule.LAYOUTTEMPLATE', $matches);
        $this->assertEquals(
            'Layout Template',
            $matches['i18nTestModule.LAYOUTTEMPLATE']
        );
        $this->assertArrayHasKey('i18nTestModule.REPLACEMENTNAMESPACE', $matches);
        $this->assertEquals(
            'My replacement: {replacement}',
            $matches['i18nTestModule.REPLACEMENTNAMESPACE']
        );

        // Includes should not automatically inject translations into parent templates
        $this->assertArrayNotHasKey('i18nTestModule.WITHNAMESPACE', $matches);
        $this->assertArrayNotHasKey('i18nTestModuleInclude_ss.NONAMESPACE', $matches);
        $this->assertArrayNotHasKey('i18nTestModuleInclude_ss.REPLACEMENTINCLUDENAMESPACE', $matches);
        $this->assertArrayNotHasKey('i18nTestModuleInclude_ss.REPLACEMENTINCLUDENONAMESPACE', $matches);
    }

    public function testCollectMergesWithExisting()
    {
        $c = i18nTextCollector::create();
        $c->setWarnOnEmptyDefault(false);
        $c->setWriter(new YamlWriter());
        $c->basePath = $this->alternateBasePath;
        $c->baseSavePath = $this->alternateBaseSavePath;

        $entitiesByModule = $c->collect(null, true /* merge */);
        $this->assertArrayHasKey(
            'i18nTestModule.ENTITY',
            $entitiesByModule['i18ntestmodule'],
            'Retains existing entities'
        );
        $this->assertArrayHasKey(
            'i18nTestModule.NEWENTITY',
            $entitiesByModule['i18ntestmodule'],
            'Adds new entities'
        );

        // Test cross-module strings are set correctly
        $this->assertArrayHasKey(
            'i18nProviderClass.OTHER_MODULE',
            $entitiesByModule['i18ntestmodule']
        );
        $this->assertEquals(
            [
                'comment' => 'Test string in another module',
                'default' => 'i18ntestmodule string defined in i18nothermodule',
            ],
            $entitiesByModule['i18ntestmodule']['i18nProviderClass.OTHER_MODULE']
        );
    }

    public function testCollectFromFilesystemAndWriteMasterTables()
    {
        i18n::set_locale('en_US');  //set the locale to the US locale expected in the asserts
        i18n::config()->set('default_locale', 'en_US');
        i18n::config()->set('missing_default_warning', false);

        $c = i18nTextCollector::create();
        $c->setWarnOnEmptyDefault(false);
        $c->setWriter(new YamlWriter());
        $c->basePath = $this->alternateBasePath;
        $c->baseSavePath = $this->alternateBaseSavePath;

        $c->run();

        // i18ntestmodule
        $moduleLangFile = "{$this->alternateBaseSavePath}/i18ntestmodule/lang/" . $c->getDefaultLocale() . '.yml';
        $this->assertTrue(
            file_exists($moduleLangFile ?? ''),
            'Master language file can be written to modules /lang folder'
        );

        $moduleLangFileContent = file_get_contents($moduleLangFile ?? '');
        $this->assertStringContainsString(
            "    ADDITION: Addition\n",
            $moduleLangFileContent
        );
        $this->assertStringContainsString(
            "    ENTITY: 'Entity with \"Double Quotes\"'\n",
            $moduleLangFileContent
        );
        $this->assertStringContainsString(
            "    MAINTEMPLATE: 'Main Template'\n",
            $moduleLangFileContent
        );
        $this->assertStringContainsString(
            "    OTHERENTITY: 'Other Entity'\n",
            $moduleLangFileContent
        );
        $this->assertStringContainsString(
            "    WITHNAMESPACE: 'Include Entity with Namespace'\n",
            $moduleLangFileContent
        );
        $this->assertStringContainsString(
            "    NONAMESPACE: 'Include Entity without Namespace'\n",
            $moduleLangFileContent
        );

        // i18nothermodule
        $otherModuleLangFile = "{$this->alternateBaseSavePath}/i18nothermodule/lang/" . $c->getDefaultLocale() . '.yml';
        $this->assertTrue(
            file_exists($otherModuleLangFile ?? ''),
            'Master language file can be written to modules /lang folder'
        );
        $otherModuleLangFileContent = file_get_contents($otherModuleLangFile ?? '');
        $this->assertStringContainsString(
            "    ENTITY: 'Other Module Entity'\n",
            $otherModuleLangFileContent
        );
        $this->assertStringContainsString(
            "    MAINTEMPLATE: 'Main Template Other Module'\n",
            $otherModuleLangFileContent
        );
    }

    public function testCollectFromEntityProvidersInCustomObject()
    {
        // note: Disable _fakewebroot manifest for this test
        $this->popManifests();

        $c = i18nTextCollector::create();

        // Collect from MyObject.php
        $filePath = __DIR__ . '/i18nTest/MyObject.php';
        $matches = $c->collectFromEntityProviders($filePath);
        $this->assertEquals(
            [
                'SilverStripe\Admin\LeftAndMain.OTHER_TITLE' => [
                    'default' => 'Other title',
                    'module' => 'admin',
                ],
                'SilverStripe\i18n\Tests\i18nTest\MyObject.PLURALNAME' => 'My Objects',
                'SilverStripe\i18n\Tests\i18nTest\MyObject.PLURALS' => [
                    'one' => 'A My Object',
                    'other' => '{count} My Objects',
                ],
                'SilverStripe\i18n\Tests\i18nTest\MyObject.SINGULARNAME' => 'My Object',
                'SilverStripe\i18n\Tests\i18nTest\MyObject.CLASS_DESCRIPTION' => 'A class that represents objects',
            ],
            $matches
        );
    }

    public function testCollectFromAnonymousMethod()
    {
        $c = i18nTextCollector::create();
        $mymodule = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');
        $php = <<<PHP
<?php
namespace SilverStripe\Framework\Core;

class MyClass
{
    public function getNewLines(\$class) {
        Deprecation::withSuppressedNotice(function () {
            \$this->someMethod(_t(
                MyClass::class . '.SOMETHING_A',
                'something a',
            ));
        });
    }

    public function getNewLinesWithSomething(\$class, \$something) {
        Deprecation::withSuppressedNotice(function () use (\$something) {
            \$this->someMethod(_t(
                MyClass::class . '.SOMETHING_B',
                'something {something}',
                ['something' => \$something]
            ));
        });
    }

    public function getNewLinesWithSomething(\$class, \$something) {
        Deprecation::withSuppressedNotice(function (
            \$myparam
        ) use (\$something) {
            \$this->someMethod(_t(
                MyClass::class . '.SOMETHING_C',
                'something {something} {myparam}',
                ['something' => \$something, 'myparam' => \$myparam]
            ));
        });
    }
}
PHP;
        $this->assertEquals(
            [
                'SilverStripe\\Framework\\Core\\MyClass.SOMETHING_A' => "something a",
                'SilverStripe\\Framework\\Core\\MyClass.SOMETHING_B' => "something {something}",
                'SilverStripe\\Framework\\Core\\MyClass.SOMETHING_C' => "something {something} {myparam}",
            ],
            $c->collectFromCode($php, null, $mymodule)
        );
    }

    public function testCollectFromEntityProvidersInWebRoot()
    {
        // Collect from i18nProviderClass
        $c = i18nTextCollector::create();
        $c->setWarnOnEmptyDefault(false);
        $c->setWriter(new YamlWriter());
        $c->basePath = $this->alternateBasePath;
        $c->baseSavePath = $this->alternateBaseSavePath;
        $entitiesByModule = $c->collect(null, false);
        $this->assertEquals(
            [
                'comment' => 'Plural forms for the test class',
                'one' => 'A class',
                'other' => '{count} classes',
            ],
            $entitiesByModule['i18nothermodule']['i18nProviderClass.PLURALS']
        );
        $this->assertEquals(
            'My Provider Class',
            $entitiesByModule['i18nothermodule']['i18nProviderClass.TITLE']
        );
        $this->assertEquals(
            [
                'comment' => 'Test string in another module',
                'default' => 'i18ntestmodule string defined in i18nothermodule',
            ],
            $entitiesByModule['i18ntestmodule']['i18nProviderClass.OTHER_MODULE']
        );
    }

    public function testCollectFromORM()
    {
        // note: Disable _fakewebroot manifest for this test
        $this->popManifests();

        $c = i18nTextCollector::create();

        // Collect from MyObject.php
        $filePath = __DIR__ . '/i18nTest/TestDataObject.php';
        $matches = $c->collectFromORM($filePath);
        $this->assertEquals(
            [
                'SilverStripe\i18n\Tests\i18nTest\TestDataObject.db_MyProperty' => 'My property',
                'SilverStripe\i18n\Tests\i18nTest\TestDataObject.db_MyUntranslatedProperty' => 'My untranslated property',
                'SilverStripe\i18n\Tests\i18nTest\TestDataObject.has_one_HasOneRelation' => 'Has one relation',
                'SilverStripe\i18n\Tests\i18nTest\TestDataObject.has_many_HasManyRelation' => 'Has many relation',
                'SilverStripe\i18n\Tests\i18nTest\TestDataObject.many_many_ManyManyRelation' => 'Many many relation',
            ],
            $matches
        );
    }

    public function testCollectFromTheme()
    {
        // create new module manifest only containing the test theme
        $moduleManifest = new ModuleManifest($this->alternateBasePath);
        $moduleManifest->addModule(Path::join($this->alternateBasePath, 'themes', 'testtheme1'));
        $this->pushModuleManifest($moduleManifest);

        $c = i18nTextCollector::create();
        $entities = $c->collect();

        $this->assertArrayHasKey('testtheme1', $entities);

        $this->assertEquals(
            [
                'i18nTestTheme1.LAYOUTTEMPLATE' => 'Theme1 Layout Template',
                'i18nTestTheme1.MAINTEMPLATE' => 'Theme1 Main Template',
                'i18nTestTheme1.ss.LAYOUTTEMPLATENONAMESPACE' => 'Theme1 Layout Template no namespace',
                'i18nTestTheme1.ss.REPLACEMENTNONAMESPACE' => 'Theme1 My replacement no namespace: {replacement}',
                'i18nTestTheme1Include.REPLACEMENTINCLUDENAMESPACE' => 'Theme1 My include replacement: {replacement}',
                'i18nTestTheme1Include.WITHNAMESPACE' => 'Theme1 Include Entity with Namespace',
                'i18nTestTheme1Include.ss.NONAMESPACE' => 'Theme1 Include Entity without Namespace',
                'i18nTestTheme1Include.ss.REPLACEMENTINCLUDENONAMESPACE' => 'Theme1 My include replacement no namespace: {replacement}',
                'i18nTestTheme1.REPLACEMENTNAMESPACE' => 'Theme1 My replacement: {replacement}',
            ],
            $entities['testtheme1']
        );
    }

    /**
     * Test that duplicate keys are resolved to the appropriate modules
     */
    public function testResolveDuplicates()
    {
        $collector = new Collector();

        // Dummy data as collected
        $data1 = [
            'i18ntestmodule' => [
                'i18nTestModule.PLURALNAME' => 'Data Objects',
                'i18nTestModule.SINGULARNAME' => 'Data Object',
            ],
            'mymodule' => [
                'i18nTestModule.PLURALNAME' => 'Ignored String',
                'i18nTestModule.STREETNAME' => 'Shortland Street',
            ],
        ];
        $expected = [
            'i18ntestmodule' => [
                'i18nTestModule.PLURALNAME' => 'Data Objects',
                'i18nTestModule.SINGULARNAME' => 'Data Object',
            ],
            'mymodule' => [
                // Removed PLURALNAME because this key doesn't exist in i18ntestmodule strings
                'i18nTestModule.STREETNAME' => 'Shortland Street'
            ]
        ];

        $resolved = $collector->resolveDuplicateConflicts_Test($data1);
        $this->assertEquals($expected, $resolved);

        // Test getConflicts
        $data2 = [
            'module1' => [
                'i18ntestmodule.ONE' => 'One',
                'i18ntestmodule.TWO' => 'Two',
                'i18ntestmodule.THREE' => 'Three',
            ],
            'module2' => [
                'i18ntestmodule.THREE' => 'Three',
            ],
            'module3' => [
                'i18ntestmodule.TWO' => 'Two',
                'i18ntestmodule.THREE' => 'Three',
            ],
        ];
        $conflictsA = $collector->getConflicts_Test($data2);
        sort($conflictsA);
        $this->assertEquals(
            ['i18ntestmodule.THREE', 'i18ntestmodule.TWO'],
            $conflictsA
        );

        // Removing module3 should remove a conflict
        unset($data2['module3']);
        $conflictsB = $collector->getConflicts_Test($data2);
        $this->assertEquals(
            ['i18ntestmodule.THREE'],
            $conflictsB
        );
    }

    /**
     * Test ability for textcollector to detect modules
     */
    public function testModuleDetection()
    {
        $collector = new Collector();
        $modules = ModuleLoader::inst()->getManifest()->getModules();
        $this->assertEquals(
            [
                'i18nnonstandardmodule',
                'i18nothermodule',
                'i18ntestmodule',
            ],
            array_keys($modules ?? [])
        );

        $this->assertEquals('i18ntestmodule', $collector->findModuleForClass_Test('i18nTestNamespacedClass'));
        $this->assertEquals(
            'i18ntestmodule',
            $collector->findModuleForClass_Test('i18nTest\\i18nTestNamespacedClass')
        );
        $this->assertEquals('i18ntestmodule', $collector->findModuleForClass_Test('i18nTestSubModule'));
    }

    /**
     * Test that text collector can detect module file lists properly
     */
    public function testModuleFileList()
    {
        $collector = new Collector();
        $collector->basePath = $this->alternateBasePath;
        $collector->baseSavePath = $this->alternateBaseSavePath;

        // Non-standard modules can't be safely filtered, so just index everything
        $nonStandardFiles = $collector->getFileListForModule_Test('i18nnonstandardmodule');
        $nonStandardRoot = $this->alternateBasePath . '/i18nnonstandardmodule';
        $this->assertEquals(3, count($nonStandardFiles ?? []));
        $this->assertArrayHasKey("{$nonStandardRoot}/_config.php", $nonStandardFiles);
        $this->assertArrayHasKey("{$nonStandardRoot}/phpfile.php", $nonStandardFiles);
        $this->assertArrayHasKey("{$nonStandardRoot}/template.ss", $nonStandardFiles);

        // Normal module should have predictable dir structure
        $testFiles = $collector->getFileListForModule_Test('i18ntestmodule');
        $testRoot = $this->alternateBasePath . '/i18ntestmodule';
        $this->assertEquals(7, count($testFiles ?? []));
        // Code in code folder is detected
        $this->assertArrayHasKey("{$testRoot}/code/i18nTestModule.php", $testFiles);
        $this->assertArrayHasKey("{$testRoot}/code/subfolder/_config.php", $testFiles);
        $this->assertArrayHasKey("{$testRoot}/code/subfolder/i18nTestSubModule.php", $testFiles);
        $this->assertArrayHasKey("{$testRoot}/code/subfolder/i18nTestNamespacedClass.php", $testFiles);
        // Templates in templates folder is detected
        $this->assertArrayHasKey("{$testRoot}/templates/Includes/i18nTestModuleInclude.ss", $testFiles);
        $this->assertArrayHasKey("{$testRoot}/templates/Layout/i18nTestModule.ss", $testFiles);
        $this->assertArrayHasKey("{$testRoot}/templates/i18nTestModule.ss", $testFiles);

        // Standard modules with code in odd places should only have code in those directories detected
        $otherFiles = $collector->getFileListForModule_Test('i18nothermodule');
        $otherRoot = $this->alternateBasePath . '/i18nothermodule';
        $this->assertEquals(4, count($otherFiles ?? []));
        // Only detect well-behaved files
        $this->assertArrayHasKey("{$otherRoot}/code/i18nOtherModule.php", $otherFiles);
        $this->assertArrayHasKey("{$otherRoot}/code/i18nProviderClass.php", $otherFiles);
        $this->assertArrayHasKey("{$otherRoot}/code/i18nTestModuleDecorator.php", $otherFiles);
        $this->assertArrayHasKey("{$otherRoot}/templates/i18nOtherModule.ss", $otherFiles);
    }

    public function testItCanCollectVariables()
    {
        $c = i18nTextCollector::create();
        $mymodule = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');

        $php = <<<'PHP'
        $zeroval = "0"; // it can collect "falsy" values
        $concatagain = "t";;;; // lots of semicolons shouldn't cause any issue
        $concatagain .= "est";
        $concatdouble = "t" . "est" . "";
        $concat = 't' . 'e' . 's'
            . 't' ; // we can use concatenation for readibility
        $str = 'wrong';
        $str = 'test'; // value can be overwritten later
        _t('TestEntity.ZEROVAL', $zeroval);
        _t('TestEntity.CONCATAGAIN', $concatagain);
        _t('TestEntity.CONCATDBLKEY', $concatdouble);
        _t('TestEntity.CONCATKEY', $concat);
        _t('TestEntity.VARKEY', $str);
        _t('TestEntity.REGULARKEY', 'test');
PHP;

        $collectedTranslatables = $c->collectFromCode($php, null, $mymodule);
        $this->assertEquals([
            'TestEntity.ZEROVAL' => "0",
            'TestEntity.CONCATAGAIN' => "test",
            'TestEntity.CONCATDBLKEY' => "test",
            'TestEntity.CONCATKEY' => "test",
            'TestEntity.VARKEY' => "test",
            'TestEntity.REGULARKEY' => "test",
        ], $collectedTranslatables);
    }

    public function testItCanUseVariableAsContext()
    {
        $c = i18nTextCollector::create();
        $mymodule = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');

        $php = <<<'PHP'
        $args = ['type' => 'var'];
        _t('TestEntity.VARCONTEXT', 'test {type}', $args);
        _t('TestEntity.VARIADICCONTEXT', 'test {type}', ...$args);
        _t('TestEntity.REGULARCONTEXT', 'test {type}', ['type' => 'var']);
PHP;

        $collectedTranslatables = $c->collectFromCode($php, null, $mymodule);
        $this->assertEquals([
            'TestEntity.VARCONTEXT' => "test {type}",
            'TestEntity.VARIADICCONTEXT' => "test {type}",
            'TestEntity.REGULARCONTEXT' => "test {type}",
        ], $collectedTranslatables);
    }

    public function testDoesNotCollectInvalidKeys()
    {
        // From the code below this will previously collect `'.' => 'generic'`
        // Code was added to i18nTextCollector::collectFromCode() to ignore keys
        // that end with "."
        $c = i18nTextCollector::create();
        $mymodule = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');
        $php = <<<'PHP'
        $data = [
            $foo,
            static::get_something($foo),
            'generic'
        ];
        _t(
            __CLASS__ . '.' . ucfirst($foo) . 'Type',
            $hello[$foo]
        );
        PHP;
        $collectedTranslatables = $c->collectFromCode($php, null, $mymodule);
        $this->assertEmpty($collectedTranslatables);
    }

    public static function provideCollectFromCode(): array
    {
        return [
            'comments and strings are ignored' => [
                'php' => <<<'PHP'
                // _t('Test.LINECOMMENT', 'Line comment');
                /* _t('Test.BLOCKCOMMENT', 'Block comment'); */
                $text = "_t('Test.INSTRING', 'In string')";
                _t('Test.REAL', 'Real');
                PHP,
                'expected' => [
                    'Test.REAL' => 'Real',
                ],
            ],
            'static calls to i18n::_t()' => [
                'php' => <<<'PHP'
                <?php
                namespace App;
                use SilverStripe\i18n\i18n;
                class Foo {
                    public function bar() {
                        i18n::_t('Test.STATIC', 'Static call');
                        \SilverStripe\i18n\i18n::_t('Test.STATICFQ', 'Static call fully qualified');
                    }
                }
                PHP,
                'expected' => [
                    'Test.STATIC' => 'Static call',
                    'Test.STATICFQ' => 'Static call fully qualified',
                ],
            ],
            'other function name forms' => [
                'php' => <<<'PHP'
                \_t('Test.FQFUNCTION', 'Fully qualified function');
                _T('Test.UPPERCASE', 'Upper case function');
                PHP,
                'expected' => [
                    'Test.FQFUNCTION' => 'Fully qualified function',
                    'Test.UPPERCASE' => 'Upper case function',
                ],
            ],
            'methods named _t on other classes are ignored' => [
                'php' => <<<'PHP'
                $this->_t('Test.METHOD', 'Method call');
                $obj?->_t('Test.NULLSAFE', 'Nullsafe method call');
                Other::_t('Test.OTHERCLASS', 'Other class');
                PHP,
                'expected' => [],
            ],
            'class name inside a trait is not known' => [
                'php' => <<<'PHP'
                <?php
                namespace SilverStripe\Framework\Core;
                trait MyTrait {
                    public function a() { return _t(__CLASS__ . '.MAGIC', 'Magic class'); }
                    public function b() { return _t(self::class . '.SELF', 'Self class'); }
                    public function c() { return _t(MyTrait::class . '.NAMED', 'Named trait'); }
                }
                PHP,
                'expected' => [
                    'SilverStripe\Framework\Core\MyTrait.NAMED' => 'Named trait',
                ],
            ],
            'class name inside an anonymous class is not known' => [
                'php' => <<<'PHP'
                <?php
                namespace App;
                class Outer {
                    public function a() {
                        return new class {
                            public function b() { return _t(__CLASS__ . '.ANON', 'Anonymous'); }
                        };
                    }
                    public function c() { return _t(__CLASS__ . '.AFTERANON', 'After anonymous'); }
                }
                PHP,
                'expected' => [
                    'App\Outer.AFTERANON' => 'After anonymous',
                ],
            ],
            'multiple classes in one file' => [
                'php' => <<<'PHP'
                <?php
                namespace App;
                class First {
                    public function a() { return _t(__CLASS__ . '.FIRST', 'First'); }
                }
                class Second {
                    public function a() { return _t(__CLASS__ . '.SECOND', 'Second'); }
                }
                PHP,
                'expected' => [
                    'App\First.FIRST' => 'First',
                    'App\Second.SECOND' => 'Second',
                ],
            ],
            'complex injection and comment arguments' => [
                'php' => <<<'PHP'
                <?php
                namespace App;
                class Foo {
                    public function a($x) {
                        return _t(Foo::class . '.NESTEDARRAY', 'Nested {a} {b}', ['a' => $x['a'], 'b' => $x['b']]);
                    }
                    public function b($x) {
                        return _t(Foo::class . '.FUNCTIONCALL', 'Count {count} {list}', array('count' => sizeof($x), 'list' => $x));
                    }
                    public function c() {
                        return _t(Foo::class . '.STATICCLASS', 'Class {class}', ['class' => static::class], sprintf('%s', static::class));
                    }
                }
                PHP,
                'expected' => [
                    'App\Foo.FUNCTIONCALL' => 'Count {count} {list}',
                    'App\Foo.NESTEDARRAY' => 'Nested {a} {b}',
                    'App\Foo.STATICCLASS' => 'Class {class}',
                ],
            ],
            'comment after an injection variable' => [
                'php' => <<<'PHP'
                $args = ['name' => $name];
                _t('Test.VARINJECTION', 'Hello {name}', $args, 'Greeting');
                PHP,
                'expected' => [
                    'Test.VARINJECTION' => [
                        'default' => 'Hello {name}',
                        'comment' => 'Greeting',
                    ],
                ],
            ],
            'expression that errors when evaluated' => [
                'php' => <<<'PHP'
                $unit = 'kb';
                _t('Test.BADEXPRESSION', 'Size', $unit / 1024);
                PHP,
                'expected' => [
                    'Test.BADEXPRESSION' => 'Size',
                ],
            ],
            'file with a shebang line' => [
                'php' => <<<'PHP'
                #!/usr/bin/env php
                <?php
                _t('Test.SHEBANG', 'Shebang');
                PHP,
                'expected' => [
                    'Test.SHEBANG' => 'Shebang',
                ],
            ],
            'file that starts with HTML' => [
                'php' => <<<'PHP'
                <!DOCTYPE html>
                <p><?php echo _t('Test.HTMLFIRST', 'HTML first'); ?></p>
                <p><?= _t('Test.SHORTECHO', 'Short echo') ?></p>
                PHP,
                'expected' => [
                    'Test.HTMLFIRST' => 'HTML first',
                    'Test.SHORTECHO' => 'Short echo',
                ],
            ],
            'heredoc and nowdoc' => [
                'php' => <<<'PHP'
                _t('Test.HEREDOC', <<<TXT
                Heredoc text
                TXT);
                _t('Test.NOWDOC', <<<'TXT'
                Nowdoc text
                TXT);
                PHP,
                'expected' => [
                    'Test.HEREDOC' => 'Heredoc text',
                    'Test.NOWDOC' => 'Nowdoc text',
                ],
            ],
            'variables are scoped to their function' => [
                'php' => <<<'PHP'
                <?php
                class Foo {
                    public function a() {
                        $text = 'From a';
                        return _t('Test.SAMEMETHOD', $text);
                    }
                    public function b() {
                        return _t('Test.OTHERMETHOD', $text);
                    }
                    public function c() {
                        $text = 'From c';
                        return function () use ($text) {
                            return _t('Test.CLOSUREUSE', $text);
                        };
                    }
                }
                PHP,
                'expected' => [
                    'Test.CLOSUREUSE' => 'From c',
                    'Test.SAMEMETHOD' => 'From a',
                ],
            ],
            'variable reassigned to an unknown value' => [
                'php' => <<<'PHP'
                $text = 'Original';
                $text = getText();
                _t('Test.REASSIGNED', $text);
                PHP,
                'expected' => [],
            ],
            'variable as key' => [
                'php' => <<<'PHP'
                $key = 'Test.VARIABLEKEY';
                _t($key, 'Variable key');
                PHP,
                'expected' => [
                    'Test.VARIABLEKEY' => 'Variable key',
                ],
            ],
        ];
    }

    #[DataProvider('provideCollectFromCode')]
    public function testCollectFromCode(string $php, array $expected): void
    {
        $c = i18nTextCollector::create();
        $c->setWarnOnEmptyDefault(false);
        $mymodule = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');
        $this->assertEquals($expected, $c->collectFromCode($php, null, $mymodule));
    }

    public static function provideCollectFromCodeInvalidKey(): array
    {
        return [
            'empty key' => [
                'php' => "_t('', 'Default');",
                'key' => '',
            ],
            'no entity name' => [
                'php' => "_t('Test.', 'Default');",
                'key' => 'Test.',
            ],
            'no class name' => [
                'php' => "_t('.KEY', 'Default');",
                'key' => '.KEY',
            ],
            '__TRAIT__ outside of a trait' => [
                'php' => <<<'PHP'
                <?php
                namespace SilverStripe\Framework\Core;
                class MyClass {
                    public function getNewLines() {
                        return _t(__TRAIT__ . '.NEWLINES', 'New Lines');
                    }
                }
                PHP,
                'key' => '.NEWLINES',
            ],
        ];
    }

    #[DataProvider('provideCollectFromCodeInvalidKey')]
    public function testCollectFromCodeInvalidKey(string $php, string $key): void
    {
        $this->enableErrorHandler();
        $c = i18nTextCollector::create();
        $mymodule = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');
        $this->expectException(ExpectedWarningException::class);
        $this->expectExceptionMessage("Invalid localisation key \"{$key}\" in MyFile.php");
        $c->collectFromCode($php, 'MyFile.php', $mymodule);
    }

    public function testCollectFromCodeSyntaxError(): void
    {
        $this->enableErrorHandler();
        $c = i18nTextCollector::create();
        $mymodule = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');
        $php = <<<'PHP'
        _t('Test.BEFOREERROR', 'Before error');
        function (
        PHP;
        $this->expectException(ExpectedWarningException::class);
        $this->expectExceptionMessage('Could not parse');
        $c->collectFromCode($php, 'MyFile.php', $mymodule);
    }

    public function testCollectFromCodeCallVariants()
    {
        $c = i18nTextCollector::create();
        $mymodule = ModuleLoader::inst()->getManifest()->getModule('i18ntestmodule');
        $php = "_t ('Test.SPACE', 'Space');\n"
            . "_t\t('Test.TAB', 'Tab');\n"
            . "_t\n('Test.NEWLINE', 'New line');\n";
        $this->assertEquals(
            [
                'Test.NEWLINE' => 'New line',
                'Test.SPACE' => 'Space',
                'Test.TAB' => 'Tab',
            ],
            $c->collectFromCode($php, null, $mymodule)
        );
    }

    public function testCollectFromORMMissingParentClass()
    {
        $c = i18nTextCollector::create();
        $filePath = Path::join($this->alternateBasePath, 'i18ntestmodule', 'tests', 'i18nMissingParentClass.php');
        $this->assertSame([], $c->collectFromORM($filePath));
    }

    public function testCollectFromEntityProvidersMissingParentClass()
    {
        $c = i18nTextCollector::create();
        $filePath = Path::join($this->alternateBasePath, 'i18ntestmodule', 'tests', 'i18nMissingParentClass.php');
        $this->assertSame([], $c->collectFromEntityProviders($filePath));
    }

    public function testCollectFromEntityProvidersSubInterface()
    {
        $c = i18nTextCollector::create();
        $filePath = Path::join($this->alternateBasePath, 'i18ntestmodule', 'tests', 'i18nSubInterfaceProviderClass.php');
        $this->assertSame(
            ['i18nSubInterfaceProviderClass.TITLE' => 'Sub interface provider'],
            $c->collectFromEntityProviders($filePath)
        );
    }
}
