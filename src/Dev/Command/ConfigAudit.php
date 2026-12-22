<?php

namespace SilverStripe\Dev\Command;

use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Command to audit the configuration.
 * Can be run either via an HTTP request or the CLI.
 */
class ConfigAudit extends DevCommand
{
    protected static string $commandName = 'config:audit';

    protected static string $description = 'Find configuration properties that are not defined (or inherited) by their respective classes,'
        . ' extensions that are applied more than once, and database columns that repeat an ancestor\'s';

    private static array $permissions_for_browser_execution = [
        'CAN_DEV_CONFIG',
    ];

    public function getTitle(): string
    {
        return 'Configuration';
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $body = '';
        $missing = [];

        foreach ($this->arrayKeysRecursive(Config::inst()->getAll(), 2) as $className => $props) {
            $props = array_keys($props ?? []);

            if (!count($props ?? [])) {
                // We can skip this entry
                continue;
            }

            if ($className == strtolower(Injector::class)) {
                // We don't want to check the injector config
                continue;
            }

            foreach ($props as $prop) {
                $defined = false;
                // Check ancestry (private properties don't inherit natively)
                foreach (ClassInfo::ancestry($className) as $cn) {
                    if (property_exists($cn, $prop ?? '')) {
                        $defined = true;
                        break;
                    }
                }

                if ($defined) {
                    // No need to record this property
                    continue;
                }

                $missing[] = sprintf("%s::$%s\n", $className, $prop);
            }
        }

        $body = count($missing ?? [])
            ? implode("\n", $missing)
            : "All configured properties are defined\n";

        $this->writeSection($output, 'Missing configuration property definitions', $body);
        $this->writeSection($output, 'Extensions applied more than once', $this->auditRepeatedExtensions());
        $this->writeSection($output, 'Database columns repeated from an ancestor', $this->auditRepeatedColumns());

        return Command::SUCCESS;
    }

    protected function getHeading(): string
    {
        return 'Configuration audit';
    }

    private function writeSection(PolyOutput $output, string $heading, string $body): void
    {
        $output->writeForAnsi(['', "<options=bold>{$heading}</>", str_repeat('-', strlen($heading))], true);
        $output->writeForHtml("<h3>{$heading}</h3>");
        $output->writeForHtml('<pre>');
        $output->write($body);
        $output->writeForHtml('</pre>');
    }

    /**
     * Find extensions that a class applies when it or an ancestor already applies them.
     *
     * The config of an extension is merged into the config of each class that applies it, so applying
     * it again to a subclass applies its config again. Its instances are keyed by the name it's applied
     * under, so applying a subclass of it, or applying it under another service name, instantiates it
     * again and its hooks run twice.
     */
    private function auditRepeatedExtensions(): string
    {
        $repeats = [];
        foreach (array_keys(Config::inst()->getAll()) as $className) {
            if (!class_exists($className)) {
                continue;
            }
            $className = ClassInfo::class_name($className);
            $ownExtensions = $this->getOwnExtensions($className);
            if (empty($ownExtensions)) {
                continue;
            }

            $applied = [];
            foreach (ClassInfo::ancestry($className) as $ancestor) {
                if ($ancestor === $className) {
                    break;
                }
                foreach ($this->getOwnExtensions($ancestor) as $extension) {
                    $applied[] = $extension + ['appliedTo' => $ancestor];
                }
            }

            $messages = [];
            foreach ($ownExtensions as $extension) {
                foreach ($applied as $earlier) {
                    $message = $this->describeRepeatedExtension($className, $extension, $earlier);
                    if ($message) {
                        $messages[] = $message;
                        break;
                    }
                }
                $applied[] = $extension + ['appliedTo' => $className];
            }

            if ($messages) {
                $repeats[$className] = $messages;
            }
        }

        if (empty($repeats)) {
            return "No extensions are applied more than once\n";
        }

        ksort($repeats);
        $lines = [];
        foreach ($repeats as $className => $messages) {
            $lines[] = $className;
            foreach ($messages as $message) {
                $lines[] = '  ' . $message;
            }
            $lines[] = '';
        }
        return implode("\n", array_map(OutputFormatter::escape(...), $lines));
    }

    /**
     * Get the extensions a class applies itself, as Extensible and ExtensionMiddleware read them
     *
     * @return array<array{name: string, class: string}>
     */
    private function getOwnExtensions(string $className): array
    {
        $specs = Config::inst()->get($className, 'extensions', Config::UNINHERITED | Config::EXCLUDE_EXTRA_SOURCES);
        $extensions = [];
        foreach ($specs ?: [] as $spec) {
            // Named extensions are removed by setting them to null
            if (!is_string($spec)) {
                continue;
            }
            // The name the extension is applied under, without constructor arguments,
            // which is what Extensible::getExtensionInstances() keys instances by
            $name = trim(explode('(', preg_replace('/^%\$/', '', $spec), 2)[0]);
            // The class without any service name suffix, which ExtensionMiddleware applies config from
            $extensionClass = explode('.', $name, 2)[0];
            if (!class_exists($extensionClass)) {
                continue;
            }
            $extensions[] = [
                'name' => class_exists($name) ? ClassInfo::class_name($name) : $name,
                'class' => ClassInfo::class_name($extensionClass),
            ];
        }
        return $extensions;
    }

    private function describeRepeatedExtension(string $className, array $extension, array $earlier): ?string
    {
        $isSameClass = $extension['class'] === $earlier['class'];
        $isSubclass = is_a($extension['class'], $earlier['class'], true);
        $isParentClass = is_a($earlier['class'], $extension['class'], true);
        if (!$isSameClass && !$isSubclass && !$isParentClass) {
            return null;
        }

        $appliedTo = $earlier['appliedTo'] === $className ? 'this class' : $earlier['appliedTo'];
        $configAppliedAgain = $earlier['appliedTo'] === $className
            ? ''
            : " Its config is applied again, which replaces config that {$appliedTo} sets for the same"
                . ' properties and repeats any database columns it adds.';

        if ($extension['name'] === $earlier['name']) {
            return "{$extension['name']} is already applied to {$appliedTo}.{$configAppliedAgain}";
        }

        if ($isSameClass) {
            $relation = "is {$earlier['name']} under another service name";
        } elseif ($isSubclass) {
            $relation = "is a subclass of {$earlier['name']}";
        } else {
            $relation = "is a parent class of {$earlier['name']}";
        }
        return "{$extension['name']} {$relation}, which is already applied to {$appliedTo}."
            . ' Both are instantiated, so the hooks they share run twice.'
            . $configAppliedAgain;
    }

    /**
     * Find columns in a subclass's table that an ancestor's table already has.
     *
     * The ORM reads these from the ancestor's table. Filters on the subclass use its own column,
     * and writes go to both.
     */
    private function auditRepeatedColumns(): string
    {
        $schema = DataObject::getSchema();
        $repeats = [];
        foreach (ClassInfo::subclassesFor(DataObject::class, false) as $className) {
            $parentClass = get_parent_class($className);
            if ($parentClass === DataObject::class || !$schema->classHasTable($className)) {
                continue;
            }
            foreach (array_keys($schema->databaseFields($className, false)) as $column) {
                if ($column === 'ID') {
                    continue;
                }
                $ancestorClass = $schema->classForField($parentClass, $column);
                if ($ancestorClass) {
                    $repeats[$className][$ancestorClass][] = $column;
                }
            }
        }

        if (empty($repeats)) {
            return "No database columns are repeated from an ancestor\n";
        }
        ksort($repeats);

        $lines = [
            'Records read these columns from the ancestor\'s table. Filters on the subclass use the subclass\'s',
            'column, and writes go to both. Check the values match, then remove the field or the extension that adds',
            'it from the subclass. The SQL below lists records whose values differ. It uses ANSI quotes, as the ORM',
            'does: in a MySQL or MariaDB client, run SET SESSION sql_mode = \'ANSI_QUOTES\' first. For versioned',
            'classes, check the _Live tables too.',
            '',
        ];
        foreach ($repeats as $className => $ancestors) {
            $table = $schema->tableName($className);
            foreach ($ancestors as $ancestorClass => $columns) {
                $ancestorTable = $schema->tableName($ancestorClass);
                $lines[] = sprintf(
                    '%s (%s) repeats %s from %s (%s)',
                    $table,
                    $className,
                    implode(', ', $columns),
                    $ancestorTable,
                    $ancestorClass
                );
                $conditions = array_map(
                    fn (string $column) => sprintf(
                        '("%1$s"."%3$s" <> "%2$s"."%3$s" OR ("%1$s"."%3$s" IS NULL) <> ("%2$s"."%3$s" IS NULL))',
                        $table,
                        $ancestorTable,
                        $column
                    ),
                    $columns
                );
                $lines[] = "  SELECT \"{$table}\".\"ID\" FROM \"{$table}\"";
                $lines[] = "  INNER JOIN \"{$ancestorTable}\" ON \"{$ancestorTable}\".\"ID\" = \"{$table}\".\"ID\"";
                $lines[] = '  WHERE ' . implode("\n  OR ", $conditions) . ';';
                $lines[] = '';
            }
        }

        return implode("\n", array_map(OutputFormatter::escape(...), $lines));
    }

    /**
     * Returns all the keys of a multi-dimensional array while maintining any nested structure.
     * Does not include keys where the values are not arrays, so not suitable as a generic method.
     */
    private function arrayKeysRecursive(
        array $array,
        int $maxdepth = 20,
        int $depth = 0,
        array $arrayKeys = []
    ): array {
        if ($depth < $maxdepth) {
            $depth++;
            $keys = array_keys($array ?? []);

            foreach ($keys as $key) {
                if (!is_array($array[$key])) {
                    continue;
                }

                $arrayKeys[$key] = $this->arrayKeysRecursive($array[$key], $maxdepth, $depth);
            }
        }

        return $arrayKeys;
    }
}
