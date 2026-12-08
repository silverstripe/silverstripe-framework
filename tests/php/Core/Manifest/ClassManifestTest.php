<?php

namespace SilverStripe\Core\Tests\Manifest;

use Exception;
use SilverStripe\Core\Cache\CacheFactory;
use SilverStripe\Core\Manifest\ClassManifest;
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

    public static function provideGetAllImplementorsOf(): array
    {
        return [
            'interface implemented directly and through child interfaces' => [
                'interface' => 'InterfaceParent',
                'expectedDirect' => [
                    'classdirect' => 'ClassDirect',
                ],
                'expectedAll' => [
                    'classdirect' => 'ClassDirect',
                    'classindirect' => 'ClassIndirect',
                    'classindirectchild' => 'ClassIndirectChild',
                ],
            ],
            'interface name is not case sensitive' => [
                'interface' => 'INTERFACEPARENT',
                'expectedDirect' => [
                    'classdirect' => 'ClassDirect',
                ],
                'expectedAll' => [
                    'classdirect' => 'ClassDirect',
                    'classindirect' => 'ClassIndirect',
                    'classindirectchild' => 'ClassIndirectChild',
                ],
            ],
            'child interface' => [
                'interface' => 'InterfaceChild',
                'expectedDirect' => [],
                'expectedAll' => [
                    'classindirect' => 'ClassIndirect',
                    'classindirectchild' => 'ClassIndirectChild',
                ],
            ],
            'interface with more than one parent' => [
                'interface' => 'InterfaceOther',
                'expectedDirect' => [],
                'expectedAll' => [
                    'classindirect' => 'ClassIndirect',
                    'classindirectchild' => 'ClassIndirectChild',
                ],
            ],
            'unknown interface' => [
                'interface' => 'InterfaceMissing',
                'expectedDirect' => [],
                'expectedAll' => [],
            ],
        ];
    }

    #[DataProvider('provideGetAllImplementorsOf')]
    public function testGetAllImplementorsOf(string $interface, array $expectedDirect, array $expectedAll): void
    {
        $manifest = new ClassManifest(dirname(__FILE__) . '/fixtures/classmanifest_interfaces');
        $manifest->init();
        $actual = $manifest->getAllImplementorsOf($interface);
        ksort($actual);
        $this->assertSame($expectedAll, $actual);
        // getImplementorsOf() still only returns direct implementors
        $this->assertSame($expectedDirect, $manifest->getImplementorsOf($interface));
    }

    public function testGetAllImplementorsOfFromCache(): void
    {
        $base = dirname(__FILE__) . '/fixtures/classmanifest_interfaces';
        $cache = new Psr16Cache(new ArrayAdapter());
        $cacheFactory = $this->createMock(CacheFactory::class);
        $cacheFactory->method('create')->willReturn($cache);

        // Build the manifest and store it in the cache
        $manifest = new ClassManifest($base, $cacheFactory);
        $manifest->init();

        // Load a second manifest from the cache
        $cachedManifest = new ClassManifest($base, $cacheFactory);
        $cachedManifest->init();
        $actual = $cachedManifest->getAllImplementorsOf('InterfaceParent');
        ksort($actual);
        $this->assertSame(
            [
                'classdirect' => 'ClassDirect',
                'classindirect' => 'ClassIndirect',
                'classindirectchild' => 'ClassIndirectChild',
            ],
            $actual
        );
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
}
