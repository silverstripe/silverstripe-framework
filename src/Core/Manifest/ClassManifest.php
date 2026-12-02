<?php

namespace SilverStripe\Core\Manifest;

use Exception;
use PhpParser\Error;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\ErrorHandler\ErrorHandler;
use Psr\SimpleCache\CacheInterface;
use SilverStripe\Core\Cache\CacheFactory;
use SilverStripe\Dev\TestOnly;
use Throwable;

/**
 * A utility class which builds a manifest of all classes, interfaces and caches it.
 *
 * It finds the following information:
 *   - Class and interface names and paths.
 *   - All direct and indirect descendants of a class.
 *   - All implementors of an interface.
 *
 * To be consistent; In general all array keys are lowercase, and array values are correct-case
 */
class ClassManifest
{
    /**
     * base manifest directory
     * @var string
     */
    protected $base;

    /**
     * Used to build cache during boot
     *
     * @var CacheFactory
     */
    protected $cacheFactory;

    /**
     * Cache to use, if caching.
     * Set to null if uncached.
     *
     * @var CacheInterface|null
     */
    protected $cache;

    /**
     * Key to use for the top level cache of all items
     *
     * @var string
     */
    protected $cacheKey;

    /**
     * In memory cache array for individually parsed files
     */
    protected ?array $filesCache = null;

    /**
     * Key to use for files cache
     */
    protected string $filesCacheKey;

    /**
     * Array of properties to cache
     *
     * @var array
     */
    protected $serialisedProperties = [
        'classes',
        'classNames',
        'descendants',
        'interfaces',
        'interfaceNames',
        'implementors',
        'traits',
        'traitNames',
        'enums',
        'enumNames',
    ];

    /**
     * Map of lowercase class names to paths
     *
     * @var array
     */
    protected $classes = [];

    /**
     * Map of lowercase class names to case-correct names
     *
     * @var array
     */
    protected $classNames = [];

    /**
     * List of root classes with no parent class
     * Keys are lowercase, values are correct case.
     *
     * Note: Only used while regenerating cache
     *
     * @var array
     */
    protected $roots = [];

    /**
     * List of direct children for any class.
     * Keys are lowercase, values are arrays.
     * Each item-value array has lowercase keys and correct case for values.
     *
     * Note: Only used while regenerating cache
     *
     * @var array
     */
    protected $children = [];

    /**
     * @var array<string, ClassManifestItem>
     */
    private array $foundItems = [];

    /**
     * List of descendents for any class (direct + indirect children)
     * Keys are lowercase, values are arrays.
     * Each item-value array has lowercase keys and correct case for values.
     *
     * @var array
     */
    protected $descendants = [];

    /**
     * Map of lowercase interface name to path those files
     *
     * @var array
     */
    protected $interfaces = [];

    /**
     * Map of lowercase interface name to proper case
     *
     * @var array
     */
    protected $interfaceNames = [];

    /**
     * List of direct implementors of any interface
     * Keys are lowercase, values are arrays.
     * Each item-value array has lowercase keys and correct case for values.
     *
     * @var array
     */
    protected $implementors = [];

    /**
     * Map of lowercase trait names to paths
     *
     * @var array
     */
    protected $traits = [];

    /**
     * Map of lowercase trait names to proper case
     *
     * @var array
     */
    protected $traitNames = [];

    /**
     * Map of lowercase enum names to paths
     *
     * @var array
     */
    protected $enums = [];

    /**
     * Map of lowercase enum names to proper case
     *
     * @var array
     */
    protected $enumNames = [];

    /**
     * PHP Parser for parsing found files
     *
     * @var Parser
     */
    private $parser;

    /**
     * @var NodeTraverser
     */
    private $traverser;

    /**
     * @var ClassManifestVisitor
     */
    private $visitor;

    /**
     * Indicates whether the cache has been
     * regenerated in the current process
     *
     * @var bool
     */
    private $cacheRegenerated = false;

    /**
     * Constructs and initialises a new class manifest, either loading the data
     * from the cache or re-scanning for classes.
     *
     * @param string $base The manifest base path.
     * @param CacheFactory $cacheFactory Optional cache to use. Set to null to not cache.
     */
    public function __construct($base, ?CacheFactory $cacheFactory = null)
    {
        $this->base = $base;
        $this->cacheFactory = $cacheFactory;
        $this->cacheKey = 'manifest';
        $this->filesCacheKey = 'manifestFiles';
    }

    private function buildCache($includeTests = false)
    {
        if ($this->cache) {
            return $this->cache;
        } elseif (!$this->cacheFactory) {
            return null;
        } else {
            return $this->cacheFactory->create(
                CacheInterface::class . '.classmanifest',
                ['namespace' => 'classmanifest' . ($includeTests ? '_tests' : '')]
            );
        }
    }

    /**
     * @internal This method is not a part of public API and will be deleted without a deprecation warning
     *
     * @return int
     */
    public function getManifestTimestamp($includeTests = false)
    {
        $cache = $this->buildCache($includeTests);

        if (!$cache) {
            return null;
        }

        return $cache->get('generated_at');
    }

    /**
     * @internal This method is not a part of public API and will be deleted without a deprecation warning
     */
    public function scheduleFlush($includeTests = false)
    {
        $cache = $this->buildCache($includeTests);

        if (!$cache) {
            return null;
        }

        $cache->set('regenerate', true);
    }

    /**
     * @internal This method is not a part of public API and will be deleted without a deprecation warning
     */
    public function isFlushScheduled($includeTests = false)
    {
        $cache = $this->buildCache($includeTests);

        if (!$cache) {
            return null;
        }

        return $cache->get('regenerate');
    }

    /**
     * @internal This method is not a part of public API and will be deleted without a deprecation warning
     */
    public function isFlushed()
    {
        return $this->cacheRegenerated;
    }

    /**
     * Initialise the class manifest
     *
     * @param bool $includeTests
     * @param bool $forceRegen
     */
    public function init($includeTests = false, $forceRegen = false)
    {
        $this->cache = $this->buildCache($includeTests);

        // Check if cache is safe to use
        if (!$forceRegen
            && $this->cache
            && ($data = $this->cache->get($this->cacheKey))
            && $this->loadState($data)
        ) {
            return;
        }

        // Build
        $this->regenerate($includeTests);
    }

    /**
     * Get or create active parser
     *
     * @return Parser
     */
    public function getParser()
    {
        if (!$this->parser) {
            $this->parser = (new ParserFactory)->createForHostVersion();
        }

        return $this->parser;
    }

    /**
     * Get node traverser for parsing class files
     *
     * @return NodeTraverser
     */
    public function getTraverser()
    {
        if (!$this->traverser) {
            $this->traverser = new NodeTraverser;
            $this->traverser->addVisitor(new NameResolver);
            $this->traverser->addVisitor($this->getVisitor());
        }

        return $this->traverser;
    }

    /**
     * Get visitor for parsing class files
     *
     * @return ClassManifestVisitor
     */
    public function getVisitor()
    {
        if (!$this->visitor) {
            $this->visitor = new ClassManifestVisitor;
        }

        return $this->visitor;
    }

    /**
     * Returns the file path to a class or interface if it exists in the
     * manifest.
     *
     * @param  string $name
     * @return string|null
     */
    public function getItemPath($name)
    {
        // Normalise the name to match against manifest keys
        $lowerName = strtolower(ltrim($name ?? '', '\\'));
        foreach ([
                     $this->classes,
                     $this->interfaces,
                     $this->traits,
                     $this->enums,
                 ] as $source) {
            if (isset($source[$lowerName]) && file_exists($source[$lowerName] ?? '')) {
                return $source[$lowerName];
            }
        }
        return null;
    }

    /**
     * Return correct case name
     *
     * @param string $name
     * @return string Correct case name
     */
    public function getItemName($name)
    {
        $lowerName = strtolower($name ?? '');
        foreach ([
                     $this->classNames,
                     $this->interfaceNames,
                     $this->traitNames,
                     $this->enumNames,
                 ] as $source) {
            if (isset($source[$lowerName])) {
                return $source[$lowerName];
            }
        }
        return null;
    }

    /**
     * Returns a map of lowercased class names to file paths.
     *
     * @return array
     */
    public function getClasses()
    {
        return $this->classes;
    }

    /**
     * Returns a map of lowercase class names to proper class names in the manifest
     *
     * @return array
     */
    public function getClassNames()
    {
        return $this->classNames;
    }

    /**
     * Returns a map of lowercased trait names to file paths.
     *
     * @return array
     */
    public function getTraits()
    {
        return $this->traits;
    }

    /**
     * Returns a map of lowercase trait names to proper trait names in the manifest
     *
     * @return array
     */
    public function getTraitNames()
    {
        return $this->traitNames;
    }

    /**
     * Returns a map of lowercased enum names to file paths.
     *
     * @return array
     */
    public function getEnums()
    {
        return $this->enums;
    }

    /**
     * Returns a map of lowercase enum names to proper enum names in the manifest
     *
     * @return array
     */
    public function getEnumNames()
    {
        return $this->enumNames;
    }

    /**
     * Returns an array of all the descendant data.
     *
     * @return array
     */
    public function getDescendants()
    {
        return $this->descendants;
    }

    /**
     * Returns an array containing all the descendants (direct and indirect)
     * of a class.
     *
     * @param  string|object $class
     * @return array
     */
    public function getDescendantsOf($class)
    {
        if (is_object($class)) {
            $class = get_class($class);
        }

        $lClass = strtolower($class ?? '');
        if (array_key_exists($lClass, $this->descendants ?? [])) {
            return $this->descendants[$lClass];
        }

        return [];
    }

    /**
     * Returns a map of lowercased interface names to file locations.
     *
     * @return array
     */
    public function getInterfaces()
    {
        return $this->interfaces;
    }

    /**
     * Return map of lowercase interface names to proper case names in the manifest
     *
     * @return array
     */
    public function getInterfaceNames()
    {
        return $this->interfaceNames;
    }

    /**
     * Returns a map of lowercased interface names to the classes the implement
     * them.
     *
     * @return array
     */
    public function getImplementors()
    {
        return $this->implementors;
    }

    /**
     * Returns an array containing the class names that implement a certain
     * interface.
     *
     * @param string $interface
     * @return array
     */
    public function getImplementorsOf($interface)
    {
        $lowerInterface = strtolower($interface ?? '');
        if (array_key_exists($lowerInterface, $this->implementors ?? [])) {
            return $this->implementors[$lowerInterface];
        } else {
            return [];
        }
    }

    /**
     * Get module that owns this class
     *
     * @param string $class Class name
     * @return Module
     */
    public function getOwnerModule($class)
    {
        $path = $this->getItemPath($class);
        return ModuleLoader::inst()->getManifest()->getModuleByPath($path);
    }

    /**
     * Completely regenerates the manifest file.
     *
     * @param bool $includeTests
     */
    public function regenerate($includeTests)
    {
        // Reset the manifest so stale info doesn't cause errors.
        $this->loadState([]);
        $this->roots = [];
        $this->children = [];
        $this->foundItems = [];

        $finder = new ManifestFileFinder();
        $finder->setOptions([
            'name_regex' => '/^[^_].*\\.php$/',
            'ignore_files' => ['index.php', 'bin/sake.php'],
            'ignore_tests' => !$includeTests,
            'file_callback' => function ($basename, $pathname, $depth) use ($includeTests) {
                $this->handleFile($basename, $pathname, $includeTests);
            },
        ]);
        $finder->find($this->base);
        $this->addItems($this->declaredItems());

        foreach ($this->roots as $root) {
            $this->coalesceDescendants($root);
        }

        if ($this->cache) {
            $data = $this->getState();
            $this->cache->set($this->filesCacheKey, $this->filesCache);
            $this->cache->set($this->cacheKey, $data);
            $this->cache->set('generated_at', time());
            $this->cache->delete('regenerate');
        }

        $this->cacheRegenerated = true;
    }

    /**
     * Visit a file to inspect for classes, interfaces and traits
     *
     * @param string $basename
     * @param string $pathname
     * @param bool $includeTests
     * @throws Exception
     */
    public function handleFile($basename, $pathname, $includeTests)
    {
        // The results of individual file parses are cached, since only a few
        // files will have changed and TokenisedRegularExpression is quite
        // slow. A combination of the file name and file contents hash are used,
        // since just using the datetime lead to problems with upgrading.
        $key = preg_replace('/[^a-zA-Z0-9_]/', '_', $basename ?? '') . '_' . md5_file($pathname ?? '');

        if ($this->cache && $this->filesCache === null) {
            $this->filesCache = $this->cache->get($this->filesCacheKey);
        }

        // Attempt to load from cache
        // Note: $classes, $interfaces and $traits arrays have correct-case keys, not lowercase
        $changed = false;
        if ($this->cache
            && ($data = ($this->filesCache[$key] ?? null))
            && $this->validateItemCache($data)
        ) {
            $classes = $data['classes'];
            $interfaces = $data['interfaces'];
            $traits = $data['traits'];
            $enums = $data['enums'];
            $conditional = $data['conditional'];
        } else {
            $changed = true;
            // Build from php file parser
            $fileContents = ClassContentRemover::remove_class_content($pathname);
            // Not injectable, error handling is an implementation detail.
            $errorHandler = new ClassManifestErrorHandler($pathname);
            try {
                $stmts = $this->getParser()->parse($fileContents, $errorHandler);
            } catch (Error $e) {
                // if our mangled contents breaks, try again with the proper file contents
                $stmts = $this->getParser()->parse(file_get_contents($pathname), $errorHandler);
            }
            $this->getTraverser()->traverse($stmts);

            $classes = $this->getVisitor()->getClasses();
            $interfaces = $this->getVisitor()->getInterfaces();
            $traits = $this->getVisitor()->getTraits();
            $enums = $this->getVisitor()->getEnums();
            $conditional = $this->getVisitor()->mayReturnEarly();
        }

        // Merge raw class data into global list
        foreach ($classes as $className => $classInfo) {
            $lowerClassName = strtolower($className ?? '');
            if (($this->foundItems[$lowerClassName] ?? null)?->kind === 'class') {
                throw new Exception(sprintf(
                    'There are two files containing the "%s" class: "%s" and "%s"',
                    $className,
                    $this->foundItems[$lowerClassName]->path,
                    $pathname
                ));
            }

            // Skip if implements TestOnly, but doesn't include tests
            $lowerInterfaces = array_map('strtolower', $classInfo['interfaces'] ?? []);
            if (!$includeTests && in_array(strtolower(TestOnly::class), $lowerInterfaces ?? [])) {
                $changed = true;
                unset($classes[$className]);
                continue;
            }

            $this->foundItems[$lowerClassName] = new ClassManifestItem(
                $className,
                $pathname,
                'class',
                $classInfo['extends'],
                $classInfo['interfaces'],
                $conditional,
            );
        }

        // Merge all found interfaces into list
        foreach ($interfaces as $interfaceName => $interfaceInfo) {
            $lowerInterface = strtolower($interfaceName ?? '');
            $this->foundItems[$lowerInterface] = new ClassManifestItem(
                $interfaceName,
                $pathname,
                'interface',
                $interfaceInfo['extends'],
                [],
                $conditional,
            );
        }

        // Merge all traits
        foreach ($traits as $traitName => $traitInfo) {
            $lowerTrait = strtolower($traitName ?? '');
            $this->foundItems[$lowerTrait] = new ClassManifestItem(
                $traitName,
                $pathname,
                'trait',
                [],
                [],
                $conditional,
            );
        }

        // Merge all enums
        foreach ($enums as $enumName => $enumInfo) {
            $lowerEnum = strtolower($enumName ?? '');
            $this->foundItems[$lowerEnum] = new ClassManifestItem(
                $enumName,
                $pathname,
                'enum',
                [],
                $enumInfo['interfaces'],
                $conditional,
            );
        }

        // Save back to cache if configured
        if ($changed && $this->cache) {
            $cache = [
                'classes' => $classes,
                'interfaces' => $interfaces,
                'traits' => $traits,
                'enums' => $enums,
                'conditional' => $conditional,
            ];

            $this->filesCache[$key] = $cache;
        }
    }

    /**
     * Limits the manifest to the items PHP actually declares. Parsing alone also finds items
     * whose file returns before declaring them, e.g. when an optional dependency is missing.
     *
     * @return array<string, ClassManifestItem>
     */
    private function declaredItems(): array
    {
        // This manifest isn't necessarily registered with the ClassLoader yet,
        // so make its own items loadable while checking
        $autoloader = function (string $name): void {
            $item = $this->foundItems[strtolower($name)] ?? null;
            if (!$item) {
                return;
            }
            // Early binding declares a class before its guard runs, but only once its parent is loaded
            foreach ($item->supertypes() as $supertype) {
                class_exists($supertype);
            }
            require_once $item->path;
        };
        spl_autoload_register($autoloader);
        $declared = array_filter($this->foundItems, $this->isDeclared(...));
        spl_autoload_unregister($autoloader);
        return $declared;
    }

    /**
     * @param array<string, true> $subtypes
     */
    private function isDeclared(ClassManifestItem $item, array $subtypes = []): bool
    {
        $name = strtolower($item->name);
        if (isset($subtypes[$name])) {
            // Stops an inheritance cycle from recursing forever.
            return false;
        }

        foreach ($item->supertypes() as $supertype) {
            $supertypeItem = $this->foundItems[strtolower($supertype)] ?? null;
            if ($supertypeItem && !$this->isDeclared($supertypeItem, $subtypes + [$name => true])) {
                return false;
            }
        }

        if (!$item->fileMayReturnEarly) {
            return true;
        }
        try {
            return class_exists($item->name) || interface_exists($item->name) || trait_exists($item->name);
        } catch (Throwable) {
            // Thrown when something the item uses can't be found, or when the file's guard
            // throws instead of returning: either way PHP doesn't declare the item
            return false;
        }
    }

    /**
     * Adds the items to the lists for their kind, and records what each class extends and
     * implements, from which the descendant and implementor lists are built.
     *
     * @param array<string, ClassManifestItem> $items
     */
    private function addItems(array $items): void
    {
        foreach ($items as $lowerName => $item) {
            [$paths, $names] = match ($item->kind) {
                'class' => ['classes', 'classNames'],
                'interface' => ['interfaces', 'interfaceNames'],
                'trait' => ['traits', 'traitNames'],
                'enum' => ['enums', 'enumNames'],
            };
            $this->{$paths}[$lowerName] = $item->path;
            $this->{$names}[$lowerName] = $item->name;
            if ($item->kind !== 'class') {
                continue;
            }

            if ($item->extends) {
                foreach ($item->extends as $ancestor) {
                    $lowerAncestor = strtolower($ancestor ?? '');
                    if (!isset($this->children[$lowerAncestor])) {
                        $this->children[$lowerAncestor] = [];
                    }
                    $this->children[$lowerAncestor][$lowerName] = $item->name;
                }

                // Some Control classes extend a class outside the manifest, so no root
                // would lead to their subclasses
                // https://github.com/silverstripe/silverstripe-framework/issues/10892
                if (str_starts_with($ancestor, 'SilverStripe\\Control')) {
                    $this->roots[$lowerAncestor] = $ancestor;
                }
            } else {
                $this->roots[$lowerName] = $item->name;
            }

            foreach ($item->interfaces as $interface) {
                $lowerInterface = strtolower($interface ?? '');
                if (!isset($this->implementors[$lowerInterface])) {
                    $this->implementors[$lowerInterface] = [];
                }
                $this->implementors[$lowerInterface][$lowerName] = $item->name;
            }
        }
    }

    /**
     * Recursively coalesces direct child information into full descendant
     * information.
     *
     * @param  string $class
     * @return array
     */
    protected function coalesceDescendants($class)
    {
        // Reset descendents to immediate children initially
        $lowerClass = strtolower($class ?? '');
        if (empty($this->children[$lowerClass])) {
            return [];
        }

        // Coalasce children into descendent list
        $this->descendants[$lowerClass] = $this->children[$lowerClass];
        foreach ($this->children[$lowerClass] as $childClass) {
            // Merge all nested descendants
            $this->descendants[$lowerClass] = array_merge(
                $this->descendants[$lowerClass],
                $this->coalesceDescendants($childClass)
            );
        }
        return $this->descendants[$lowerClass];
    }

    /**
     * Reload state from given cache data
     *
     * @param array $data
     * @return bool True if cache was valid and successfully loaded
     */
    protected function loadState($data)
    {
        $success = true;
        foreach ($this->serialisedProperties as $property) {
            if (!isset($data[$property]) || !is_array($data[$property])) {
                $success = false;
                $value = [];
            } else {
                $value = $data[$property];
            }
            $this->$property = $value;
        }
        return $success;
    }

    /**
     * Load current state into an array of data
     *
     * @return array
     */
    protected function getState()
    {
        $data = [];
        foreach ($this->serialisedProperties as $property) {
            $data[$property] = $this->$property;
        }
        return $data;
    }

    /**
     * Verify that cached data is valid for a single item
     *
     * @param array $data
     * @return bool
     */
    protected function validateItemCache($data)
    {
        if (!$data || !is_array($data)) {
            return false;
        }
        foreach (['classes', 'interfaces', 'traits', 'enums'] as $key) {
            // Must be set
            if (!isset($data[$key])) {
                return false;
            }
            // and an array
            if (!is_array($data[$key])) {
                return false;
            }
            // Detect legacy cache keys (non-associative)
            $array = $data[$key];
            if (!empty($array) && is_numeric(key($array ?? []))) {
                return false;
            }
        }
        // Detect entries cached before conditional files were flagged
        return isset($data['conditional']);
    }
}
