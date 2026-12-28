<?php

namespace SilverStripe\Dev\Tests\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use SilverStripe\Dev\Command\DbBuild;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\Tests\Command\DbBuildTest\ObsoleteRecord;
use SilverStripe\Dev\Tests\Command\DbBuildTest\ReplacementRecord;
use SilverStripe\Dev\Tests\Command\DbBuildTest\VersionedRecord;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\Security\Member;

class DbBuildTest extends SapphireTest
{
    private const LIVE_SUFFIX = '_Live';

    private const VERSIONS_SUFFIX = '_Versions';

    private const TABLE_SUFFIXES = ['', DbBuildTest::LIVE_SUFFIX, DbBuildTest::VERSIONS_SUFFIX];

    protected static $extra_dataobjects = [
        VersionedRecord::class,
        ObsoleteRecord::class,
        ReplacementRecord::class,
    ];

    public static function provideUpdateLegacyClassNameField(): array
    {
        return [
            'only main table' => [
                'obsoleteSuffixes' => [''],
            ],
            'only live table' => [
                'obsoleteSuffixes' => [DbBuildTest::LIVE_SUFFIX],
            ],
            'only versions table' => [
                'obsoleteSuffixes' => [DbBuildTest::VERSIONS_SUFFIX],
            ],
            'all tables' => [
                'obsoleteSuffixes' => DbBuildTest::TABLE_SUFFIXES,
            ],
            'no tables' => [
                'obsoleteSuffixes' => [],
            ],
        ];
    }

    #[DataProvider('provideUpdateLegacyClassNameField')]
    public function testUpdateLegacyClassNameField(array $obsoleteSuffixes): void
    {
        $mappedRecord = $this->createPublishedRecord(ReplacementRecord::class);
        $unmappedRecord = $this->createPublishedRecord(VersionedRecord::class);

        // Set the obsolete name in the selected tables only
        foreach ($obsoleteSuffixes as $suffix) {
            $this->setClassName($suffix, $mappedRecord->ID, ObsoleteRecord::class);
        }

        $this->updateLegacyClassNameField([ObsoleteRecord::class => ReplacementRecord::class]);

        $this->assertClassName(ReplacementRecord::class, $mappedRecord);
        $this->assertClassName(VersionedRecord::class, $unmappedRecord);
    }

    public static function provideUpdateLegacyClassNameFieldInvalidReplacement(): array
    {
        return [
            'class does not exist' => [
                'invalidReplacement' => 'App\\MissingRecord',
            ],
            'class is outside the class hierarchy of the field' => [
                'invalidReplacement' => Member::class,
            ],
            'class name has a leading backslash' => [
                'invalidReplacement' => '\\' . ReplacementRecord::class,
            ],
        ];
    }

    #[DataProvider('provideUpdateLegacyClassNameFieldInvalidReplacement')]
    public function testUpdateLegacyClassNameFieldInvalidReplacement(string $invalidReplacement): void
    {
        $skippedRecord = $this->createPublishedRecord(ObsoleteRecord::class);

        $output = $this->updateLegacyClassNameField([ObsoleteRecord::class => $invalidReplacement]);

        $this->assertClassName(ObsoleteRecord::class, $skippedRecord);
        // There is one warning for each table
        $this->assertSame(count(DbBuildTest::TABLE_SUFFIXES), substr_count($output, "'{$invalidReplacement}'"));
    }

    public function testUpdateLegacyClassNameFieldMixedReplacements(): void
    {
        $skippedRecord = $this->createPublishedRecord(ObsoleteRecord::class);
        $mappedRecord = $this->createPublishedRecord(VersionedRecord::class);

        $this->updateLegacyClassNameField([
            ObsoleteRecord::class => 'App\\MissingRecord',
            VersionedRecord::class => ReplacementRecord::class,
        ]);

        $this->assertClassName(ObsoleteRecord::class, $skippedRecord);
        $this->assertClassName(ReplacementRecord::class, $mappedRecord);
    }

    private function createPublishedRecord(string $className): VersionedRecord
    {
        $record = new $className();
        $record->write();
        $record->publishSingle();
        return $record;
    }

    /**
     * Check the stored class name of the record in every table
     */
    private function assertClassName(string $expected, VersionedRecord $record): void
    {
        foreach (DbBuildTest::TABLE_SUFFIXES as $suffix) {
            $table = $this->getTable($suffix);
            $idColumn = $this->getIdColumn($suffix);
            $classNames = DB::prepared_query(
                "SELECT DISTINCT \"ClassName\" FROM \"{$table}\" WHERE \"{$idColumn}\" = ?",
                [$record->ID]
            )->column();
            $this->assertSame([$expected], $classNames, "Class name in {$table}");
        }
    }

    /**
     * Run the method on the ClassName field of VersionedRecord, and return the build messages
     */
    private function updateLegacyClassNameField(array $mapping): string
    {
        $method = new ReflectionMethod(DbBuild::class, 'updateLegacyClassNameField');
        // Tests hide build messages by default
        DB::quiet(false);
        ob_start();
        try {
            $method->invoke(new DbBuild(), VersionedRecord::class, 'ClassName', $mapping);
        } finally {
            $output = ob_get_clean();
            DB::quiet();
        }
        return $output;
    }

    private function setClassName(string $tableSuffix, int $recordID, string $className): void
    {
        $table = $this->getTable($tableSuffix);
        $idColumn = $this->getIdColumn($tableSuffix);
        DB::prepared_query(
            "UPDATE \"{$table}\" SET \"ClassName\" = ? WHERE \"{$idColumn}\" = ?",
            [$className, $recordID]
        );
    }

    private function getTable(string $tableSuffix): string
    {
        return DataObject::getSchema()->tableName(VersionedRecord::class) . $tableSuffix;
    }

    private function getIdColumn(string $tableSuffix): string
    {
        return $tableSuffix === DbBuildTest::VERSIONS_SUFFIX ? 'RecordID' : 'ID';
    }
}
