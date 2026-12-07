<?php

namespace SilverStripe\i18n\TextCollection;

use Exception;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Manifest\ClassLoader;
use SilverStripe\Core\Manifest\ClassManifest;
use SilverStripe\Core\Manifest\Module;
use SilverStripe\Core\Manifest\ModuleLoader;
use SilverStripe\Core\Path;
use SilverStripe\Dev\Debug;
use SilverStripe\Control\Director;
use PhpParser\Error;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser as PhpCodeParser;
use PhpParser\ParserFactory;
use ReflectionClass;
use SilverStripe\Forms\FormField;
use SilverStripe\i18n\i18n;
use SilverStripe\i18n\i18nEntityProvider;
use SilverStripe\i18n\Messages\Reader;
use SilverStripe\i18n\Messages\Writer;
use SilverStripe\ORM\DataObject;

/**
 * SilverStripe-variant of the "gettext" tool:
 * Parses the string content of all PHP-files and SilverStripe templates
 * for occurrences of the _t() translation method. Also uses the {@link i18nEntityProvider}
 * interface to get dynamically defined entities by executing the
 * {@link provideI18nEntities()} method on all implementors of this interface.
 *
 * Collects all found entities (and their natural language text for the default locale)
 * into language-files for each module in an array notation. Creates or overwrites these files,
 * e.g. framework/lang/en.yml.
 *
 * The collector needs to be run whenever you make new translatable
 * entities available. Please don't alter the arrays in language tables manually.
 *
 * Usage through URL: http://localhost/dev/tasks/i18nTextCollectorTask
 * Usage through URL (module-specific): http://localhost/dev/tasks/i18nTextCollectorTask/?module=mymodule
 * Usage on CLI: sake tasks:i18nTextCollectorTask
 * Usage on CLI (module-specific): sake tasks:i18nTextCollectorTask --module=mymodule
 *
 * @author Bernat Foj Capell <bernat@silverstripe.com>
 * @author Ingo Schommer <FIRSTNAME@silverstripe.com>
 * @uses i18nEntityProvider
 * @uses i18n
 */
class i18nTextCollector
{
    use Injectable;

    private const THEME_PREFIX = 'themes:';

    /**
     * Default (master) locale
     *
     * @var string
     */
    protected $defaultLocale;

    /**
     * Trigger if warnings should be shown if default is omitted
     *
     * @var bool
     */
    protected $warnOnEmptyDefault = false;

    /**
     * The directory base on which the collector should act.
     * Usually the webroot set through {@link Director::baseFolder()}.
     *
     * @var string
     */
    public $basePath;

    /**
     * Save path
     *
     * @var string
     */
    public $baseSavePath;

    /**
     * @var Writer
     */
    protected $writer;

    /**
     * Translation reader
     *
     * @var Reader
     */
    protected $reader;

    /**
     * List of file extensions to parse
     *
     * @var array
     */
    protected $fileExtensions = ['php', 'ss'];

    /**
     * List all modules and themes
     *
     * @var array
     */
    private $modulesAndThemes;

    private ?PhpCodeParser $phpParser = null;

    /**
     * Map of normalised file paths to the collectable classes in each file
     */
    private ?array $collectableClassesByFile = null;

    /**
     * @param $locale
     */
    public function __construct($locale = null)
    {
        $this->defaultLocale = $locale
            ? $locale
            : i18n::getData()->langFromLocale(i18n::config()->uninherited('default_locale'));
        $this->basePath = Director::baseFolder();
        $this->baseSavePath = Director::baseFolder();
        $this->setWarnOnEmptyDefault(i18n::config()->uninherited('missing_default_warning'));
    }

    /**
     * Assign a writer
     *
     * @param Writer $writer
     * @return $this
     */
    public function setWriter($writer)
    {
        $this->writer = $writer;
        return $this;
    }

    /**
     * Gets the currently assigned writer, or the default if none is specified.
     *
     * @return Writer
     */
    public function getWriter()
    {
        return $this->writer;
    }

    /**
     * Get reader
     *
     * @return Reader
     */
    public function getReader()
    {
        return $this->reader;
    }

    /**
     * Set reader
     *
     * @param Reader $reader
     * @return $this
     */
    public function setReader(Reader $reader)
    {
        $this->reader = $reader;
        return $this;
    }

    /**
     * This is the main method to build the master string tables with the
     * original strings. It will search for existent modules that use the
     * i18n feature, parse the _t() calls and write the resultant files
     * in the lang folder of each module.
     *
     * @uses DataObject::collectI18nStatics()
     *
     * @param array $restrictToModules
     * @param bool $mergeWithExisting Merge new master strings with existing
     * ones already defined in language files, rather than replacing them.
     * This can be useful for long-term maintenance of translations across
     * releases, because it allows "translation backports" to older releases
     * without removing strings these older releases still rely on.
     */
    public function run($restrictToModules = null, $mergeWithExisting = false)
    {
        $entitiesByModule = $this->collect($restrictToModules, $mergeWithExisting);
        if (empty($entitiesByModule)) {
            return;
        }

        $modules = $this->getModulesAndThemes();

        // Write each module language file
        foreach ($entitiesByModule as $moduleName => $entities) {
            // Skip empty translations
            if (empty($entities)) {
                continue;
            }

            // Clean sorting prior to writing
            ksort($entities);
            $module = $modules[$moduleName];
            $this->write($module, $entities);
        }
    }

    /**
     * Extract all strings from modules and return these grouped by module name
     *
     * @param array $restrictToModules
     * @param bool $mergeWithExisting
     * @return array
     */
    public function collect($restrictToModules = [], $mergeWithExisting = false)
    {
        $entitiesByModule = $this->getEntitiesByModule();

        // Resolve conflicts between duplicate keys across modules
        $entitiesByModule = $this->resolveDuplicateConflicts($entitiesByModule);

        // Optionally merge with existing master strings
        if ($mergeWithExisting) {
            $entitiesByModule = $this->mergeWithExisting($entitiesByModule);
        }

        // Restrict modules we update to just the specified ones (if any passed)
        if (!empty($restrictToModules)) {
            // Normalise module names
            $allModules = $this->getModulesAndThemes();
            $modules = array_filter(array_map(function ($name) use ($allModules) {
                return array_key_exists($name, $allModules) ? $this->getModuleName($name, $allModules[$name]) : null;
            }, $restrictToModules ?? []));
            // Remove modules
            foreach (array_diff(array_keys($entitiesByModule ?? []), $modules) as $module) {
                unset($entitiesByModule[$module]);
            }
        }
        return $entitiesByModule;
    }

    /**
     * Resolve conflicts between duplicate keys across modules
     *
     * @param array $entitiesByModule List of all modules with keys
     * @return array Filtered listo of modules with duplicate keys unassigned
     */
    protected function resolveDuplicateConflicts($entitiesByModule)
    {
        // Find all keys that exist across multiple modules
        $conflicts = $this->getConflicts($entitiesByModule);
        foreach ($conflicts as $conflict) {
            // Determine if we can narrow down the ownership
            $bestModule = $this->getBestModuleForKey($entitiesByModule, $conflict);
            if (!$bestModule || !isset($entitiesByModule[$bestModule])) {
                continue;
            }

            // Remove foreign duplicates
            foreach ($entitiesByModule as $module => $entities) {
                if ($module !== $bestModule) {
                    unset($entitiesByModule[$module][$conflict]);
                }
            }
        }
        return $entitiesByModule;
    }

    /**
     * Find all keys in the entity list that are duplicated across modules
     *
     * @param array $entitiesByModule
     * @return array List of keys
     */
    protected function getConflicts($entitiesByModule)
    {
        $modules = array_keys($entitiesByModule ?? []);
        $allConflicts = [];
        // bubble-compare each group of modules
        for ($i = 0; $i < count($modules ?? []) - 1; $i++) {
            $left = array_keys($entitiesByModule[$modules[$i]] ?? []);
            for ($j = $i + 1; $j < count($modules ?? []); $j++) {
                $right = array_keys($entitiesByModule[$modules[$j]] ?? []);
                $conflicts = array_intersect($left ?? [], $right);
                $allConflicts = array_merge($allConflicts, $conflicts);
            }
        }
        return array_unique($allConflicts ?? []);
    }

    /**
     * Map of translation keys => module names
     * @var array
     */
    protected $classModuleCache = [];

    /**
     * Determine the best module to be given ownership over this key
     *
     * @param array $entitiesByModule
     * @param string $key
     * @return string Best module, if found
     */
    protected function getBestModuleForKey($entitiesByModule, $key)
    {
        // Check classes
        $class = current(explode('.', $key ?? ''));
        if (array_key_exists($class, $this->classModuleCache ?? [])) {
            return $this->classModuleCache[$class];
        }
        $owner = $this->findModuleForClass($class);
        if ($owner) {
            $this->classModuleCache[$class] = $owner;
            return $owner;
        }

        // Display notice if not found
        Debug::message(
            "Duplicate key {$key} detected in no / multiple modules with no obvious owner",
            false
        );

        // Fall back to framework then cms modules
        foreach (['framework', 'cms'] as $module) {
            if (isset($entitiesByModule[$module][$key])) {
                $this->classModuleCache[$class] = $module;
                return $module;
            }
        }

        // Do nothing
        $this->classModuleCache[$class] = null;
        return null;
    }

    /**
     * Given a partial class name, attempt to determine the best module to assign strings to.
     *
     * @param string $class Either a FQN class name, or a non-qualified class name.
     * @return string Name of module
     */
    protected function findModuleForClass($class)
    {
        if (ClassInfo::exists($class)) {
            $module = ClassLoader::inst()
                ->getManifest()
                ->getOwnerModule($class);
            if ($module) {
                return $module->getName();
            }
        }

        // If we can't find a class, see if it needs to be fully qualified
        if (strpos($class ?? '', '\\') !== false) {
            return null;
        }

        // Find FQN that ends with $class
        $classes = preg_grep(
            '/' . preg_quote("\\{$class}", '\/') . '$/i',
            ClassLoader::inst()->getManifest()->getClassNames() ?? []
        );

        // Find all modules for candidate classes
        $modules = array_unique(array_map(function ($class) {
            $module = ClassLoader::inst()->getManifest()->getOwnerModule($class);
            return $module ? $module->getName() : null;
        }, $classes ?? []));

        if (count($modules ?? []) === 1) {
            return reset($modules);
        }

        // Couldn't find it! Exists in none, or multiple modules.
        return null;
    }

    /**
     * Merge all entities with existing strings
     *
     * @param array $entitiesByModule
     * @return array
     */
    protected function mergeWithExisting($entitiesByModule)
    {
        // For each module do a simple merge of the default yml with these strings
        $modules = $this->getModulesAndThemes();
        foreach ($entitiesByModule as $module => $messages) {
            // Load existing localisations
            $masterFile = Path::join($modules[$module]->getPath(), 'lang', $this->defaultLocale . '.yml');
            $existingMessages = $this->getReader()->read($this->defaultLocale, $masterFile);

            // Merge
            if ($existingMessages) {
                $entitiesByModule[$module] = array_merge(
                    $messages,
                    $existingMessages
                );
            }
        }
        return $entitiesByModule;
    }

    /**
     * Collect all entities grouped by module
     *
     * @return array
     */
    protected function getEntitiesByModule()
    {
        // A master string tables array (one mst per module)
        $entitiesByModule = [];
        $modules = $this->getModulesAndThemes();
        foreach ($modules as $moduleName => $module) {
            // we store the master string tables
            $processedEntities = $this->processModule($module);
            $moduleName = $this->getModuleName($moduleName, $module);
            if (isset($entitiesByModule[$moduleName])) {
                $entitiesByModule[$moduleName] = array_merge_recursive(
                    $entitiesByModule[$moduleName],
                    $processedEntities
                );
            } else {
                $entitiesByModule[$moduleName] = $processedEntities;
            }

            // Extract all entities for "foreign" modules ('module' key in array form)
            // @see CMSMenu::provideI18nEntities for an example usage
            foreach ($entitiesByModule[$moduleName] as $fullName => $spec) {
                $specModuleName = $moduleName;

                // Rewrite spec if module is specified
                if (is_array($spec) && isset($spec['module'])) {
                    // Normalise name (in case non-composer name is specified)
                    $specModule = ModuleLoader::inst()->getManifest()->getModule($spec['module']);
                    if ($specModule) {
                        $specModuleName = $specModule->getName();
                    }
                    unset($spec['module']);

                    // If only element is default, simplify
                    if (count($spec ?? []) === 1 && !empty($spec['default'])) {
                        $spec = $spec['default'];
                    }
                }

                // Remove from source module
                if ($specModuleName !== $moduleName) {
                    unset($entitiesByModule[$moduleName][$fullName]);
                }

                // Write to target module
                if (!isset($entitiesByModule[$specModuleName])) {
                    $entitiesByModule[$specModuleName] = [];
                }
                $entitiesByModule[$specModuleName][$fullName] = $spec;
            }
        }
        return $entitiesByModule;
    }

    /**
     * Loads all modules and themes installed, including app. Uses the format of
     * the @link ModuleLoader manifest for themes as well.
     * Themes can be references with "themes:{theme name}".
     */
    private function getModulesAndThemes(): array
    {
        if (!$this->modulesAndThemes) {
            $modules = ModuleLoader::inst()->getManifest()->getModules();
            // load themes as modules
            $themes = [];
            if (is_dir(THEMES_PATH)) {
                $themes = array_diff(scandir(THEMES_PATH), ['..', '.']);
            }
            if (!empty($themes)) {
                foreach ($themes as $theme) {
                    if (is_dir(Path::join(THEMES_PATH, $theme))) {
                        $modules[i18nTextCollector::THEME_PREFIX . $theme] = new Module(Path::join(THEMES_PATH, $theme), BASE_PATH);
                    }
                }
            }
            $this->modulesAndThemes = $modules;
        }
        return $this->modulesAndThemes;
    }

    /**
     * Returns the name of the module or theme
     */
    private function getModuleName(string $origName, Module $module): string
    {
        return strpos($origName, i18nTextCollector::THEME_PREFIX) === 0 ? $origName : $module->getName();
    }

    /**
     * Write entities to a module
     *
     * @param Module $module
     * @param array $entities
     * @return $this
     */
    public function write(Module $module, $entities)
    {
        $this->getWriter()->write(
            $entities,
            $this->defaultLocale,
            Path::join($this->baseSavePath, $module->getRelativePath())
        );
        return $this;
    }

    /**
     * Builds a master string table from php and .ss template files for the module passed as the $module param
     * @see collectFromCode() and collectFromTemplate()
     *
     * @param Module $module Module instance
     * @return array An array of entities found in the files that comprise the module
     */
    protected function processModule(Module $module)
    {
        $entities = [];

        // Search for calls in code files if these exists
        $fileList = $this->getFileListForModule($module);
        foreach ($fileList as $filePath) {
            $extension = pathinfo($filePath ?? '', PATHINFO_EXTENSION);
            $content = file_get_contents($filePath ?? '');
            // Filter based on extension
            if ($extension === 'php') {
                $entities = array_merge(
                    $entities,
                    $this->collectFromORM($filePath),
                    $this->collectFromCode($content, $filePath, $module),
                    $this->collectFromEntityProviders($filePath, $module)
                );
            } elseif ($extension === 'ss') {
                // templates use their filename as a namespace
                $entities = array_merge(
                    $entities,
                    $this->collectFromTemplate($content, $filePath, $module)
                );
            }
        }

        // sort for easier lookup and comparison with translated files
        ksort($entities);

        return $entities;
    }

    /**
     * Retrieves the list of files for this module
     *
     * @param Module $module Module instance
     * @return array List of files to parse
     */
    protected function getFileListForModule(Module $module)
    {
        $modulePath = $module->getPath();

        // Search all .ss files in themes
        if (stripos($module->getRelativePath() ?? '', i18nTextCollector::THEME_PREFIX) === 0) {
            return $this->getFilesRecursive($modulePath, null, 'ss');
        }

        // If non-standard module structure, search all root files
        if (!is_dir(Path::join($modulePath, 'code')) && !is_dir(Path::join($modulePath, 'src'))) {
            return $this->getFilesRecursive($modulePath);
        }

        // Get code files
        if (is_dir(Path::join($modulePath, 'src'))) {
            $files = $this->getFilesRecursive(Path::join($modulePath, 'src'), null, 'php');
        } else {
            $files = $this->getFilesRecursive(Path::join($modulePath, 'code'), null, 'php');
        }

        // Search for templates in this module
        if (is_dir(Path::join($modulePath, 'templates'))) {
            $templateFiles = $this->getFilesRecursive(Path::join($modulePath, 'templates'), null, 'ss');
        } else {
            $templateFiles = $this->getFilesRecursive($modulePath, null, 'ss');
        }

        return array_merge($files, $templateFiles);
    }

    /**
     * Extracts translatables from .php files.
     * Note: Translations without default values are omitted.
     *
     * @param string $content The text content of a parsed template-file
     * @param string $fileName Filename Optional filename
     * @param Module $module Module being collected
     * @return array Map of localised keys to default values provided for this code
     */
    public function collectFromCode($content, $fileName, Module $module)
    {
        // Get "namespace" either from $fileName or $module fallback
        $namespace = $fileName ? basename($fileName) : $module->getName();

        // Skip parsing code that cannot contain translation calls
        if (!preg_match('/\b_t\s*\(/i', $content ?? '')) {
            return [];
        }

        // Code without an opening tag is parsed as PHP code, not as inline HTML
        if (!str_contains($content ?? '', '<?')) {
            $content = "<?php\n" . $content;
        }

        $this->phpParser ??= (new ParserFactory())->createForNewestSupportedVersion();
        $source = $fileName ?: $module->getName();
        try {
            $statements = $this->phpParser->parse($content);
        } catch (Error $e) {
            trigger_error(
                "Could not parse {$source} to collect localisation strings: {$e->getMessage()}",
                E_USER_WARNING
            );
            return [];
        }

        $visitor = new TranslatableCallVisitor();
        $traverser = new NodeTraverser(new NameResolver(), $visitor);
        $traverser->traverse($statements);

        $entities = [];
        foreach ($visitor->getCalls() as $call) {
            $key = $call['key'];
            // Skip keys with no class name before the first "." or no entity name after the last "."
            if ($key === '' || str_starts_with($key, '.') || str_ends_with($key, '.')) {
                trigger_error("Invalid localisation key \"{$key}\" in {$source}", E_USER_WARNING);
                continue;
            }
            $default = $call['default'] ?? '';
            $comment = $call['comment'] ?? '';
            if (strlen($default) === 0) {
                if ($this->getWarnOnEmptyDefault()) {
                    trigger_error("Missing localisation default for key " . $key, E_USER_NOTICE);
                }
                continue;
            }
            $plurals = i18n::parse_plurals($default);
            // Use array form if either plural or metadata is provided
            if ($plurals) {
                $entity = $plurals;
            } elseif ($comment) {
                $entity = ['default' => $default];
            } else {
                $entity = $default;
            }
            if ($comment) {
                $entity['comment'] = $comment;
            }
            $entities[$key] = $entity;
        }

        // Normalise all keys
        foreach ($entities as $key => $entity) {
            unset($entities[$key]);
            $entities[$this->normalizeEntity($key, $namespace)] = $entity;
        }
        ksort($entities);

        return $entities;
    }

    /**
     * Extracts translatables from .ss templates (Self referencing)
     *
     * @param string $content The text content of a parsed template-file
     * @param string $fileName The name of a template file when method is used in self-referencing mode
     * @param Module $module Module being collected
     * @param array $parsedFiles
     * @return array $entities An array of entities representing the extracted template function calls
     */
    public function collectFromTemplate($content, $fileName, Module $module, &$parsedFiles = [])
    {
        // Get namespace either from $fileName or $module fallback
        $namespace = $fileName ? basename($fileName) : $module->getName();

        // Skip parsing templates that cannot contain translatable entities
        if (!str_contains($content ?? '', '<%t')) {
            return [];
        }

        // use parser to extract <%t style translatable entities
        $entities = Parser::getTranslatables($content, $this->getWarnOnEmptyDefault());

        foreach ($entities as $entity => $spec) {
            unset($entities[$entity]);
            $entities[$this->normalizeEntity($entity, $namespace)] = $spec;
        }
        ksort($entities);

        return $entities;
    }

    /**
     * Allows classes which implement i18nEntityProvider to provide
     * additional translation strings.
     *
     * Not all classes can be instantiated without mandatory arguments,
     * so entity collection doesn't work for all SilverStripe classes currently
     *
     * @uses i18nEntityProvider
     * @param string $filePath
     * @param Module $module
     * @return array
     */
    public function collectFromEntityProviders($filePath, ?Module $module = null)
    {
        $entities = [];
        $classes = $this->getCollectableClassesForFile($filePath);
        foreach ($classes as $class) {
            // Skip non-implementing classes
            if (!class_exists($class) || !is_a($class, i18nEntityProvider::class, true)) {
                continue;
            }

            // Skip abstract classes
            $reflectionClass = new ReflectionClass($class);
            if ($reflectionClass->isAbstract()) {
                continue;
            }

            /** @var i18nEntityProvider $obj */
            $obj = singleton($class);
            $provided = $obj->provideI18nEntities();
            foreach ($provided as $key => $value) {
                // Detect non-associative result for any key
                if (is_array($value) && $value === array_values($value)) {
                    throw new Exception('Translations from provideI18nEntities() must be an associative array for key $key');
                }
            }
            $entities = array_merge($entities, $provided);
        }

        ksort($entities);
        return $entities;
    }

    /**
     * Extracts translations for ORM fields
     *
     * @param string $filePath
     * @return array
     */
    public function collectFromORM($filePath)
    {
        $entities = [];
        $classes = $this->getCollectableClassesForFile($filePath);
        foreach ($classes as $class) {
            // Skip non-implementing classes
            if (!class_exists($class)) {
                continue;
            }

            // Skip abstract classes
            $reflectionClass = new ReflectionClass($class);
            if ($reflectionClass->isAbstract()) {
                continue;
            }

            $provided = [];
            // add labels for ORM fields
            if (is_a($class, DataObject::class, true) || is_a($class, Extension::class, true)) {
                foreach (['db', 'has_one', 'has_many', 'belongs_to', 'many_many', 'belongs_many_many'] as $type) {
                    if ($config = Config::inst()->get($class, $type, Config::UNINHERITED)) {
                        foreach ($config as $name => $spec) {
                            // add type in translation identifier as used in DataObject::fieldLabels()
                            $provided["{$class}.{$type}_{$name}"] = FormField::name_to_label($name);
                        }
                    }
                }
            }
            $entities = array_merge($entities, $provided);
        }

        ksort($entities);
        return $entities;
    }

    /**
     * Get the classes in a file that collectFromORM() and collectFromEntityProviders() can use.
     * Builds a map of all files once, and uses the manifest so that other classes are not loaded.
     *
     * @return array Map of lowercase class names to correct class names
     */
    private function getCollectableClassesForFile(string $filePath): array
    {
        if ($this->collectableClassesByFile === null) {
            $this->collectableClassesByFile = [];
            $manifest = ClassLoader::inst()->getManifest();
            $collectableClasses = $this->getCollectableClasses($manifest);
            foreach ($manifest->getClasses() as $lowerClass => $classFilePath) {
                if (!isset($collectableClasses[$lowerClass])) {
                    continue;
                }
                $key = strtolower(Convert::slashes($classFilePath ?? ''));
                $this->collectableClassesByFile[$key][$lowerClass] = $collectableClasses[$lowerClass];
            }
        }
        $key = strtolower(Convert::slashes(Director::getAbsFile($filePath)));
        return $this->collectableClassesByFile[$key] ?? [];
    }

    /**
     * Get all classes that can provide entities to collectFromORM() or collectFromEntityProviders()
     *
     * @return array Map of lowercase class names to correct class names
     */
    private function getCollectableClasses(ClassManifest $manifest): array
    {
        return $manifest->getDescendantsOf(DataObject::class)
            + $manifest->getDescendantsOf(Extension::class)
            + $manifest->getAllImplementorsOf(i18nEntityProvider::class);
    }

    /**
     * Normalizes entities with namespaces.
     *
     * @param string $fullName
     * @param string $_namespace
     * @return string|boolean FALSE
     */
    protected function normalizeEntity($fullName, $_namespace = null)
    {
        // split fullname into entity parts
        $entityParts = explode('.', $fullName ?? '');
        if (count($entityParts ?? []) > 1) {
            // templates don't have a custom namespace
            $entity = array_pop($entityParts);
            // namespace might contain dots, so we explode
            $namespace = implode('.', $entityParts);
        } else {
            $entity = array_pop($entityParts);
            $namespace = $_namespace;
        }

        // If a dollar sign is used in the entity name,
        // we can't resolve without running the method,
        // and skip the processing. This is mostly used for
        // dynamically translating static properties, e.g. looping
        // through $db, which are detected by {@link collectFromEntityProviders}.
        if ($entity && strpos('$', $entity ?? '') !== false) {
            return false;
        }

        return "{$namespace}.{$entity}";
    }

    /**
     * Helper function that searches for potential files (templates and code) to be parsed
     *
     * @param string $folder base directory to scan (will scan recursively)
     * @param array $fileList Array to which potential files will be appended
     * @param string $type Optional, "php" or "ss" only
     * @param string $folderExclude Regular expression matching folder names to exclude
     * @return array $fileList An array of files
     */
    protected function getFilesRecursive($folder, $fileList = [], $type = null, $folderExclude = '/\/(tests)$/')
    {
        if (!$fileList) {
            $fileList = [];
        }
        // Skip ignored folders
        if (is_file(Path::join($folder, '_manifest_exclude')) || preg_match($folderExclude ?? '', $folder ?? '')) {
            return $fileList;
        }

        foreach (glob($folder . '/*') as $path) {
            // Recurse if directory
            if (is_dir($path ?? '')) {
                $fileList = array_merge(
                    $fileList,
                    $this->getFilesRecursive($path, $fileList, $type, $folderExclude)
                );
                continue;
            }

            // Check if this extension is included
            $extension = pathinfo($path ?? '', PATHINFO_EXTENSION);
            if (in_array($extension, $this->fileExtensions ?? [])
                && (!$type || $type === $extension)
            ) {
                $fileList[$path] = $path;
            }
        }
        return $fileList;
    }

    public function getDefaultLocale()
    {
        return $this->defaultLocale;
    }

    public function setDefaultLocale($locale)
    {
        $this->defaultLocale = $locale;
    }

    /**
     * @return bool
     */
    public function getWarnOnEmptyDefault()
    {
        return $this->warnOnEmptyDefault;
    }

    /**
     * @param bool $warnOnEmptyDefault
     * @return $this
     */
    public function setWarnOnEmptyDefault($warnOnEmptyDefault)
    {
        $this->warnOnEmptyDefault = $warnOnEmptyDefault;
        return $this;
    }
}
