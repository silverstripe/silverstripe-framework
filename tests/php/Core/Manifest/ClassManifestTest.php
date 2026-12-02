<?php

namespace SilverStripe\Core\Tests\Manifest;

use Exception;
use Psr\SimpleCache\CacheInterface;
use SilverStripe\Core\Cache\CacheFactory;
use SilverStripe\Core\Manifest\ClassManifest;
use SilverStripe\Core\Tests\Manifest\ConditionalClasses\BaseClass;
use SilverStripe\Core\Tests\Manifest\ConditionalClasses\DeclaredClass;
use SilverStripe\Core\Tests\Manifest\ConditionalClasses\DeclaredInterface;
use SilverStripe\Core\Tests\Manifest\ConditionalClasses\DeclaredTrait;
use SilverStripe\Core\Tests\Manifest\ConditionalClasses\EarlyBoundClass;
use SilverStripe\Core\Tests\Manifest\ConditionalClasses\InheritanceCycleA;
use SilverStripe\Core\Tests\Manifest\ConditionalClasses\MarkerInterface;
use SilverStripe\Core\Tests\Manifest\ConditionalClasses\ThrowingGuardClass;
use SilverStripe\Core\Tests\Manifest\ConditionalClasses\UndeclaredClass;
use SilverStripe\Core\Tests\Manifest\ConditionalClasses\UndeclaredClassChild;
use SilverStripe\Core\Tests\Manifest\ConditionalClasses\UndeclaredEnum;
use SilverStripe\Core\Tests\Manifest\ConditionalClasses\UndeclaredInterface;
use SilverStripe\Core\Tests\Manifest\ConditionalClasses\UndeclaredInterfaceEnum;
use SilverStripe\Core\Tests\Manifest\ConditionalClasses\UndeclaredInterfaceImplementor;
use SilverStripe\Core\Tests\Manifest\ConditionalClasses\UndeclaredTrait;
use SilverStripe\Dev\SapphireTest;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

/**
 * Tests for the {@link ClassManifest} class.
 */
class ClassManifestTest extends SapphireTest
{

    /**
     * @var string
     */
    protected $base;

    /**
     * @var ClassManifest
     */
    protected $manifest;

    /**
     * @var ClassManifest
     */
    protected $manifestTests;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = dirname(__FILE__) . '/fixtures/classmanifest';
        $this->manifest = new ClassManifest($this->base);
        $this->manifest->init(false);
        $this->manifestTests = new ClassManifest($this->base);
        $this->manifestTests->init(true);
    }

    /**
     * @return array
     */
    public static function providerTestGetItemPath()
    {
        $paths = [
            ['CLASSA', 'module/classes/ClassA.php'],
            ['ClassA', 'module/classes/ClassA.php'],
            ['classa', 'module/classes/ClassA.php'],
            ['INTERFACEA', 'module/interfaces/InterfaceA.php'],
            ['InterfaceA', 'module/interfaces/InterfaceA.php'],
            ['interfacea', 'module/interfaces/InterfaceA.php'],
            ['TestTraitA', 'module/traits/TestTraitA.php'],
            ['TestNamespace\\Testing\\TestTraitB', 'module/traits/TestTraitB.php'],
            ['\\ClassA', 'module/classes/ClassA.php'],
            ['\\TestNamespace\\Testing\\TestTraitB', 'module/traits/TestTraitB.php'],
            ['VendorClassA', 'vendor/silverstripe/modulec/code/VendorClassA.php'],
            ['VendorTraitA', 'vendor/silverstripe/modulec/code/VendorTraitA.php'],
        ];

        if (version_compare(phpversion(), '8.1.0', '>')) {
            $paths[] = ['ENUMA', 'module/enums/EnumA.php'];
            $paths[] = ['EnumA', 'module/enums/EnumA.php'];
            $paths[] = ['enuma', 'module/enums/EnumA.php'];
        }

        return $paths;
    }

    /**
     * @param string $name
     * @param string $path
     */
    #[DataProvider('providerTestGetItemPath')]
    public function testGetItemPath($name, $path)
    {
        $this->assertEquals("{$this->base}/$path", $this->manifest->getItemPath($name));
    }

    public function testGetClasses()
    {
        $expect = [
            'classa' => "{$this->base}/module/classes/ClassA.php",
            'classb' => "{$this->base}/module/classes/ClassB.php",
            'classc' => "{$this->base}/module/classes/ClassC.php",
            'classd' => "{$this->base}/module/classes/ClassD.php",
            'classe' => "{$this->base}/module/classes/ClassE.php",
            'vendorclassa' => "{$this->base}/vendor/silverstripe/modulec/code/VendorClassA.php",
            'vendorclassx' => "{$this->base}/vendor/silverstripe/modulecbetter/code/VendorClassX.php",
        ];
        $this->assertEquals($expect, $this->manifest->getClasses());
    }

    public function testGetClassNames()
    {
        $this->assertEquals(
            [
                'classa' => 'ClassA',
                'classb' => 'ClassB',
                'classc' => 'ClassC',
                'classd' => 'ClassD',
                'classe' => 'ClassE',
                'vendorclassa' => 'VendorClassA',
                'vendorclassx' => 'VendorClassX',
            ],
            $this->manifest->getClassNames()
        );
    }

    public function testGetTraitNames()
    {
        $this->assertEquals(
            [
                'testtraita' => 'TestTraitA',
                'testnamespace\\testing\\testtraitb' => 'TestNamespace\\Testing\\TestTraitB',
                'vendortraita' => 'VendorTraitA',
            ],
            $this->manifest->getTraitNames()
        );
    }

    public function testGetDescendants()
    {
        $expect = [
            'classa' => [
                'classc' => 'ClassC',
                'classd' => 'ClassD',
            ],
            'classc' => [
                'classd' => 'ClassD',
            ],
        ];
        $this->assertEquals($expect, $this->manifest->getDescendants());
    }

    public function testGetDescendantsOf()
    {
        $expect = [
            'CLASSA' => ['classc' => 'ClassC', 'classd' => 'ClassD'],
            'classa' => ['classc' => 'ClassC', 'classd' => 'ClassD'],
            'CLASSC' => ['classd' => 'ClassD'],
            'classc' => ['classd' => 'ClassD'],
        ];

        foreach ($expect as $class => $desc) {
            $this->assertEquals($desc, $this->manifest->getDescendantsOf($class));
        }
    }

    public function testGetInterfaces()
    {
        $expect = [
            'interfacea' => "{$this->base}/module/interfaces/InterfaceA.php",
            'interfaceb' => "{$this->base}/module/interfaces/InterfaceB.php"
        ];
        $this->assertEquals($expect, $this->manifest->getInterfaces());
    }

    public function testGetImplementors()
    {
        $expect = [
            'interfacea' => ['classb' => 'ClassB'],
            'interfaceb' => ['classc' => 'ClassC'],
        ];
        $this->assertEquals($expect, $this->manifest->getImplementors());
    }

    public function testGetImplementorsOf()
    {
        $expect = [
            'INTERFACEA' => ['classb' => 'ClassB'],
            'interfacea' => ['classb' => 'ClassB'],
            'INTERFACEB' => ['classc' => 'ClassC'],
            'interfaceb' => ['classc' => 'ClassC'],
        ];

        foreach ($expect as $interface => $impl) {
            $this->assertEquals($impl, $this->manifest->getImplementorsOf($interface));
        }
    }

    public function testGetEnums()
    {
        if (!version_compare(phpversion(), '8.1.0', '>')) {
            $this->markTestSkipped('Enums are only available on PHP 8.1+');
        }

        $expect = [
            'enuma' => "{$this->base}/module/enums/EnumA.php",
            'enumb' => "{$this->base}/module/enums/EnumB.php",
        ];
        $this->assertEquals($expect, $this->manifest->getEnums());
    }

    public function testGetEnumNames()
    {
        if (!version_compare(phpversion(), '8.1.0', '>')) {
            $this->markTestSkipped('Enums are only available on PHP 8.1+');
        }

        $this->assertEquals(
            [
                'enuma' => 'EnumA',
                'enumb' => 'EnumB',
            ],
            $this->manifest->getEnumNames()
        );
    }

    public function testTestManifestIncludesTestClasses()
    {
        $this->assertArrayNotHasKey('testclassa', $this->manifest->getClasses());
        $this->assertArrayHasKey('testclassa', $this->manifestTests->getClasses());
    }

    public function testManifestExcludeFilesPrefixedWithUnderscore()
    {
        $this->assertArrayNotHasKey('ignore', $this->manifest->getClasses());
    }

    /**
     * Assert that ClassManifest throws an exception when it encounters two files
     * which contain classes with the same name
     */
    public function testManifestWarnsAboutDuplicateClasses()
    {
        $this->expectException(Exception::class);
        $manifest = new ClassManifest(dirname(__FILE__) . '/fixtures/classmanifest_duplicates');
        $manifest->init();
    }

    /**
     * @return array<string, array{class-string, bool}>
     */
    public static function providerTestListsOnlyItemsPhpDeclares(): array
    {
        return [
            'guarded class whose guard passes' => [DeclaredClass::class, true],
            'guarded class using a missing trait' => [UndeclaredClass::class, false],
            'class whose guard throws' => [ThrowingGuardClass::class, false],
            'guarded class that only extends a parent (e.g. DataObject): declared despite a failing guard' => [
                EarlyBoundClass::class,
                true,
            ],
            'guarded interface without parents: declared despite a failing guard' => [DeclaredInterface::class, true],
            'guarded interface extending another interface' => [UndeclaredInterface::class, false],
            'guarded trait using no other trait: declared despite a failing guard' => [DeclaredTrait::class, true],
            'guarded trait using another trait' => [UndeclaredTrait::class, false],
            'guarded enum' => [UndeclaredEnum::class, false],
            'subclass of an undeclared class' => [UndeclaredClassChild::class, false],
            'class implementing an undeclared interface' => [UndeclaredInterfaceImplementor::class, false],
            'enum implementing an undeclared interface' => [UndeclaredInterfaceEnum::class, false],
            'class in an inheritance cycle' => [InheritanceCycleA::class, false],
        ];
    }

    #[DataProvider('providerTestListsOnlyItemsPhpDeclares')]
    public function testListsOnlyItemsPhpDeclares(string $name, bool $isListed)
    {
        $manifest = $this->createConditionalManifest();

        $this->assertSame($isListed, $manifest->getItemName($name) !== null);
    }

    public function testUndeclaredClassesAndTheirSubclassesAreNotListedAsDescendantsOrImplementors()
    {
        $manifest = $this->createConditionalManifest();
        $expected = [strtolower(DeclaredClass::class) => DeclaredClass::class];

        $this->assertSame($expected, $manifest->getDescendantsOf(BaseClass::class));
        $this->assertSame($expected, $manifest->getImplementorsOf(MarkerInterface::class));
    }

    public function testReparsesFilesCachedWithoutConditionalFlag()
    {
        $cache = new Psr16Cache(new ArrayAdapter());
        $path = dirname(__FILE__) . '/fixtures/classmanifest_conditional/module/classes/UndeclaredClass.php';
        $cache->set('manifestFiles', [
            'UndeclaredClass_php_' . md5_file($path) => [
                'classes' => [
                    UndeclaredClass::class => [
                        'extends' => [BaseClass::class],
                        'interfaces' => [MarkerInterface::class],
                    ],
                ],
                'interfaces' => [],
                'traits' => [],
                'enums' => [],
            ],
        ]);
        $cacheFactory = new class ($cache) implements CacheFactory {
            public function __construct(private CacheInterface $cache)
            {
            }

            public function create(string $service, array $params = []): CacheInterface
            {
                return $this->cache;
            }
        };

        $classNames = $this->createConditionalManifest($cacheFactory)->getClassNames();

        $this->assertNotContains(UndeclaredClass::class, $classNames);
    }

    private function createConditionalManifest(?CacheFactory $cacheFactory = null): ClassManifest
    {
        $manifest = new ClassManifest(dirname(__FILE__) . '/fixtures/classmanifest_conditional', $cacheFactory);
        $manifest->init();
        return $manifest;
    }
}
