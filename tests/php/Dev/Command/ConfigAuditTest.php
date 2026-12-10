<?php

namespace SilverStripe\Dev\Tests\Command;

use SilverStripe\Dev\Command\ConfigAudit;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\Tests\Command\ConfigAuditTest\AppliesExtensionSubclass;
use SilverStripe\Dev\Tests\Command\ConfigAuditTest\AppliesOtherExtension;
use SilverStripe\Dev\Tests\Command\ConfigAuditTest\ListsExtensionTwice;
use SilverStripe\Dev\Tests\Command\ConfigAuditTest\OtherExtension;
use SilverStripe\Dev\Tests\Command\ConfigAuditTest\RepeatsExtension;
use SilverStripe\Dev\Tests\Command\ConfigAuditTest\RepeatsField;
use SilverStripe\Dev\Tests\Command\ConfigAuditTest\TestExtension;
use SilverStripe\Dev\Tests\Command\ConfigAuditTest\TestExtensionSubclass;
use SilverStripe\Dev\Tests\Command\ConfigAuditTest\AppliesVersionedServiceName;
use SilverStripe\Dev\Tests\Command\ConfigAuditTest\TestObject;
use SilverStripe\Dev\Tests\Command\ConfigAuditTest\VersionedObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\Queries\SQLUpdate;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\Versioned\Versioned;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class ConfigAuditTest extends SapphireTest
{
    // The audit only reads config. These tables are for checking the SQL it gives.
    protected static $extra_dataobjects = [
        TestObject::class,
        RepeatsField::class,
    ];

    public function testRepeatedExtensions(): void
    {
        $output = $this->runAudit(PolyOutput::FORMAT_ANSI);
        $configAppliedAgain = ' Its config is applied again, which replaces config that ' . TestObject::class
            . ' sets for the same properties and repeats any database columns it adds.';

        $this->assertStringContainsString(
            RepeatsExtension::class . "\n"
                . '  ' . TestExtension::class . ' is already applied to ' . TestObject::class . '.'
                . $configAppliedAgain . "\n",
            $output
        );
        $this->assertStringContainsString(
            AppliesExtensionSubclass::class . "\n"
                . '  ' . TestExtensionSubclass::class . ' is a subclass of ' . TestExtension::class
                . ', which is already applied to ' . TestObject::class . '.'
                . ' Both are instantiated, so the hooks they share run twice.'
                . $configAppliedAgain . "\n",
            $output
        );
        $this->assertStringContainsString(
            AppliesVersionedServiceName::class . "\n"
                . '  ' . Versioned::class . '.versioned is ' . Versioned::class . ' under another service name'
                . ', which is already applied to ' . VersionedObject::class . '.'
                . ' Both are instantiated, so the hooks they share run twice.'
                . ' Its config is applied again, which replaces config that ' . VersionedObject::class
                . ' sets for the same properties and repeats any database columns it adds.' . "\n",
            $output
        );
        $this->assertStringContainsString(
            ListsExtensionTwice::class . "\n"
                . '  ' . OtherExtension::class . " is already applied to this class.\n",
            $output
        );

        // A field declared again directly is a repeated column, but not a repeated extension
        $this->assertStringNotContainsString(RepeatsField::class . "\n", $output);
        // An extension that no ancestor applies is not repeated
        $this->assertStringNotContainsString(AppliesOtherExtension::class, $output);
    }

    public function testRepeatedColumns(): void
    {
        $output = $this->runAudit(PolyOutput::FORMAT_ANSI);

        $classes = [
            RepeatsExtension::class => 'IsFeatured',
            AppliesExtensionSubclass::class => 'IsFeatured',
            AppliesVersionedServiceName::class => 'Version',
            RepeatsField::class => 'Title',
        ];
        foreach ($classes as $class => $column) {
            $this->assertStringContainsString(
                sprintf(
                    '%s (%s) repeats %s from %s (%s)',
                    $class::config()->get('table_name'),
                    $class,
                    $column,
                    get_parent_class($class)::config()->get('table_name'),
                    get_parent_class($class)
                ),
                $output
            );
        }
        $this->assertStringContainsString($this->getRepeatedTitleSQL(), $output);
        $this->assertStringNotContainsString('ConfigAuditTest_AppliesOtherExtension', $output);
        $this->assertStringNotContainsString('ConfigAuditTest_ListsExtensionTwice', $output);
    }

    public function testRepeatedColumnsSQLFindsRecordsWhoseValuesDiffer(): void
    {
        $records = [];
        foreach (['same', 'different', 'null'] as $key) {
            $record = new RepeatsField(['Title' => 'Parent value']);
            $record->write();
            $records[$key] = $record->ID;
        }
        SQLUpdate::create(
            '"ConfigAuditTest_RepeatsField"',
            ['"Title"' => 'Child value'],
            ['"ID"' => $records['different']]
        )->execute();
        SQLUpdate::create(
            '"ConfigAuditTest_RepeatsField"',
            ['"Title"' => null],
            ['"ID"' => $records['null']]
        )->execute();

        $ids = DB::query($this->getRepeatedTitleSQL())->column();
        sort($ids);

        $this->assertEquals([$records['different'], $records['null']], $ids);
    }

    public function testHtmlOutput(): void
    {
        $output = $this->runAudit(PolyOutput::FORMAT_HTML);

        $this->assertStringContainsString('<h3>Extensions applied more than once</h3>', $output);
        $this->assertStringContainsString('<h3>Database columns repeated from an ancestor</h3>', $output);
        $this->assertStringContainsString(
            '&quot;ConfigAuditTest_RepeatsField&quot;.&quot;Title&quot; &lt;&gt; '
                . '&quot;ConfigAuditTest_TestObject&quot;.&quot;Title&quot;',
            $output
        );
    }

    private function runAudit(string $format): string
    {
        $buffer = new BufferedOutput();
        // Decorated as it is for HTTP requests, which is when HTML output is escaped
        $output = new PolyOutput($format, decorated: $format === PolyOutput::FORMAT_HTML, wrappedOutput: $buffer);
        (new ConfigAudit())->run(new ArrayInput([]), $output);
        return $buffer->fetch();
    }

    private function getRepeatedTitleSQL(): string
    {
        return implode("\n", [
            '  SELECT "ConfigAuditTest_RepeatsField"."ID" FROM "ConfigAuditTest_RepeatsField"',
            '  INNER JOIN "ConfigAuditTest_TestObject"'
                . ' ON "ConfigAuditTest_TestObject"."ID" = "ConfigAuditTest_RepeatsField"."ID"',
            '  WHERE ("ConfigAuditTest_RepeatsField"."Title" <> "ConfigAuditTest_TestObject"."Title"'
                . ' OR ("ConfigAuditTest_RepeatsField"."Title" IS NULL) <> ("ConfigAuditTest_TestObject"."Title" IS NULL));',
        ]);
    }
}
